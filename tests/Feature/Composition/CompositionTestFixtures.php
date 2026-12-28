<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Classes\eHealth\Api\Configuration as ConfigurationApi;
use App\Classes\eHealth\Api\Patient\Composition as CompositionApi;
use App\Classes\eHealth\Api\Patient\Encounter as EncounterApi;
use App\Classes\eHealth\Api\Patient\Episode as EpisodeApi;
use App\Classes\eHealth\Api\Person as PersonApi;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Contracts\SignatureProvider;
use App\Dto\Composition\Model as CompositionData;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionType;
use App\Enums\JobStatus;
use App\Enums\Preperson\Status as PrepersonStatus;
use App\Enums\ResponseStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Http\Middleware\EnsureSingleSession;
use App\Jobs\ProcessComposition;
use App\Livewire\Composition\CompositionView;
use App\Livewire\Composition\Forms\CompositionNewbornForm;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use App\Models\EhealthJob;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\Permission;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\Relations\Party;
use App\Models\Role as RoleModel;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;

/**
 * Shared setup for the medical conclusion tests.
 *
 * The wizard only becomes reachable once a whole chain of records lines up — legal
 * entity of the right type, an approved employee of the right role, the scopes, and the
 * permission team — so building that chain is factored out rather than repeated.
 */
trait CompositionTestFixtures
{
    private array $initializedFixtureRoles = [];

    private function followCompositionRedirect(Testable $source): Testable
    {
        $patient = $source->get('prepersonId') ? Preperson::findOrFail($source->get('prepersonId')) : Person::findOrFail($source->get('personId'));
        $key = $patient instanceof Preperson ? 'preperson' : 'person';
        $params = ['legalEntity' => legalEntity(), $key => $patient];
        $record = Composition::findOrFail($source->get('compositionId'));
        $operation = $record->latestSubmission;
        if ($operation?->action === CompositionAction::CREATE && $operation->remoteJobId && $operation->resultStatus === 'PENDING') {
            $route = $key . 's.compositions.' . $record->type->routeSegment() . '.create';
            $source->assertRedirect(route($route, $params + ['job' => $operation->remoteJobId]));

            return Testable::create($source->instance()::class, $params, ['job' => $operation->remoteJobId]);
        }
        $params['composition'] = $record;
        $source->assertRedirect(route($key . 's.compositions.view', $params));

        return Livewire::test(CompositionView::class, $params);
    }

    private function draftData(Person|Preperson $patient, string $author, string $encounter, string $episode, CompositionType $type = CompositionType::TEMP_DISABILITY): CompositionData
    {
        if ($type === CompositionType::NEWBORN) {
            $form = new CompositionNewbornForm(new CompositionView(), 'form');
            $form->newbornBirthDate = '01.09.2026';
            $form->newbornSex = 'FEMALE';
        } else {
            $form = new CompositionTempDisabilityForm(new CompositionView(), 'form');
            $form->category = 'SICKNESS';
            $form->eventPeriodStart = '01.09.2026';
            $form->eventPeriodEnd = '05.09.2026';
        }
        $form->isUnidentified = $patient instanceof Preperson;
        $form->subjectUuid = $form->sectionFocusUuid = $patient->uuid;
        $form->encounterUuid = $encounter;

        return objectMapper()->map($form, CompositionData::forDraft($author, $episode, legalEntity()->uuid));
    }

    private function pendingOperation(
        string $id,
        CompositionAction $action,
        Person|Preperson $patient,
        string $author,
        string $encounter,
        string $episode,
        ?Composition $record = null,
        CompositionType $type = CompositionType::TEMP_DISABILITY,
        array $request = [],
    ): CompositionLink {
        $record ??= Repository::composition()->saveDraft(
            $this->draftData($patient, $author, $encounter, $episode, $type),
            $patient,
        );
        $request['action'] = $action->value;
        $request['context'] = ['type' => $type->value] + compact('author', 'encounter', 'episode');
        $job = EhealthJob::create([
            'processing_method' => ResponseStatus::ASYNC->value, 'status' => JobStatus::PENDING->value,
            'request_data' => $request, 'response_data' => ['id' => $id, 'status' => 'PENDING'],
        ]);

        return $record->ehealthLinks()->create([
            'entity' => 'job', 'href' => CompositionLink::jobHref($id), 'ehealth_job_id' => $job->id, 'status' => $job->status,
        ]);
    }

