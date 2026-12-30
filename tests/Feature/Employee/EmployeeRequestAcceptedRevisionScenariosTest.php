<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Events\EHealthUserLogin;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Listeners\eHealth\EmployeePendingEditApply;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Revision;
use App\Models\Role as ModelsRole;
use App\Models\User;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestMatcher;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * Matrix for #826: create / party edits / position edits / mixed email acceptances /
 * always latest APPROVED revision / other-MIS upserts without local apply.
 */
class EmployeeRequestAcceptedRevisionScenariosTest extends TestCase
{
    use DatabaseTransactions;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate:fresh', [
            '--path' => [
                database_path('migrations'),
                database_path('migrations/install'),
                database_path('migrations/update/0_1'),
            ],
            '--realpath' => true,
        ]);
    }

    private function makeLegalEntity(): LegalEntity
    {
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        return LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
    }

    private function makeParty(array $overrides = []): Party
    {
        return Party::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Іван',
            'last_name' => 'Тестовий',
            'tax_id' => '1234567890',
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
        ], $overrides));
    }

    private function makeUser(Party $party, string $email = 'worker@example.com'): User
    {
        return User::create([
            'uuid' => (string) Str::uuid(),
            'email' => $email,
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);
    }

    private function makeEmployee(LegalEntity $legalEntity, Party $party, User $user, array $overrides = []): Employee
    {
        return Employee::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'full_name' => trim($party->lastName.' '.$party->firstName),
            'employee_type' => Role::DOCTOR->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'P1',
            'start_date' => '2024-01-10',
            'user_id' => $user->id,
            'party_id' => $party->id,
        ], $overrides));
    }

    /**
     * Create a revision with synthetic party, document, and phone data.
     *
     * @param  LegalEntity  $legalEntity
     * @param  array<string, mixed>  $partyOverrides
     * @param  array<string, mixed>  $employeeOverrides
     * @param  array<string, mixed>  $requestOverrides
     * @param  string|null  $createdAt
     * @return EmployeeRequest
     */
    private function makeRequestWithRevision(
        LegalEntity $legalEntity,
        array $partyOverrides = [],
        array $employeeOverrides = [],
        array $requestOverrides = [],
        ?string $createdAt = null,
    ): EmployeeRequest {
        $request = EmployeeRequest::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::NEW,
            'position' => $employeeOverrides['position'] ?? 'P1',
            'employee_type' => $employeeOverrides['employee_type'] ?? Role::DOCTOR->value,
            'start_date' => $employeeOverrides['start_date'] ?? '2024-01-10',
            'email' => 'worker@example.com',
        ], $requestOverrides));

        // Persist ordering explicitly — Eloquent timestamps can ignore forceFill on create.
        if ($createdAt !== null) {
            EmployeeRequest::whereKey($request->id)->update(['created_at' => $createdAt]);
            $request->refresh();
        }

        $revision = new Revision([
            'status' => RevisionStatus::PENDING,
            'data' => [
                'party' => array_merge([
                    'tax_id' => '1234567890',
                    'first_name' => 'Іван',
                    'last_name' => 'Тестовий',
                    'second_name' => null,
                    'phones' => [
                        ['type' => 'MOBILE', 'number' => '+380000000001'],
                    ],
                    'documents' => [
                        ['type' => 'PASSPORT', 'number' => 'AA111111'],
                    ],
                ], $partyOverrides),
                'employee' => array_merge([
                    'position' => 'P1',
                    'employee_type' => Role::DOCTOR->value,
                    'start_date' => '2024-01-10',
                ], $employeeOverrides),
                'documents' => $partyOverrides['documents'] ?? [
                    ['type' => 'PASSPORT', 'number' => 'AA111111'],
                ],
                'phones' => $partyOverrides['phones'] ?? [
                    ['type' => 'MOBILE', 'number' => '+380000000001'],
                ],
            ],
        ]);
        $request->revision()->save($revision);
        $request->load('revision');

        return $request->fresh(['revision']);
    }

    private function processBatchWithMockedApply(
        array $remoteBatch,
        LegalEntity $legalEntity,
        ?callable $applyAssertion = null,
        int $expectedApplyCount = 1,
    ): void {
        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();

        // Always stub apply — partial-mock withArgs misses fall through to the real method
        // and can abort the DatabaseTransactions connection mid-batch.
        if ($expectedApplyCount === 0) {
            $processor->shouldReceive('applyApprovedRequest')->never();
        } else {
            $processor->shouldReceive('applyApprovedRequest')
                ->times($expectedApplyCount)
                ->with(Mockery::type(EmployeeRequest::class), Mockery::type('array'))
                ->andReturnUsing(function (EmployeeRequest $request, array $payload) use ($applyAssertion): void {
                    if ($applyAssertion !== null) {
                        Assert::assertTrue(
                            $applyAssertion($request, $payload),
                            'Unexpected employee request passed to applyApprovedRequest.'
                        );
                    }
                });
        }

        $processor->processBatch($remoteBatch, $legalEntity);
    }

    /**
     * Create older and newer revisions with distinct synthetic contact details.
     *
     * @return array{LegalEntity, Employee, EmployeeRequest, EmployeeRequest}
     */
    private function makeBatchEditPair(): array
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);
        setPermissionsTeamId($legalEntity->id);
        ModelsRole::findOrCreate(Role::DOCTOR->value, 'web');

        $older = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Старий'],
            requestOverrides: ['employee_id' => $employee->id],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $newer = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: [
                'first_name' => 'Новий',
                'phones' => [['type' => 'MOBILE', 'number' => '+380000000002']],
                'documents' => [['type' => 'PASSPORT', 'number' => 'BB222222']],
            ],
            requestOverrides: ['employee_id' => $employee->id],
            createdAt: now()->toDateTimeString(),
        );

        return [$legalEntity, $employee, $older, $newer];
    }

    /**
     * Apply the latest revision's contact details and defer decision dates missing from the list response.
     *
     * @return void
     */
    #[Test]
    public function batchAppliesLatestContentAndClosesOlderEdits(): void
    {
        [$legalEntity, $employee, $older, $newer] = $this->makeBatchEditPair();
        $unlisted = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: ['employee_id' => $employee->id, 'status' => RequestStatus::SIGNED],
            createdAt: now()->subDays(2)->toDateTimeString(),
        );

        app(EmployeeRequestProcessor::class)->processBatch([
            ['uuid' => $older->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ['uuid' => $newer->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
        ], $legalEntity);

        $this->assertSame('Новий', $employee->party->fresh()->firstName);
        $this->assertSame(['+380000000002'], $employee->party->phones()->pluck('number')->all());
        $this->assertSame(['BB222222'], $employee->party->documents()->pluck('number')->all());
        $this->assertSame(RequestStatus::APPROVED, $newer->fresh()->status);
        $this->assertNull($newer->fresh()->appliedAt);
        $this->assertSame(JobStatus::PARTIAL->value, $newer->fresh()->syncStatus);
        $this->assertNull($employee->fresh()->insertedAt);
        $this->assertSame(RevisionStatus::APPLIED, $newer->revision->fresh()->status);
        $this->assertSame(RequestStatus::APPROVED, $older->fresh()->status);
        $this->assertNull($older->fresh()->appliedAt);
        $this->assertSame(JobStatus::PARTIAL->value, $older->fresh()->syncStatus);
        $this->assertSame(RevisionStatus::OUTDATED, $older->revision->fresh()->status);
        $this->assertSame(RequestStatus::SIGNED, $unlisted->fresh()->status);
        $this->assertNull($unlisted->fresh()->appliedAt);
        $this->assertSame(RevisionStatus::OUTDATED, $unlisted->revision->fresh()->status);

        app(EmployeeRequestProcessor::class)->processBatch([
            ['uuid' => $unlisted->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
        ], $legalEntity);

        $unlisted->refresh();
        $this->assertSame(RequestStatus::APPROVED, $unlisted->status);
        $this->assertSame(JobStatus::PARTIAL->value, $unlisted->syncStatus);
        $this->assertNull($unlisted->appliedAt);
        $this->assertSame(RevisionStatus::OUTDATED, $unlisted->revision->status);
        $this->assertSame('Новий', $employee->party->fresh()->firstName);
    }

    /**
     * Retry both edits together after a unique employee becomes available.
     *
     * @return void
     */
    #[Test]
    public function unresolvedEmployeeDefersBothEditsUntilTheNextListSync(): void
    {
        [$legalEntity, $employee, $older, $newer] = $this->makeBatchEditPair();
        $batch = [];
        foreach ([$older, $newer] as $request) {
            $request->update(['sync_status' => JobStatus::PARTIAL->value]);
            $batch[] = ['uuid' => $request->uuid, 'status' => 'APPROVED', 'updated_at' => '2024-01-12T12:00:00Z'];
        }

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldReceive('findApprovedForRequest')->twice()->andReturn(null, ['uuid' => $employee->uuid]);
        $processor = new EmployeeRequestProcessor($matcher);
        $processor->processBatch($batch, $legalEntity);

        foreach ([$older, $newer] as $request) {
            $this->assertSame(RequestStatus::NEW, $request->refresh()->status);
            $this->assertSame(JobStatus::FAILED->value, $request->syncStatus);
            $this->assertNull($request->appliedAt);
            $this->assertSame(RevisionStatus::PENDING, $request->revision->status);
        }

        $processor->processBatch($batch, $legalEntity);
        $this->assertSame('Новий', $employee->party->fresh()->firstName);
        $this->assertSame(JobStatus::COMPLETED->value, $newer->refresh()->syncStatus);
        $this->assertSame(RevisionStatus::APPLIED, $newer->revision->status);
        $this->assertSame(JobStatus::COMPLETED->value, $older->refresh()->syncStatus);
        $this->assertSame(RevisionStatus::OUTDATED, $older->revision->status);
    }

    /**
     * A failed employee search must still fail the page and preserve the original exception.
     *
     * @return void
     */
    #[Test]
    public function employeeSearchConnectionFailureStillFailsTheBatch(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makeRequestWithRevision($legalEntity);
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->once()->andThrow(new EHealthConnectionException('Search unavailable'));
        $this->instance(EmployeeApi::class, $api);

        $this->assertThrows(
            fn() => app(EmployeeRequestProcessor::class)->processBatch([
                ['uuid' => $request->uuid, 'status' => 'APPROVED'],
            ], $legalEntity),
            EHealthConnectionException::class,
            'Search unavailable',
        );
        $this->assertSame(RequestStatus::NEW, $request->refresh()->status);
        $this->assertNull($request->syncStatus);
    }

    /**
     * Report the failed edit after saving unrelated requests and keep both edits eligible for retry.
     *
     * @return void
     */
    #[Test]
    public function failedLatestApplyLeavesBothEditsPendingForRetry(): void
    {
        [$legalEntity, $employee, $older, $newer] = $this->makeBatchEditPair();
        $validRevision = $newer->revision->data;
        $invalidRevision = $validRevision;
        unset($invalidRevision['party']['tax_id']);
        $newer->revision->update(['data' => $invalidRevision]);
        $otherParty = $this->makeParty(['tax_id' => '0987654321']);
        $otherUser = $this->makeUser($otherParty, 'other-worker@example.com');
        $otherEmployee = $this->makeEmployee($legalEntity, $otherParty, $otherUser);
        $otherRequest = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Інший', 'tax_id' => '0987654321'],
            requestOverrides: ['employee_id' => $otherEmployee->id],
        );
        $newRequestUuid = (string) Str::uuid();
        $batch = [
            ['uuid' => $older->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ['uuid' => $newer->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ['uuid' => $otherRequest->uuid, 'status' => 'APPROVED', 'employee_id' => $otherEmployee->uuid],
            ['uuid' => $newRequestUuid, 'status' => 'NEW'],
        ];
        $processor = app(EmployeeRequestProcessor::class);

        $this->assertThrows(
            fn() => $processor->processBatch($batch, $legalEntity),
            RuntimeException::class,
            'Cannot apply approved request: Tax ID is missing.',
        );

        foreach ([$older, $newer] as $request) {
            $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
            $this->assertNull($request->fresh()->appliedAt);
            $this->assertSame(RevisionStatus::PENDING, $request->revision->fresh()->status);
        }
        $this->assertSame('Іван', $employee->party->fresh()->firstName);
        $this->assertSame('Інший', $otherParty->fresh()->firstName);
        $this->assertSame(RequestStatus::APPROVED, $otherRequest->fresh()->status);
        $this->assertSame(RevisionStatus::APPLIED, $otherRequest->revision->fresh()->status);
        $this->assertDatabaseHas('employee_requests', [
            'uuid' => $newRequestUuid,
            'legal_entity_id' => $legalEntity->id,
            'sync_status' => JobStatus::PARTIAL->value,
        ]);

        $newer->revision->update(['data' => $validRevision]);
        $processor->processBatch($batch, $legalEntity);

        $this->assertSame('Новий', $employee->party->fresh()->firstName);
        $this->assertSame(RequestStatus::APPROVED, $newer->fresh()->status);
        $this->assertSame(RevisionStatus::APPLIED, $newer->revision->fresh()->status);
        $this->assertSame(RequestStatus::APPROVED, $older->fresh()->status);
        $this->assertSame(RevisionStatus::OUTDATED, $older->revision->fresh()->status);
    }

    /**
     * Report a failed superseded edit after rolling back the latest edit and both requests.
     *
     * @return void
     */
    #[Test]
    public function supersededCloseFailureRollsBackAppliedContentAndBothRequests(): void
    {
        [$legalEntity, $employee, $older, $newer] = $this->makeBatchEditPair();
        $dispatcher = EmployeeRequest::getEventDispatcher();
        EmployeeRequest::setEventDispatcher(clone $dispatcher);
        $closeAttemptedAfterApply = false;

        try {
            EmployeeRequest::updating(function (EmployeeRequest $request) use ($older, $newer, &$closeAttemptedAfterApply): void {
                if ($request->id === $older->id && $request->status === RequestStatus::APPROVED) {
                    $closeAttemptedAfterApply = $newer->fresh()->status === RequestStatus::APPROVED;

                    throw new RuntimeException('Simulated superseded request write failure.');
                }
            });

            $this->assertThrows(
                fn() => app(EmployeeRequestProcessor::class)->processBatch([
                    ['uuid' => $older->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
                    ['uuid' => $newer->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
                ], $legalEntity),
                RuntimeException::class,
                'Simulated superseded request write failure.',
            );
        } finally {
            EmployeeRequest::setEventDispatcher($dispatcher);
        }

        $this->assertTrue($closeAttemptedAfterApply);
        $this->assertSame('Іван', $employee->party->fresh()->firstName);
        $this->assertSame([], $employee->party->phones()->pluck('number')->all());
        $this->assertSame([], $employee->party->documents()->pluck('number')->all());
        foreach ([$older, $newer] as $request) {
            $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
            $this->assertNull($request->fresh()->appliedAt);
            $this->assertSame(RevisionStatus::PENDING, $request->revision->fresh()->status);
        }
    }

    /**
     * A single approval must enforce the same account and date checks as a later bulk sync.
     *
     * @param  string  $type
     * @param  bool  $transfer
     * @return void
     */
    #[Test]
    #[TestWith(['OWNER', false])]
    #[TestWith(['OWNER', true])]
    #[TestWith(['ASSISTANT', false])]
    public function singleApprovalLimitsLinksAndRolesToEligibleAccounts(string $type, bool $transfer): void
    {
        $entity = $this->makeLegalEntity();
        setPermissionsTeamId($entity->id);
        $party = $this->makeParty();
        $direct = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2025-01-01 00:00:00']);
        $earlier = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2022-01-01 00:00:00']);
        $later = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-01-01 00:00:00']);
        $unrelated = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2021-01-01 00:00:00']);
        foreach (activeGuards() as $guard) {
            foreach ([$type, 'HR', 'REORGANIZATION_OWNER'] as $role) {
                ModelsRole::findOrCreate($role, $guard);
            }
        }
        foreach ([$earlier, $later] as $account) {
            $this->makeEmployee($entity, $party, $account, ['employee_type' => 'HR', 'position' => 'P2']);
        }
        $employee = $this->makeEmployee($entity, $party, $transfer ? $earlier : $direct, [
            'employee_type' => $type, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        if ($transfer) {
            Repository::party()->syncUserEmployeesAndRoles($party, $entity);
            $this->assertTrue($earlier->fresh()->hasRole('OWNER', 'ehealth'));
        }
        $request = $this->makeRequestWithRevision($entity, employeeOverrides: ['employee_type' => $type], requestOverrides: [
            'employee_id' => $employee->id, 'user_id' => $direct->id, 'party_id' => $party->id,
            'email' => $direct->email, 'start_date' => null,
        ]);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid, 'status' => 'APPROVED', 'updated_at' => '2026-01-01T00:00:00Z',
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $result = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $entity);
        $this->assertSame(EmployeeRequestProcessor::OUTCOME_APPROVED, $result['outcome']);

        $eligible = $type === 'OWNER' ? [$direct->id] : [$direct->id, $earlier->id];
        foreach (['approval', 'bulk'] as $stage) {
            if ($stage === 'bulk') {
                Repository::employee()->syncEmployeeAccounts([], $entity);
            }
            $this->assertSame($direct->id, $employee->fresh()->userId);
            $this->assertEqualsCanonicalizing($eligible, $employee->users()->get()->modelKeys(), $stage);
            foreach (activeGuards() as $guard) {
                foreach ([$direct, $earlier, $later, $unrelated] as $account) {
                    $expected = in_array($account->id, $eligible, true);
                    $this->assertSame($expected, $account->fresh()->hasRole($type, $guard), $stage);
                    $this->assertSame($expected && $type === 'OWNER', $account->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
                }
                $this->assertTrue($later->fresh()->hasRole('HR', $guard));
                $this->assertTrue($earlier->fresh()->hasRole('HR', $guard));
            }
        }
    }

    /**
     * A new position can be inherited only after its original approval date is known.
     *
     * @param  string|null  $decisionDate
     * @return void
     */
    #[Test]
    #[TestWith(['2024-06-15T12:00:00Z'])]
    #[TestWith([null])]
    public function creationApprovalUsesTheDecisionDateBeforeAssigningInheritedAccess(?string $decisionDate): void
    {
        $entity = $this->makeLegalEntity();
        setPermissionsTeamId($entity->id);
        $party = $this->makeParty();
        $direct = User::factory()->create(['party_id' => null, 'inserted_at' => '2025-01-01 00:00:00']);
        $earlier = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-03-01 00:00:00']);
        $this->makeEmployee($entity, $party, $earlier, ['employee_type' => 'HR', 'position' => 'P2']);
        foreach (activeGuards() as $guard) {
            ModelsRole::findOrCreate('ASSISTANT', $guard);
            ModelsRole::findOrCreate('HR', $guard);
        }
        $request = $this->makeRequestWithRevision($entity, employeeOverrides: ['employee_type' => 'ASSISTANT'], requestOverrides: [
            'user_id' => $direct->id, 'party_id' => $party->id, 'email' => $direct->email,
        ]);

        app(EmployeeRequestProcessor::class)->applyApprovedRequest($request, [
            'employee_id' => (string) Str::uuid(), 'status' => 'APPROVED', 'is_active' => true, 'updated_at' => $decisionDate,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'start_date' => '2024-01-10',
        ]);

        $employee = $request->fresh()->employee;
        $this->assertSame($party->id, $direct->fresh()->partyId);
        $this->assertSame($direct->id, $employee->userId);
        $this->assertEqualsCanonicalizing(
            $decisionDate ? [$direct->id, $earlier->id] : [$direct->id],
            $employee->users()->get()->modelKeys(),
        );
        foreach (activeGuards() as $guard) {
            $this->assertTrue($direct->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertSame($decisionDate !== null, $earlier->fresh()->hasRole('ASSISTANT', $guard));
        }
    }

    /**
     * Clean up a previously granted role even after its invalid pivot was already removed.
     *
     * @param  bool  $hasPivot
     * @param  bool  $hasOtherPosition
     * @return void
     */
    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function staleInheritanceIsRemovedUnlessAnotherPositionGrantsTheRole(bool $hasPivot, bool $hasOtherPosition): void
    {
        $entity = $this->makeLegalEntity();
        setPermissionsTeamId($entity->id);
        $party = $this->makeParty();
        $direct = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2022-01-01 00:00:00']);
        $later = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-01-01 00:00:00']);
        $old = $this->makeEmployee($entity, $party, $direct, [
            'employee_type' => 'ASSISTANT', 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        if ($hasPivot) {
            $old->users()->attach($later->id);
        }
        if ($hasOtherPosition) {
            $other = $this->makeEmployee($entity, $party, $later, ['employee_type' => 'ASSISTANT', 'position' => 'P2']);
        }
        foreach (activeGuards() as $guard) {
            $this->actingAs($later, $guard);
            $permission = Permission::findOrCreate('assistant:write', $guard);
            $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legalEntityTypeId]);
            $role = ModelsRole::findOrCreate('ASSISTANT', $guard);
            $role->givePermissionTo($permission);
            $later->assignRole($role);
            $later->unsetRelation('roles')->givePermissionTo($permission);
        }
        session()->put('single_role_login', 'ASSISTANT');

        Repository::party()->syncUserEmployeesAndRoles($party, $entity);

        $this->assertDatabaseMissing('employee_users', ['employee_id' => $old->id, 'user_id' => $later->id]);
        if ($hasOtherPosition) {
            $this->assertDatabaseHas('employee_users', ['employee_id' => $other->id, 'user_id' => $later->id]);
        }
        foreach (activeGuards() as $guard) {
            $this->assertSame($hasOtherPosition, $later->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertSame($hasOtherPosition, $later->fresh()->hasDirectPermission(Permission::findByName('assistant:write', $guard)));
        }
    }

    #[Test]
    public function create_owner_stays_pending_until_email_approved(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makeRequestWithRevision(
            $legalEntity,
            employeeOverrides: ['employee_type' => Role::OWNER->value],
            requestOverrides: [
                'employee_type' => Role::OWNER->value,
                'employee_id' => null,
            ],
        );
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'NEW',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldNotReceive('findApprovedForRequest');
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();
        $processor->shouldNotReceive('applyApprovedRequest');

        $result = $processor->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
        $this->assertNull($request->fresh()->appliedAt);
    }

    #[Test]
    public function create_employee_applies_only_when_remote_approved(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makeRequestWithRevision($legalEntity, requestOverrides: ['employee_id' => null]);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $employeeUuid = (string) Str::uuid();

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'APPROVED',
            'legal_entity_id' => $legalEntity->uuid,
            'position' => 'P1',
            'employee_type' => Role::DOCTOR->value,
            'start_date' => '2024-01-10',
            'updated_at' => '2024-06-15T12:00:00Z',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldReceive('findApprovedForRequest')->once()->andReturn([
            'uuid' => $employeeUuid,
            'status' => 'APPROVED',
        ]);
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();
        $processor->shouldReceive('applyApprovedRequest')->once()->withArgs(
            function (EmployeeRequest $req, array $payload) use ($request, $employeeUuid): bool {
                return $req->is($request)
                    && ($payload['employee_id'] ?? null) === $employeeUuid
                    && ($payload['status'] ?? null) === 'APPROVED';
            }
        );

        $result = $processor->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_APPROVED, $result['outcome']);
    }

    /**
     * Select only the latest approved party edit when synthetic contact details differ.
     *
     * @return void
     */
    #[Test]
    public function consecutive_party_edits_apply_only_latest_approved_in_batch(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);

        $older = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: [
                'first_name' => 'Старий',
                'phones' => [['type' => 'MOBILE', 'number' => '+380000000001']],
                'documents' => [['type' => 'PASSPORT', 'number' => 'AA111111']],
            ],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $newer = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: [
                'first_name' => 'Новий',
                'phones' => [['type' => 'MOBILE', 'number' => '+380000000002']],
                'documents' => [['type' => 'PASSPORT', 'number' => 'BB222222']],
            ],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->toDateTimeString(),
        );

        $this->processBatchWithMockedApply(
            [
                ['uuid' => $older->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
                ['uuid' => $newer->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ],
            $legalEntity,
            applyAssertion: fn (EmployeeRequest $req): bool => $req->id === $newer->id,
            expectedApplyCount: 1,
        );

        $olderFresh = $older->fresh(['revision']);
        $this->assertSame(RequestStatus::APPROVED, $olderFresh->status);
        $this->assertNull($olderFresh->appliedAt);
        $this->assertSame(JobStatus::PARTIAL->value, $olderFresh->syncStatus);
        $this->assertSame(RevisionStatus::OUTDATED, $olderFresh->revision->status);
        $this->assertSame(RequestStatus::NEW, $newer->fresh()->status);
    }

    #[Test]
    public function consecutive_position_edits_apply_only_latest_approved_in_batch(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);

        $older = $this->makeRequestWithRevision(
            $legalEntity,
            employeeOverrides: ['position' => 'P1', 'start_date' => '2024-01-10'],
            requestOverrides: [
                'employee_id' => $employee->id,
                'email' => $user->email,
                'position' => 'P1',
            ],
            createdAt: now()->subHours(2)->toDateTimeString(),
        );
        $newer = $this->makeRequestWithRevision(
            $legalEntity,
            employeeOverrides: ['position' => 'P2', 'start_date' => '2024-06-01'],
            requestOverrides: [
                'employee_id' => $employee->id,
                'email' => $user->email,
                'position' => 'P2',
                'start_date' => '2024-06-01',
            ],
            createdAt: now()->toDateTimeString(),
        );

        $this->processBatchWithMockedApply(
            [
                ['uuid' => $older->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
                ['uuid' => $newer->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ],
            $legalEntity,
            applyAssertion: fn (EmployeeRequest $req): bool => $req->id === $newer->id
                && data_get($req->revision->data, 'employee.position') === 'P2',
        );

        $this->assertSame(RevisionStatus::OUTDATED, $older->fresh(['revision'])->revision->status);
    }

    #[Test]
    public function mixed_acceptance_applies_approved_and_leaves_newer_pending_then_applies_on_next_sync(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);

        $first = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Перший'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->subDays(2)->toDateTimeString(),
        );
        $second = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Другий'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->subDay()->toDateTimeString(),
        );

        // Round 1: first accepted on email, second still waiting.
        $this->processBatchWithMockedApply(
            [
                ['uuid' => $first->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
                ['uuid' => $second->uuid, 'status' => 'NEW'],
            ],
            $legalEntity,
            applyAssertion: fn (EmployeeRequest $req): bool => $req->id === $first->id,
        );

        $this->assertSame(RequestStatus::NEW, $second->fresh()->status);
        $this->assertNull($second->fresh()->appliedAt);

        // Round 2: second accepted later — must apply second (latest accepted content).
        $this->processBatchWithMockedApply(
            [
                ['uuid' => $second->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ],
            $legalEntity,
            applyAssertion: fn (EmployeeRequest $req): bool => $req->id === $second->id
                && data_get($req->revision->data, 'party.first_name') === 'Другий',
        );
    }

    /**
     * Keep a rejected revision outdated while its decision date is fetched.
     *
     * @return void
     */
    #[Test]
    public function reject_then_accept_newer_edit_never_applies_rejected_revision(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);

        $rejected = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Відхилений'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $accepted = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Прийнятий'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->toDateTimeString(),
        );

        $this->processBatchWithMockedApply(
            [
                ['uuid' => $rejected->uuid, 'status' => 'REJECTED'],
                ['uuid' => $accepted->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ],
            $legalEntity,
            applyAssertion: fn (EmployeeRequest $req): bool => $req->id === $accepted->id,
        );

        $rejectedFresh = $rejected->fresh(['revision']);
        $this->assertSame(RequestStatus::REJECTED, $rejectedFresh->status);
        $this->assertNull($rejectedFresh->appliedAt);
        $this->assertSame(JobStatus::PARTIAL->value, $rejectedFresh->syncStatus);
        $this->assertSame(RevisionStatus::OUTDATED, $rejectedFresh->revision->status);
    }

    /**
     * Mark only older revisions outdated and keep their requests pending until eHealth reports a decision.
     *
     * @return void
     */
    #[Test]
    public function mark_older_pending_edits_superseded_after_newer_apply(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);
        $appliedCreatedAt = now()->toDateTimeString();

        $olderPending = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Вчора'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $sameTimestampOlder = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: ['employee_id' => $employee->id],
            createdAt: $appliedCreatedAt,
        );
        $applied = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Сьогодні'],
            requestOverrides: [
                'employee_id' => $employee->id,
                'email' => $user->email,
                'status' => RequestStatus::APPROVED,
                'applied_at' => now(),
            ],
            createdAt: $appliedCreatedAt,
        );
        $applied->revision?->update(['status' => RevisionStatus::APPLIED]);

        $sameTimestampNewer = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: ['employee_id' => $employee->id],
            createdAt: $appliedCreatedAt,
        );
        $newerPending = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: ['employee_id' => $employee->id],
            createdAt: now()->addDay()->toDateTimeString(),
        );
        $foreignRequest = $this->makeRequestWithRevision(
            $this->makeLegalEntity(),
            requestOverrides: ['employee_id' => $employee->id],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $otherEmployee = $this->makeEmployee($legalEntity, $party, $user);
        $otherRequest = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: ['employee_id' => $otherEmployee->id],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $draft = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: ['employee_id' => $employee->id, 'uuid' => null],
            createdAt: now()->subDay()->toDateTimeString(),
        );

        app(EmployeeRequestProcessor::class)->markOlderPendingEditsSuperseded($applied);

        $olderFresh = $olderPending->fresh(['revision']);
        $this->assertSame(RequestStatus::NEW, $olderFresh->status);
        $this->assertNull($olderFresh->appliedAt);
        $this->assertSame(RevisionStatus::OUTDATED, $olderFresh->revision->status);
        $this->assertSame(RequestStatus::NEW, $sameTimestampOlder->fresh()->status);
        $this->assertSame(RevisionStatus::OUTDATED, $sameTimestampOlder->revision->fresh()->status);
        foreach ([$sameTimestampNewer, $newerPending, $foreignRequest, $otherRequest, $draft] as $untouched) {
            $this->assertSame(RequestStatus::NEW, $untouched->fresh()->status);
            $this->assertNull($untouched->fresh()->appliedAt);
            $this->assertSame(RevisionStatus::PENDING, $untouched->revision->fresh()->status);
        }
    }

    #[Test]
    public function login_apply_syncs_only_latest_pending_edit_per_employee_in_current_le(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $otherLe = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party, 'shared@example.com');
        $employee = $this->makeEmployee($legalEntity, $party, $user);
        $otherEmployee = $this->makeEmployee($otherLe, $party, $user, [
            'uuid' => (string) Str::uuid(),
        ]);

        $olderSameLe = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Старий'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->subDay()->toDateTimeString(),
        );
        $latestSameLe = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Новий'],
            requestOverrides: ['employee_id' => $employee->id, 'email' => $user->email],
            createdAt: now()->toDateTimeString(),
        );
        $foreignLe = $this->makeRequestWithRevision(
            $otherLe,
            partyOverrides: ['first_name' => 'ЧужийМІС'],
            requestOverrides: ['employee_id' => $otherEmployee->id, 'email' => $user->email],
            createdAt: now()->toDateTimeString(),
        );

        $processor = Mockery::mock(EmployeeRequestProcessor::class);
        $processor->shouldReceive('syncSinglePendingRequest')
            ->once()
            ->withArgs(fn (EmployeeRequest $synced, LegalEntity $le): bool => $synced->id === $latestSameLe->id
                && $le->id === $legalEntity->id
                && $synced->id !== $olderSameLe->id
                && $synced->id !== $foreignLe->id)
            ->andReturn([
                'outcome' => EmployeeRequestProcessor::OUTCOME_APPROVED,
                'message' => 'ok',
            ]);
        $processor->shouldReceive('markOlderPendingEditsSuperseded')
            ->once()
            ->withArgs(fn (EmployeeRequest $applied): bool => $applied->id === $latestSameLe->id);
        $this->instance(EmployeeRequestProcessor::class, $processor);

        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
        app(EmployeePendingEditApply::class)->handle(new EHealthUserLogin(
            $user,
            $legalEntity,
            (string) Str::uuid(),
            ['employee_request:read']
        ));
    }

    #[Test]
    public function other_mis_remote_only_requests_are_upserted_partial_without_local_apply(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $foreignUuid = (string) Str::uuid();

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();
        $processor->shouldNotReceive('applyApprovedRequest');

        $processor->processBatch([
            [
                'uuid' => $foreignUuid,
                'status' => 'APPROVED',
                'inserted_at' => now()->toIso8601String(),
                'employee_id' => (string) Str::uuid(),
            ],
        ], $legalEntity);

        $imported = EmployeeRequest::query()->where('uuid', $foreignUuid)->first();

        $this->assertNotNull($imported);
        $this->assertSame($legalEntity->id, $imported->legalEntityId);
        $this->assertSame(RequestStatus::APPROVED, $imported->status);
        $this->assertSame(JobStatus::PARTIAL->value, $imported->syncStatus);
        $this->assertNull($imported->revision);
        $this->assertNull($imported->appliedAt);
    }

    #[Test]
    public function create_and_edit_approved_in_same_batch_both_apply_independently(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $party = $this->makeParty();
        $user = $this->makeUser($party);
        $employee = $this->makeEmployee($legalEntity, $party, $user);

        $create = $this->makeRequestWithRevision(
            $legalEntity,
            requestOverrides: [
                'employee_id' => null,
                'email' => 'newhire@example.com',
            ],
            createdAt: now()->subHour()->toDateTimeString(),
        );
        $edit = $this->makeRequestWithRevision(
            $legalEntity,
            partyOverrides: ['first_name' => 'Оновлений'],
            requestOverrides: [
                'employee_id' => $employee->id,
                'email' => $user->email,
            ],
            createdAt: now()->toDateTimeString(),
        );

        $appliedIds = [];
        $this->processBatchWithMockedApply(
            [
                ['uuid' => $create->uuid, 'status' => 'APPROVED', 'employee_id' => (string) Str::uuid()],
                ['uuid' => $edit->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid],
            ],
            $legalEntity,
            applyAssertion: function (EmployeeRequest $req) use (&$appliedIds): bool {
                $appliedIds[] = $req->id;

                return true;
            },
            expectedApplyCount: 2,
        );

        sort($appliedIds);
        $this->assertSame([$create->id, $edit->id], $appliedIds);
    }
}
