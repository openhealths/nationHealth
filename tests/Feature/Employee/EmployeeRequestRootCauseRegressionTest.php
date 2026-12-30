<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Contracts\SignatureProvider;
use App\Events\EHealthUserLogin;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\Status;
use App\Listeners\eHealth\EmployeeCreate;
use App\Livewire\Employee\EmployeeCreate as EmployeeCreateForm;
use App\Livewire\EmployeeRequest\EmployeeRequestEdit;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\Revision;
use App\Models\User;
use App\Repositories\EmployeeRepository;
use App\Services\Employee\EmployeeRequestMatcher;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

class EmployeeRequestRootCauseRegressionTest extends TestCase
{
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ehealth.api.domain' => 'https://ehealth.test']);
        Http::preventStrayRequests();
    }

    public function test_login_must_not_select_a_new_request_for_another_division(): void
    {
        $party = ['tax_id' => '1234567890', 'first_name' => 'Тест', 'last_name' => 'Посада', 'second_name' => null];
        $first = $this->newPositionRequest(101, 'division-a', '2024-01-01 12:00:00', $party);
        $second = $this->newPositionRequest(102, 'division-b', '2024-01-02 12:00:00', $party);
        $remote = [
            'uuid' => 'employee-a', 'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01',
            'division_id' => 'division-a', 'party' => $party,
        ];
        $method = new ReflectionMethod(EmployeeCreate::class, 'findMatchingLocalRequest');
        $match = $method->invoke(new EmployeeCreate(), collect([$first, $second]), $remote);

        $this->assertSame(101, $match?->id, 'The request for division B must not supply specialities to employee A.');
    }

    public function test_linked_draft_remains_editable_after_canonical_party_relink(): void
    {
        $type = LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT']);
        $legalEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id, 'is_active' => true]);
        $partyData = ['first_name' => 'Тест', 'last_name' => 'Особа', 'tax_id' => '1234567890', 'birth_date' => '1990-01-01', 'gender' => 'MALE'];
        $oldParty = Party::create(['uuid' => (string) Str::uuid()] + $partyData);
        $canonicalParty = Party::create(['uuid' => (string) Str::uuid()] + $partyData);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $oldParty->id,
            'employee_type' => 'SPECIALIST', 'position' => 'P8', 'status' => Status::APPROVED, 'start_date' => '2024-01-01', 'is_active' => true,
        ]);
        $request = EmployeeRequest::create([
            'legal_entity_id' => $legalEntity->id, 'party_id' => $oldParty->id, 'employee_id' => $employee->id,
            'employee_type' => 'SPECIALIST', 'position' => 'P8', 'status' => RequestStatus::NEW,
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::PENDING,
            'data' => ['employee_uuid' => $employee->uuid, 'employee_request_data' => ['employee_type' => 'SPECIALIST', 'position' => 'P8']],
        ]);
        $otherEmployee = $employee->replicate();
        $otherEmployee->uuid = (string) Str::uuid();
        $otherEmployee->save();
        $otherRequest = $request->replicate();
        $otherRequest->employeeId = $otherEmployee->id;
        $otherRequest->save();
        $unlinkedRequest = $request->replicate();
        $unlinkedRequest->employeeId = null;
        $unlinkedRequest->save();
        $revisionBefore = $request->revision->data;
        $repository = new EmployeeRepository();
        $this->assertSame($request->id, $repository->latestDraftForEmployee($employee)?->id);
        $repository->updateDetails($employee, ['uuid' => $canonicalParty->uuid] + $partyData, [], []);
        $employee->refresh();
        $this->assertSame($canonicalParty->id, $employee->partyId);
        $this->assertSame($request->id, $repository->latestDraftForEmployee($employee)?->id, 'A party relink must not invalidate the draft of the same employee UUID.');
        $this->assertSame($canonicalParty->id, $request->fresh()->partyId);
        $this->assertSame($oldParty->id, $otherRequest->fresh()->partyId);
        $this->assertSame($oldParty->id, $unlinkedRequest->fresh()->partyId);
        $this->assertSame($revisionBefore, $request->fresh()->revision->data);
    }

    /**
     * @return array<string, array{bool, bool, 2?: bool}>
     */
    public static function creationDraftEmailChanges(): array
    {
        return [
            'create form' => [false, false],
            'reopened draft' => [true, false],
            'create form with an account without a party' => [false, true],
            'reopened draft with an account without a party' => [true, true],
            'signed in another tab, new account has a different party' => [true, false, true],
            'signed in another tab, new account has no party' => [true, true, true],
        ];
    }

    /**
     * A new employee's draft must follow the saved email even when correcting a signed request.
     *
     * @param  bool  $reopen
     * @param  bool  $accountWithoutParty
     * @param  bool  $signedInAnotherTab
     * @return void
     */
    #[DataProvider('creationDraftEmailChanges')]
    public function test_creation_draft_saves_both_links_for_the_new_email(
        bool $reopen,
        bool $accountWithoutParty,
        bool $signedInAnotherTab = false
    ): void {
        $this->fakeEmployeeDictionaries();
        Cache::put('knedp_certificate_authority', [], 60);
        [$legalEntity, $party, $user] = $this->fixture();
        $this->actingAs(User::factory()->create());
        Gate::define('employee_request:write', fn (): bool => true);

        $component = Livewire::test(EmployeeCreateForm::class, ['legalEntity' => $legalEntity])
            ->set('form.employeeType', 'HR')
            ->set('form.position', config('ehealth.employee_type.HR.position')[0])
            ->set('form.startDate', '01.01.2024')
            ->set('form.party', [
                'firstName' => $party->firstName, 'lastName' => $party->lastName, 'secondName' => null,
                'birthDate' => '01.01.1990', 'gender' => 'MALE', 'taxId' => $party->taxId, 'noTaxId' => false,
                'email' => $user->email, 'workingExperience' => null, 'aboutMyself' => null,
                'phones' => [['type' => 'MOBILE', 'number' => '+380501234567']],
            ])
            ->set('form.documents', [[
                'type' => 'NATIONAL_ID', 'number' => '123456789', 'issuedBy' => 'ДМС', 'issuedAt' => '01.01.2020',
            ]])
            ->call('save')
            ->assertHasNoErrors();
        $draft = EmployeeRequest::findOrFail($component->get('employeeRequestId'));
        $this->assertSame($party->id, $draft->partyId);
        $this->assertSame($user->id, $draft->userId);

        if ($reopen) {
            $component = Livewire::test(EmployeeRequestEdit::class, ['legalEntity' => $legalEntity, 'employee_request' => $draft]);
        }

        $otherParty = $accountWithoutParty ? null : Party::factory()->create(['tax_id' => '0987654321']);
        $otherUser = User::factory()->create(['party_id' => $otherParty?->id]);
        $component->set('form.party.email', $otherUser->email)
            ->set('form.party.taxId', '0987654321');

        if ($signedInAnotherTab) {
            $draft->update(['uuid' => (string) Str::uuid(), 'status' => RequestStatus::NEW, 'sync_status' => 'PARTIAL']);
            $draft->revision->update(['status' => RevisionStatus::SENT]);
        }

        $component->call('save')->assertHasNoErrors();
        $draft->refresh();
        if ($signedInAnotherTab) {
            $this->assertSame($user->id, $draft->userId);
            $this->assertSame($party->id, $draft->partyId);
            $this->assertSame($user->email, $draft->email);
            $draft = EmployeeRequest::whereLegalEntityId($legalEntity->id)
                ->whereKeyNot($draft->id)->whereEmail($otherUser->email)->sole();
            $this->assertTrue($draft->isLocalDraft());
        }
        $this->assertSame($otherUser->id, $draft->userId);
        $this->assertSame($otherParty?->id, $draft->partyId);
        $this->assertSame($otherUser->email, $draft->email);
        $this->assertSame($otherUser->email, $draft->revision->data['party']['email']);

        if ($signedInAnotherTab) {
            return;
        }

        $component->set('form.party.email', 'unknown@example.test')
            ->call('prepareForSigning')->assertHasNoErrors()->assertDispatched('open-request-preview-modal');
        $draft->refresh();
        $this->assertNull($draft->userId);
        $this->assertNull($draft->partyId);
        $this->assertSame('unknown@example.test', $draft->revision->data['party']['email']);
        $this->assertDatabaseMissing('users', ['email' => 'unknown@example.test']);

        $component->set('form.party.email', $user->email)->set('form.party.taxId', $party->taxId)
            ->call('save')->assertHasNoErrors();
        $draft->refresh();
        $this->assertSame($user->id, $draft->userId);
        $this->assertSame($party->id, $draft->partyId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function creationRequestLinks(): array
    {
        return [
            'different party on an existing account' => ['existing'],
            'email matches a different account' => ['other account'],
            'old party conflicts with the signed tax ID' => ['stale party'],
            'two possible parties for an unlinked account' => ['ambiguous'],
            'one matching party for an unlinked account' => ['matching'],
        ];
    }

    /**
     * Only a consistent pending request can supply a missing party during login.
     *
     * @param  string  $scenario
     * @return void
     */
    #[DataProvider('creationRequestLinks')]
    public function test_login_checks_creation_request_links_before_assigning_a_party(string $scenario): void
    {
        [$legalEntity, $party, $user] = $this->fixture();
        if ($scenario !== 'existing') {
            $user->update(['party_id' => null]);
        }

        $otherParty = Party::factory()->create(['tax_id' => '0987654321']);
        $requestParty = in_array($scenario, ['existing', 'stale party'], true) ? $otherParty : $party;
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'party_id' => $requestParty->id, 'email' => $user->email,
            'user_id' => $scenario === 'other account' ? User::factory()->create()->id : $user->id,
            'employee_type' => 'HR', 'position' => 'P1', 'start_date' => '2024-01-01', 'status' => RequestStatus::NEW,
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::SENT, 'data' => ['party' => $this->partyData() + ['email' => $user->email]],
        ]);
        if ($scenario === 'ambiguous') {
            $other = $request->replicate();
            $other->uuid = (string) Str::uuid();
            $other->partyId = $otherParty->id;
            $other->save();
            $other->revision()->create([
                'status' => RevisionStatus::SENT, 'data' => ['party' => ['tax_id' => $otherParty->taxId, 'email' => $user->email]],
            ]);
        }

        session()->put(config('ehealth.api.oauth.bearer_token'), 'isolated-token');
        $api = $this->mock(EmployeeApi::class);
        if ($scenario === 'matching') {
            $api->shouldReceive('getMany')->once()->andReturn($this->listResponse([]));
        } else {
            $api->shouldReceive('getMany')->never();
        }

        (new EmployeeCreate())->handle(new EHealthUserLogin($user, $legalEntity, $user->uuid, []));

        $expected = in_array($scenario, ['existing', 'matching'], true) ? $party->id : null;
        $this->assertSame($expected, $user->fresh()->partyId);
        $this->assertNull($request->fresh()->employeeId);
    }

    /**
     * Another login can assign a different party while the employee list is being fetched.
     *
     * @return void
     * @throws \Throwable
     */
    public function test_login_rolls_back_employee_linking_when_another_login_assigns_a_different_party(): void
    {
        [$legalEntity, $party, $user] = $this->fixture();
        $user->update(['party_id' => null]);
        $otherParty = Party::factory()->create(['tax_id' => '0987654321']);
        $division = Division::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'name' => 'THERAPIST', 'email' => 'division@example.test',
        ]);
        $request = $this->signedPositionRequest($legalEntity, $party, $user, $division, 'THERAPIST', 0);
        $request->update(['party_id' => null]);
        $remote = $this->remoteEmployee((string) Str::uuid(), $division->uuid, $party->toArray());

        session()->put(config('ehealth.api.oauth.bearer_token'), 'isolated-token');
        $this->mock(EmployeeApi::class)->shouldReceive('getMany')->once()
            ->andReturnUsing(function () use ($user, $otherParty, $remote): EHealthResponse {
                User::whereKey($user->id)->update(['party_id' => $otherParty->id]);

                return $this->listResponse([$remote]);
            });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(__('auth.login.error.user_identity'));

        try {
            (new EmployeeCreate())->handle(new EHealthUserLogin($user, $legalEntity, $user->uuid, []));
        } finally {
            $this->assertSame($otherParty->id, $user->fresh()->partyId);
            $this->assertDatabaseMissing('employees', ['uuid' => $remote['id']]);
            $this->assertDatabaseMissing('employee_users', ['user_id' => $user->id]);
            $request->refresh();
            $this->assertNull($request->employeeId);
            $this->assertNull($request->partyId);
            $this->assertNull($request->userId);
            $this->assertSame(RequestStatus::NEW, $request->status);
            $this->assertSame(RevisionStatus::SENT, $request->revision->status);
        }
    }

    public function test_a_draft_requires_an_issuer_for_each_document_before_saving_or_signing(): void
    {
        $this->fakeEmployeeDictionaries();
        [$entity, , $user] = $this->fixture();
        $this->actingAs($user);
        Gate::before(fn (): bool => true);
        $api = $this->partialMock(EmployeeRequestApi::class);
        $api->shouldReceive('create')->once()->with('signed-test')->andReturn([
            'id' => (string) Str::uuid(), 'ehealth_response' => ['data' => ['inserted_at' => now()->toISOString()]],
        ]);
        $signature = $this->mock(SignatureProvider::class);
        $signature->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $signature->shouldReceive('signData')->once()->withArgs(
            fn (array $payload): bool => $payload['employee_request']['party']['documents'][1]['issued_by'] === 'МВС'
        )->andReturn('signed-test');

        $position = ['employee_type' => 'HR', 'position' => config('ehealth.employee_type.HR.position')[0], 'start_date' => '2024-01-01'];
        $draft = EmployeeRequest::create($position + ['legal_entity_id' => $entity->id, 'status' => RequestStatus::NEW]);
        $draft->revision()->create(['status' => RevisionStatus::PENDING, 'data' => [
            'employee_request_data' => $position,
            'party' => $this->partyData() + ['email' => $user->email],
            'phones' => [['type' => 'MOBILE', 'number' => '+380501234567']],
            'documents' => [
                ['type' => 'NATIONAL_ID', 'number' => '123456789', 'issued_by' => 'ДМС', 'issued_at' => '2020-01-01'],
                ['type' => 'TEMPORARY_CERTIFICATE', 'number' => 'АА123456', 'issued_at' => '2021-01-01'],
            ],
        ]]);

        $issuer = 'form.documents.1.issuedBy';
        $component = Livewire::test(EmployeeRequestEdit::class, ['legalEntity' => $entity, 'employee_request' => $draft])
            ->call('save')->assertHasErrors($issuer)->assertDispatched('validation-failed-scroll', firstErrorKey: $issuer)
            ->call('prepareForSigning')->assertHasErrors($issuer)->assertNotDispatched('open-request-preview-modal')
            ->assertSee('АА123456 — '.__('validation.custom.employee.document_issuer_required'));
        $component->set('form.knedp', 'test');
        foreach ([null, '', '   ', "\u{00a0}"] as $blank) {
            $component->set($issuer, $blank)->call('sign', base64_encode('key-container'), 'test')
                ->assertHasErrors($issuer)->assertHasNoErrors('form.documents.0.issuedBy');
        }
        $signature->shouldNotHaveReceived('signData');
        $api->shouldNotHaveReceived('create');

        $component->set($issuer, 'МВС')->call('save')->assertHasNoErrors()
            ->call('prepareForSigning')->assertHasNoErrors()->assertDispatched('open-request-preview-modal')
            ->call('sign', base64_encode('key-container'), 'test')->assertHasNoErrors()
            ->assertDispatched('close-signature-modal');
        self::assertSame(RevisionStatus::SENT, $draft->fresh()->revision->status);
    }

    public function test_login_rejects_ambiguous_unlinked_requests_in_the_same_division(): void
    {
        $party = $this->partyData();
        $first = $this->newPositionRequest(101, 'division-a', '2024-01-01 12:00:00', $party);
        $second = $this->newPositionRequest(102, 'division-a', '2024-01-02 12:00:00', $party);
        $remote = ['uuid' => 'employee-a', 'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01', 'division_id' => 'division-a', 'party' => $party];
        $match = (new ReflectionMethod(EmployeeCreate::class, 'findMatchingLocalRequest'))->invoke(new EmployeeCreate(), collect([$first, $second]), $remote);
        $this->assertNull($match);
    }

    public function test_missing_remote_division_cannot_match_a_request_with_a_known_division(): void
    {
        $party = $this->partyData();
        $request = $this->newPositionRequest(101, 'division-a', '2024-01-01 12:00:00', $party);
        $remote = ['uuid' => 'employee-a', 'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01', 'party' => $party];
        $match = (new ReflectionMethod(EmployeeCreate::class, 'findMatchingLocalRequest'))->invoke(new EmployeeCreate(), collect([$request]), $remote);
        $this->assertNull($match);
    }

    public function test_a_new_owner_without_division_can_still_match_on_first_login(): void
    {
        $party = $this->partyData();
        $request = $this->newPositionRequest(101, 'division-a', '2024-01-01 12:00:00', $party);
        $request->employeeType = 'OWNER';
        $request->setRelation('division', null);
        $remote = ['uuid' => 'owner-a', 'employee_type' => 'OWNER', 'position' => 'P8', 'start_date' => '2024-01-01', 'party' => $party];
        $match = (new ReflectionMethod(EmployeeCreate::class, 'findMatchingLocalRequest'))->invoke(new EmployeeCreate(), collect([$request]), $remote);
        $this->assertSame(101, $match?->id);
    }

    public function test_latest_request_is_preferred_when_versions_are_linked_to_the_exact_same_employee(): void
    {
        $party = $this->partyData();
        $employee = new Employee(['uuid' => 'employee-a', 'position' => 'P8', 'employee_type' => 'SPECIALIST']);
        $employee->forceFill(['id' => 201]);
        $requests = [
            $this->newPositionRequest(101, 'division-a', '2024-01-01 12:00:00', $party),
            $this->newPositionRequest(102, 'division-a', '2024-01-02 12:00:00', $party),
        ];
        foreach ($requests as $request) {
            $request->employeeId = $employee->id;
            $request->setRelation('employee', $employee);
        }
        $remote = ['uuid' => 'employee-a', 'position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-01', 'party' => $party];
        $match = (new ReflectionMethod(EmployeeCreate::class, 'findMatchingLocalRequest'))->invoke(new EmployeeCreate(), collect($requests), $remote);
        $this->assertSame(102, $match?->id);
    }

    public function test_employee_list_validation_preserves_nested_division_and_tax_identity(): void
    {
        $divisionUuid = (string) Str::uuid();
        $response = $this->listResponse([$this->remoteEmployee((string) Str::uuid(), $divisionUuid, ['uuid' => (string) Str::uuid()] + $this->partyData())]);
        $data = $response->validate();
        $this->assertSame($divisionUuid, data_get($data, '0.division.uuid'));
        $this->assertSame('1234567890', data_get($data, '0.party.tax_id'));
    }

    public function test_default_employee_list_omits_the_division_and_tax_identity(): void
    {
        $divisionUuid = (string) Str::uuid();
        $response = $this->listResponse([
            $this->remoteEmployee((string) Str::uuid(), $divisionUuid, ['uuid' => (string) Str::uuid()] + $this->partyData()),
        ], withIdentity: false);
        $row = $response->validate()[0];
        $this->assertArrayNotHasKey('division', $row);
        $this->assertArrayNotHasKey('division_id', $row);
        $this->assertArrayNotHasKey('tax_id', $row['party']);
    }

    public function test_shared_matcher_uses_the_normalized_nested_division(): void
    {
        $request = $this->newPositionRequest(101, 'division-a', '2024-01-01 12:00:00', $this->partyData());
        $remote = ['uuid' => 'employee-a', 'position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-01', 'division' => ['uuid' => 'division-a']];
        $this->assertSame('employee-a', (new EmployeeRequestMatcher())->pickFromApprovedList($request, [$remote])['uuid'] ?? null);
    }

    public static function responseOrders(): array
    {
        return ['A then B' => [false], 'B then A' => [true]];
    }

    #[DataProvider('responseOrders')]
    public function test_full_login_keeps_new_position_certificates_in_their_own_divisions(bool $reverse): void
    {
        [$legalEntity, $party, $user] = $this->fixture();
        $requests = [];
        $remote = [];
        $expectedEmployeeUuids = [];
        foreach (['THERAPIST', 'SURGERY'] as $index => $code) {
            $division = Division::create(['uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'name' => $code, 'email' => 'division@example.test']);
            $requests[] = $this->signedPositionRequest($legalEntity, $party, $user, $division, $code, $index);
            $remote[] = $this->remoteEmployee((string) Str::uuid(), $division->uuid, $party->toArray());
            $expectedEmployeeUuids[] = $remote[$index]['id'];
        }
        if ($reverse) {
            $remote = array_reverse($remote);
        }
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->once()
            ->withArgs(fn (array $filters, int $page, bool $withIdentity): bool => $page === 1 && $withIdentity)
            ->andReturn($this->listResponse($remote));
        $this->instance(EmployeeApi::class, $api);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'isolated-token');

        (new EmployeeCreate())->handle(new EHealthUserLogin($user, $legalEntity, (string) Str::uuid(), []));

        foreach ($requests as $index => $request) {
            $employee = $request->fresh()->employee;
            $this->assertNotNull($employee);
            $this->assertSame($expectedEmployeeUuids[$index], $employee->uuid);
            $this->assertSame($request->divisionId, $employee->divisionId);
            $this->assertSame([$index === 0 ? 'THERAPIST' : 'SURGERY'], $employee->specialities()->pluck('speciality')->all());
        }
        $this->assertNotSame($requests[0]->fresh()->employeeId, $requests[1]->fresh()->employeeId);
    }

    public static function partyUuidVariants(): array
    {
        return ['local revision' => [false], 'legacy revision with party UUID' => [true]];
    }

    #[DataProvider('partyUuidVariants')]
    public function test_an_approved_own_request_can_still_be_applied_after_party_relink(bool $hasPartyUuid): void
    {
        [$legalEntity, $party, $user] = $this->fixture();
        $division = Division::create(['uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'name' => 'Clinic', 'email' => 'division@example.test']);
        $request = $this->signedPositionRequest($legalEntity, $party, $user, $division, 'THERAPIST', 0);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-01', 'status' => Status::APPROVED,
        ]);
        $request->update(['employee_id' => $employee->id]);
        $data = $request->revision->data;
        $data['employee_uuid'] = $employee->uuid;
        if ($hasPartyUuid) {
            $data['party']['uuid'] = $party->uuid;
        }
        $request->revision->update(['data' => $data]);
        $canonical = Party::create(['uuid' => (string) Str::uuid()] + $this->partyData());
        (new EmployeeRepository())->updateDetails($employee, ['uuid' => $canonical->uuid] + $this->partyData(), [], []);
        app(EmployeeRequestProcessor::class)->applyApprovedRequest($request->fresh(), ['employee_id' => $employee->uuid, 'status' => 'APPROVED']);
        $this->assertSame($canonical->id, $employee->fresh()->partyId);
        $this->assertSame($canonical->id, $request->fresh()->partyId);
        $this->assertSame(['THERAPIST'], $employee->specialities()->pluck('speciality')->all());
        $this->assertSame($data, $request->fresh()->revision->data);
    }

    private function fixture(): array
    {
        $type = LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT']);
        $legalEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id, 'is_active' => true]);
        $this->instance('legalEntity', $legalEntity);
        $party = Party::create(['uuid' => (string) Str::uuid()] + $this->partyData());
        $user = User::create(['uuid' => (string) Str::uuid(), 'party_id' => $party->id, 'email' => Str::uuid().'@example.test', 'password' => bcrypt('test')]);

        return [$legalEntity, $party, $user];
    }

    private function partyData(): array
    {
        return ['tax_id' => '1234567890', 'first_name' => 'Тест', 'last_name' => 'Посада', 'second_name' => null,
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'no_tax_id' => false];
    }

    private function signedPositionRequest(LegalEntity $legalEntity, Party $party, User $user, Division $division, string $code, int $order): EmployeeRequest
    {
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-01',
            'email' => $user->email, 'division_id' => $division->id, 'division_uuid' => $division->uuid,
            'status' => RequestStatus::NEW, 'created_at' => '2024-01-0'.($order + 1).' 12:00:00',
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::SENT,
            'data' => [
                'party' => $this->partyData(), 'documents' => [], 'phones' => [],
                'employee_request_data' => ['position' => 'P8', 'employee_type' => 'SPECIALIST', 'start_date' => '2024-01-01', 'division_id' => $division->id],
                'doctor' => ['specialities' => [[
                    'speciality' => $code, 'speciality_officio' => true, 'level' => 'SECOND', 'qualification_type' => 'AWARDING',
                    'attestation_name' => 'МОЗ', 'attestation_date' => '2024-01-01', 'certificate_number' => 'CERT-'.$code,
                ]]],
            ],
        ]);

        return $request;
    }

    private function remoteEmployee(string $uuid, string $divisionUuid, array $party): array
    {
        return ['id' => $uuid, 'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01',
            'status' => 'APPROVED', 'is_active' => true, 'division' => ['id' => $divisionUuid],
            'party' => ['id' => $party['uuid']] + $this->partyData()];
    }

    private function listResponse(array $rows, bool $withIdentity = true): EHealthResponse
    {
        $raw = Mockery::mock(EHealthResponse::class);
        $raw->shouldReceive('getData')->once()->andReturn($rows);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturnUsing(
            fn (): array => (new ReflectionMethod(EmployeeApi::class, 'validateMany'))->invoke(new EmployeeApi(), $raw, $withIdentity)
        );

        return $response;
    }

    private function newPositionRequest(int $id, string $divisionUuid, string $createdAt, array $party): EmployeeRequest
    {
        $request = new EmployeeRequest([
            'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01',
            'status' => RequestStatus::NEW, 'created_at' => $createdAt,
        ]);
        $request->forceFill(['id' => $id]);
        $request->setRelation('division', new Division(['uuid' => $divisionUuid]));
        $request->setRelation('revision', new Revision(['data' => [
            'party' => $party, 'doctor' => ['specialities' => [['speciality' => $divisionUuid === 'division-a' ? 'THERAPIST' : 'SURGERY']]],
        ]]));

        return $request;
    }
}