    protected function compositionJob(string $remoteJobId): ProcessComposition
    {
        $operation = CompositionLink::whereHref(CompositionLink::jobHref($remoteJobId))->sole();
        $job = new ProcessComposition($operation, legalEntity());
        $job->withFakeBatch(options: [
            'token' => Crypt::encryptString('composition-test-token'),
            'user' => auth()->user(),
        ]);

        return $job->withFakeQueueInteractions();
    }

    /**
     * Put the user inside a conclusion-issuing legal entity.
     *
     * @param  list<string>  $scopes
     * @return array{legalEntity: LegalEntity, person: Person, user: User, employee: Employee}
     */
    protected function compositionFixture(
        array $scopes = ['composition:create', 'composition:read', 'composition:search'],
        string $guard = 'web',
        string $entityType = LegalEntity::TYPE_OUTPATIENT,
        Role $role = Role::SPECIALIST,
    ): array {
        $typeId = DB::table('legal_entity_types')->where('name', $entityType)->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => $entityType]);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Ольга',
            'last_name' => 'Лікарівна',
            'tax_id' => '1234567890',
            'birth_date' => '1985-05-05',
            'gender' => 'FEMALE',
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'doctor+' . Str::random(6) . '@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Ольга Лікарівна',
            'employee_type' => $role->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => $role === Role::SPECIALIST ? 'P8' : 'P10',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $user->id,
            'party_id' => $party->id,
        ]);

        $user->employees()->attach($employee->id);

        $person = Person::create([
            'uuid' => (string) Str::uuid(),
            'birth_date' => '2001-02-23',
            'gender' => 'FEMALE',
        ]);
        $person->names()->create([
            'last_name' => 'Якийсь',
            'first_name' => 'Пацієнт',
            'language' => 'uk',
        ]);

        $this->instance('legalEntity', $legalEntity);

        if (config('permission.teams')) {
            setPermissionsTeamId($legalEntity->id);
        }

        config(['ehealth.preperson.legal_entities_allowed_types' => [$entityType]]);
        $this->actingAs($user, $guard);
        $permissions = [];
        foreach (['preperson:read', ...$scopes] as $scope) {
            $permission = Permission::findOrCreate($scope, $guard);
            $permission->legalEntityTypes()->syncWithoutDetaching([$typeId]);
            $permissions[$scope] = $permission;
        }
        $assignedRole = RoleModel::findOrCreate($role->value, $guard);
        // A second clinic can share the role. Keep permissions the test granted to the first clinic.
        if (!isset($this->initializedFixtureRoles[$assignedRole->id])) {
            $assignedRole->syncPermissions([$permissions['preperson:read']]);
            $this->initializedFixtureRoles[$assignedRole->id] = true;
        }
        $user->assignRoleParent($assignedRole);
        $user->givePermissionToParent(...array_values($permissions));

        if ($guard === 'ehealth') {
            $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->withSession(['ehealth_legal_entity_uuid' => $legalEntity->uuid]);
        }

        return compact('legalEntity', 'person', 'user', 'employee');
    }

    protected function compositionPreperson(): Preperson
    {
        return Preperson::create([
            'status' => PrepersonStatus::ACTIVE,
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Невідомий',
            'last_name' => 'Пацієнт',
            'gender' => 'MALE',
        ]);
    }

    /**
     * Stand in for the KEP service.
     *
     * The signature itself cannot be produced in a test, but the requirement that the
     * payload passes through the signer — and that what reaches eHealth is the signer's
     * output — is exactly what the mock lets the assertions check.
     */
    protected function fakeSignatureService(string $signed = 'base64-signed-payload'): void
    {
        $signer = Mockery::mock(SignatureProvider::class);
        $signer->shouldReceive('signData')->andReturn($signed);
        // The modal lists the certificate authorities while it renders.
        $signer->shouldReceive('getCertificateAuthorities')->andReturn([]);

        $this->instance(SignatureProvider::class, $signer);
    }

    /**
     * Each eHealth client has its own request instance. Attach the new stubs to all of them
     * so a second call cannot reuse an earlier response or reach a live service.
     *
     * @param  array<string, mixed>  $routes  Passed straight to `Http::fake()`.
     */
    protected function fakeEHealth(array $routes): void
    {
        $factory = Http::getFacadeRoot();

        // Http::fake() appends callbacks, so an earlier catch-all would still win.
        (function (): void {
            $this->stubCallbacks = collect();
        })->call($factory);

        Http::fake($routes);

        $stubs = (function () {
            return $this->stubCallbacks;
        })->call($factory);

        foreach ([EncounterApi::class, EpisodeApi::class, CompositionApi::class, PersonApi::class, ConfigurationApi::class] as $class) {
            $api = new $class($factory);
            $api->stub($stubs)->preventStrayRequests();

            $this->instance($class, $api);
        }
    }

    /**
     * An eHealth list response wrapper.
     *
     * @param  array<int|string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function eHealthBody(array $data): array
    {
        return ['data' => $data, 'meta' => [], 'paging' => []];
    }

    private function episodeForEncounter(array $encounter, string $organization): array
    {
        return [
            'id' => $encounter['episode']['identifier']['value'],
            'name' => 'Episode', 'status' => 'active', 'period' => $encounter['period'],
            'inserted_at' => $encounter['inserted_at'], 'updated_at' => $encounter['updated_at'],
            'type' => ['system' => 'eHealth/episode_types', 'code' => 'TREATMENT'],
            'care_manager' => $encounter['performer'],
            'managing_organization' => ['identifier' => [
                'value' => $organization, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'legal_entity']]],
            ]],
            'status_history' => [[
                'status' => 'active', 'inserted_at' => $encounter['inserted_at'], 'inserted_by' => (string) Str::uuid(),
            ]],
        ];
    }

    private function fakeEncounters(array $encounters = []): void
    {
        $this->fakeEHealth($this->encounterRoutes($encounters) + [
            '*authentication_methods*' => Http::response($this->eHealthBody([])),
            '*/encounters/*' => Http::response([], 404),
        ]);
    }

    /**
     * Use the same encounter for the initial picker and the fresh identity check at submission.
     */
    private function encounterRoutes(array $encounters): array
    {
        $routes = ['*/encounters?*' => Http::response($this->eHealthBody($encounters))];
        foreach ($encounters as $encounter) {
            $episode = $this->episodeForEncounter($encounter, legalEntity()->uuid);
            $routes["*/encounters/{$encounter['id']}*"] = Http::response($this->eHealthBody($encounter));
            $routes["*/episodes/{$episode['id']}"] = Http::response($this->eHealthBody($episode));
        }

        return $routes;
    }

    /**
     * An encounter shaped the way the Encounter API validator insists on.
     *
     * @return array<string, mixed>
     */
    protected function compositionEncounter(
        string $uuid,
        string $performerUuid,
        ?string $episodeUuid = null,
        string $status = 'finished',
    ): array {
        return [
            'id' => $uuid,
            'status' => $status,
            'inserted_at' => '2026-08-01T09:00:00Z',
            'updated_at' => '2026-08-01T09:30:00Z',
            'class' => ['system' => 'eHealth/encounter_classes', 'code' => 'AMB'],
            'type' => ['coding' => [['system' => 'eHealth/encounter_types', 'code' => 'service_delivery_location']]],
            'division' => $this->compositionReference('division', (string) Str::uuid()),
            'period' => ['start' => now()->subHour()->toIso8601String(), 'end' => now()->toIso8601String()],
            'performer' => $this->compositionReference('employee', $performerUuid),
            'episode' => $this->compositionReference('episode_of_care', $episodeUuid ?? (string) Str::uuid()),
            'visit' => $this->compositionReference('visit', (string) Str::uuid()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function compositionReference(string $resource, string $uuid): array
    {
        return [
            'identifier' => [
                'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $resource]]],
                'value' => $uuid,
            ],
        ];
    }
}
