<?php

declare(strict_types=1);

namespace Tests\Feature\Diagnostic;

use App\Classes\eHealth\Api\Patient\ServiceRequest as PatientServiceRequest;
use App\Classes\eHealth\Api\ServiceRequest as ExecutorServiceRequest;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Person\EncounterStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Livewire\EncounterPackage\Concerns\ManagesEncounterEPrescription;
use App\Livewire\EncounterPackage\Concerns\ManagesEncounterReferrals;
use App\Livewire\EncounterPackage\Concerns\ResolvesEncounterStandaloneContext;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\DictionaryManager;
use App\Services\MedicalEvents\ReferralRequestLifecycleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Regression suite for e-referral / e-prescription create & redeem after PR #652 / #768.
 *
 * @group diagnostic
 * @group referral
 * @group eprescription
 */
class ElectronicReferralAndPrescriptionDiagnosticTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected LegalEntity $legalEntity;

    protected Employee $employee;

    protected Person $person;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $party = \App\Models\Relations\Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Іван',
            'last_name' => 'Петренко',
            'tax_id' => '9876543210',
            'birth_date' => '1980-08-08',
            'gender' => 'MALE',
        ]);

        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'diag_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $this->legalEntity);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Д-р Іван Петренко',
            'employee_type' => 'DOCTOR',
            'status' => 'APPROVED',
            'legal_entity_id' => $this->legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $this->user->id,
            'party_id' => $party->id,
        ]);
        $this->user->employees()->attach($this->employee->id);
        setPermissionsTeamId($this->legalEntity->id);
        $this->grantMedicalEventAbilities($this->user, ['encounter:read']);
        $this->actingAs($this->user);

        $this->person = Person::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Олена',
            'last_name' => 'Коваль',
            'birth_date' => '1990-01-01',
            'gender' => 'FEMALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);
    }

    public function test_ehealth_service_request_facade_exposes_executor_actions(): void
    {
        $api = EHealth::serviceRequest();

        $this->assertInstanceOf(PatientServiceRequest::class, $api);

        foreach (['qualify', 'process', 'complete', 'cancelUsage'] as $method) {
            $this->assertTrue(method_exists($api, $method));
        }

        $executor = app(ExecutorServiceRequest::class);
        foreach (['qualify', 'process', 'complete', 'cancelUsage'] as $method) {
            $this->assertTrue(method_exists($executor, $method));
        }
    }

    /**
     * @return void
     */
    public function test_take_into_work_does_not_call_missing_patient_api_methods(): void
    {
        $referralUuid = (string) Str::uuid();
        $programId = (string) Str::uuid();
        $this->mockRemoteReferral($referralUuid, $programId);

        $resource = $this->referralResource($referralUuid, $programId);
        Repository::serviceRequest()->importResource($resource, $this->person->id);

        $this->bindExecutorApi([
            'qualify' => ['data' => [['status' => 'VALID']]],
            'process' => $this->referralResource($referralUuid, $programId, ServiceRequestStatus::IN_PROGRESS),
        ]);

        $service = app(ReferralRequestLifecycleService::class);
        $result = $service->takeIntoWork($referralUuid, $this->employee, $this->person->uuid);

        $this->assertSame(ServiceRequestStatus::IN_PROGRESS->value, $result['status'] ?? null);
    }

    /**
     * @return void
     */
    public function test_complete_referral_uses_available_complete_api(): void
    {
        $referralUuid = (string) Str::uuid();
        $encounterUuid = (string) Str::uuid();

        $resource = $this->referralResource($referralUuid, null, ServiceRequestStatus::IN_PROGRESS);
        Repository::serviceRequest()->importResource($resource, $this->person->id);

        $this->createEncounter($encounterUuid, referralUuid: $referralUuid);
        $this->bindExecutorApi([
            'complete' => $this->referralResource($referralUuid, null, ServiceRequestStatus::COMPLETED),
        ]);

        $service = app(ReferralRequestLifecycleService::class);
        $result = $service->completeReferral($referralUuid, $encounterUuid);

        $this->assertSame(ServiceRequestStatus::COMPLETED->value, $result['status'] ?? null);
    }

    /**
     * @return void
     */
    public function test_take_into_work_from_search_includes_program_when_not_local(): void
    {
        $referralUuid = (string) Str::uuid();
        $programId = (string) Str::uuid();
        $this->mockRemoteReferral($referralUuid, $programId);

        $capturedPayload = null;
        $mock = Mockery::mock(ExecutorServiceRequest::class);
        $mock->shouldReceive('qualify')
            ->once()
            ->andReturn($this->responseWithData(['data' => [['status' => 'VALID']]]));
        $mock->shouldReceive('process')
            ->once()
            ->withArgs(function (string $uuid, array $payload) use ($referralUuid, &$capturedPayload): bool {
                $capturedPayload = $payload;

                return $uuid === $referralUuid;
            })
            ->andReturn($this->responseWithData(
                $this->referralResource($referralUuid, $programId, ServiceRequestStatus::IN_PROGRESS)
            ));
        $this->app->instance(ExecutorServiceRequest::class, $mock);

        $service = app(ReferralRequestLifecycleService::class);
        $service->takeIntoWork($referralUuid, $this->employee, $this->person->uuid, [
            'program_id' => $programId,
        ]);

        $this->assertSame($programId, data_get($capturedPayload, 'program.identifier.value'));
    }

    public function test_standalone_referral_drawer_defaults_to_pmg_program(): void
    {
        $pmgId = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $otherId = '11111111-2222-3333-4444-555555555555';

        $manager = Mockery::mock(DictionaryManager::class);
        $manager->shouldReceive('medicalPrograms')->andReturn(collect([
            [
                'id' => $otherId,
                'name' => 'Інша програма',
                'type' => 'SERVICE',
                'is_active' => true,
            ],
            [
                'id' => $pmgId,
                'name' => 'Програма державних фінансових гарантій медичного обслуговування населення',
                'type' => 'SERVICE',
                'is_active' => true,
            ],
        ]));
        $this->instance(DictionaryManager::class, $manager);

        $encounter = $this->createEncounter((string) Str::uuid(), EncounterStatus::FINISHED->value);
        $harness = new DiagnosticEncounterStandaloneHarness();
        $harness->encounterId = $encounter->id;
        $harness->openEncounterReferralDrawer();

        $this->assertTrue($harness->showEncounterReferralDrawer);
        $this->assertSame($pmgId, $harness->encounterReferralForm['program_id']);
    }

    /**
     * @return void
     */
    public function test_complete_referral_does_not_mark_local_completed_while_job_pending(): void
    {
        $referralUuid = (string) Str::uuid();
        $encounterUuid = (string) Str::uuid();
        $jobId = (string) Str::uuid();

        $resource = $this->referralResource($referralUuid, null, ServiceRequestStatus::IN_PROGRESS);
        Repository::serviceRequest()->importResource($resource, $this->person->id);

        $this->createEncounter($encounterUuid, referralUuid: $referralUuid);

        Bus::fake();
        $this->bindExecutorApi([
            'complete' => [
                'status' => 'pending',
                'links' => [['href' => '/api/jobs/'.$jobId]],
            ],
        ]);

        $result = app(ReferralRequestLifecycleService::class)->completeReferral($referralUuid, $encounterUuid);
        $this->assertTrue($result['submissionPending']);

        $local = ServiceRequestRequest::query()->where('uuid', $referralUuid)->first();
        $this->assertSame(ServiceRequestStatus::IN_PROGRESS->value, $local?->status);
    }

    /**
     * @param  array<string, array<string, mixed>>  $methods
     * @return void
     */
    protected function bindExecutorApi(array $methods): void
    {
        $mock = Mockery::mock(ExecutorServiceRequest::class);
        foreach ($methods as $method => $data) {
            $mock->shouldReceive($method)->once()->andReturn($this->responseWithData($data));
        }
        $this->app->instance(ExecutorServiceRequest::class, $mock);
    }

    /**
     * @param  string  $uuid
     * @param  string|null  $programId
     * @param  ServiceRequestStatus  $status
     * @return array<string, mixed>
     * @throws \JsonException
     */
    protected function referralResource(
        string $uuid,
        ?string $programId,
        ServiceRequestStatus $status = ServiceRequestStatus::ACTIVE
    ): array {
        $resource = json_decode(
            file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $resource['id'] = $uuid;
        $resource['status'] = $status->value;
        $resource['subject']['identifier']['value'] = $this->person->uuid;
        $resource['requesterEmployee']['identifier']['value'] = $this->employee->uuid;
        $resource['requesterLegalEntity']['identifier']['value'] = $this->legalEntity->uuid;
        unset($resource['basedOn']);

        if ($programId !== null) {
            $resource['program']['identifier']['value'] = $programId;
        } else {
            unset($resource['program']);
        }

        return $resource;
    }

    /**
     * @param  string  $uuid
     * @param  string  $programId
     * @return void
     */
    protected function mockRemoteReferral(string $uuid, string $programId): void
    {
        $api = Mockery::mock(PatientServiceRequest::class)->makePartial();
        $api->shouldReceive('getById')->once()->with($this->person->uuid, $uuid)
            ->andReturn($this->responseWithData([
                'id' => $uuid, 'status' => 'active', 'program_processing_status' => 'new',
                'subject' => ['identifier' => ['value' => $this->person->uuid]],
                'program' => ['identifier' => ['value' => $programId]],
            ]));
        $this->instance(PatientServiceRequest::class, $api);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return EHealthResponse
     * @throws \JsonException
     */
    protected function responseWithData(array $data): EHealthResponse
    {
        return new EHealthResponse(
            new \GuzzleHttp\Psr7\Response(200, [], json_encode(['data' => $data], JSON_THROW_ON_ERROR)),
            static fn (EHealthResponse $response): array => $response->getData(),
        );
    }

    /**
     * @param  string  $uuid
     * @param  string  $status
     * @param  string|null  $referralUuid
     * @return Encounter
     */
    protected function createEncounter(string $uuid, string $status = 'finished', ?string $referralUuid = null): Encounter
    {
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => 'active',
            'name' => 'Referral episode',
            'managing_organization_id' => Identifier::create(['value' => $this->legalEntity->uuid])->id,
        ]);
        $codingId = \App\Models\MedicalEvents\Sql\Coding::create([
            'code' => 'AMB',
            'system' => 'eHealth/encounter_classes',
        ])->id;
        $ccId = \App\Models\MedicalEvents\Sql\CodeableConcept::create()->id;

        return Encounter::create([
            'uuid' => $uuid,
            'person_id' => $this->person->id,
            'status' => $status,
            'episode_id' => Identifier::create(['value' => $episode->uuid])->id,
            'incoming_referral_id' => $referralUuid ? Identifier::create(['value' => $referralUuid])->id : null,
            'class_id' => $codingId,
            'type_id' => $ccId,
            'ehealth_inserted_at' => now(),
        ]);
    }
}

/**
 * Lightweight host for standalone encounter referral drawer diagnostics.
 */
class DiagnosticEncounterStandaloneHarness extends \Livewire\Component
{
    use ResolvesEncounterStandaloneContext;
    use ManagesEncounterEPrescription;
    use ManagesEncounterReferrals;

    public int $encounterId;

    public bool $showSignatureModal = false;

    public ?string $actionType = null;

}
