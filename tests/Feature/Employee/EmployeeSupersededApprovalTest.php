<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Events\EHealthUserLogin;
use App\Jobs\CompleteSync;
use App\Jobs\EmployeeRequestDetailsUpsert;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Listeners\eHealth\EmployeeCreate;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestProcessor;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\TestCase;

class EmployeeSupersededApprovalTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('batchScenarios')]
    public function test_account_sync_uses_the_edit_applied_in_the_batch(?string $olderSyncStatus, bool $newAccountExists): void
    {
        [$legalEntity, $employee, $oldUser, $newUser, , , $newer] = $this->makeBatch($olderSyncStatus, $newAccountExists);

        $selected = Repository::employee()->requestForEmployeeDetails($employee->fresh(), null, $employee->getRawOriginal('start_date'));
        Repository::employee()->syncEmployeeAccounts([], $legalEntity);

        $this->assertSame($newer->id, $selected?->id);
        $this->assertSame($newUser?->id ?? $oldUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertSame(!$newAccountExists, $oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertSame(!$newAccountExists, $oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            if ($newUser) {
                $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
                $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            }
        }
    }

    public static function batchScenarios(): array
    {
        return [
            'older COMPLETED, new account exists' => [JobStatus::COMPLETED->value, true],
            'older PARTIAL, new account exists' => [JobStatus::PARTIAL->value, true],
            'older null sync status, new account exists' => [null, true],
            'older COMPLETED, new account absent' => [JobStatus::COMPLETED->value, false],
            'older PARTIAL, new account absent' => [JobStatus::PARTIAL->value, false],
            'older null sync status, new account absent' => [null, false],
        ];
    }

    #[DataProvider('loginScenarios')]
    public function test_login_recovery_uses_the_edit_actually_applied(bool $useNewEmail): void
    {
        [$legalEntity, $employee, $oldUser, , $email] = $this->makeBatch(JobStatus::COMPLETED->value, false);
        // Recover a position whose account has not been linked yet.
        $employee->update(['user_id' => null]);
        $newUser = User::factory()->create(['email' => $email, 'party_id' => null, 'inserted_at' => '2025-01-01 00:00:00']);
        $loginUser = $useNewEmail ? $newUser : $oldUser;

        Repository::employee()->linkAccountFromApprovedEdit($loginUser, $legalEntity);

        $this->assertSame($useNewEmail ? $newUser->id : null, $employee->fresh()->userId);
        $this->assertSame($useNewEmail ? $employee->partyId : null, $newUser->fresh()->partyId);
        if ($useNewEmail) {
            foreach (activeGuards() as $guard) {
                $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
            }
        }
    }

    public static function loginScenarios(): array
    {
        return ['new email recovers the account' => [true], 'obsolete email cannot recover the account' => [false]];
    }

    /**
     * Replaying an imported approved request must not change the employee, revision or current account.
     *
     * @param  string  $scenario
     * @param  string  $type
     * @return void
     */
    #[TestWith(['outdated', 'OWNER'])]
    #[TestWith(['earlier approved request', 'OWNER'])]
    #[TestWith(['earlier approved request', 'HR'])]
    #[TestWith(['request approved during lookup', 'HR'])]
    public function test_login_ignores_superseded_imports(string $scenario, string $type): void
    {
        [$entity, $employee, $old, $current, , $older, $newer] = $this->makeBatch(JobStatus::COMPLETED->value, true);
        Repository::employee()->syncEmployeeAccounts([], $entity);
        $this->assertSame($current->id, $employee->fresh()->userId);
        $employee->refresh()->update(['employee_type' => $type]);
        $older->refresh()->update(['start_date' => '2024-01-01', 'user_id' => null, 'employee_type' => $type]);
        $newer->refresh()->update(['employee_type' => $type]);
        $data = $older->revision->data;
        $data['party']['first_name'] = 'Latest';
        $data['party']['second_name'] = null;
        $data['employee_request_data']['employee_type'] = $type;
        $older->revision->update([
            'data' => $data,
            'status' => $scenario === 'outdated' ? RevisionStatus::OUTDATED : RevisionStatus::APPLIED,
        ]);
        if ($scenario === 'outdated') {
            // No other approved request remains to exclude this one by date.
            $newer->delete();
        }
        $before = $employee->fresh()->getRawOriginal();
        $revision = $older->fresh()->revision->getRawOriginal();
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
        $api = Mockery::mock(EmployeeApi::class);
        if ($scenario === 'request approved during lookup') {
            $newer->update(['status' => 'NEW']);
            $remote = [[
                'uuid' => $employee->uuid, 'employee_type' => $type, 'position' => 'P1', 'is_active' => true,
                'start_date' => '2024-01-01', 'status' => 'APPROVED', 'party' => $data['party'],
            ]];
            $api->shouldReceive('getMany')->once()->andReturnUsing(function () use ($remote, $newer): EHealthResponse {
                $newer->update(['status' => 'APPROVED']);

                return new EHealthResponse(new Response(200), fn () => $remote);
            });
        } else {
            $api->shouldNotReceive('getMany');
        }
        $this->instance(EmployeeApi::class, $api);
        (new EmployeeCreate())->handle(new EHealthUserLogin($old, $entity, $old->uuid, []));

        $this->assertSame($before, $employee->fresh()->getRawOriginal());
        $this->assertSame($revision, $older->fresh()->revision->getRawOriginal());
        $this->assertNull($older->fresh()->userId);
        $this->assertSame([$current->id], $employee->users()->get()->modelKeys());
    }

    public function test_completed_superseded_request_does_not_override_the_transfer_when_the_job_chain_finishes(): void
    {
        [$legalEntity, $employee, $oldUser, $newUser] = $this->makeBatch(JobStatus::COMPLETED->value, true);
        $job = new EmployeeRequestsSyncAll($legalEntity);

        $nextJob = new ReflectionMethod($job, 'getNextEntityJob')->invoke($job);

        $this->assertInstanceOf(CompleteSync::class, $nextJob);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertFalse($oldUser->fresh()->hasRole('OWNER', 'ehealth'));
    }

    /**
     * Run the batch's follow-up job when the superseded request would sort ahead of the applied edit.
     *
     * @param  string  $remoteUpdatedAt
     * @param  bool  $olderHasHigherId
     * @return void
     */
    #[DataProvider('supersededRefreshScenarios')]
    public function test_refresh_keeps_the_superseded_revision_outdated(string $remoteUpdatedAt, bool $olderHasHigherId): void
    {
        [$legalEntity, $employee, $oldUser, $newUser, , $older, $newer] = $this->makeBatch(
            JobStatus::COMPLETED->value,
            true,
            $olderHasHigherId,
            olderUpdatedAt: null,
        );
        $this->assertSame($olderHasHigherId, $older->id > $newer->id);
        $this->assertSame(JobStatus::PARTIAL->value, $older->fresh()->syncStatus);
        $nextJob = new ReflectionMethod(EmployeeRequestsSyncAll::class, 'getNextEntityJob')->invoke(new EmployeeRequestsSyncAll($legalEntity));
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $nextJob);
        $this->assertSame($older->id, $nextJob->employeeRequest->id);

        $details = [
            'uuid' => $older->uuid,
            'legal_entity_uuid' => $legalEntity->uuid,
            'status' => 'APPROVED',
            'employee_type' => 'OWNER',
            'position' => 'P1',
            'inserted_at' => '2024-01-01T12:00:00Z',
            'updated_at' => $remoteUpdatedAt,
            'email' => $oldUser->email,
            'party' => $older->fresh()->revision->data['party'] + ['documents' => [], 'phones' => []],
        ];
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($older->uuid)->andReturn(new EHealthResponse(
            new Response(200, [], json_encode(['data' => $details], JSON_THROW_ON_ERROR)),
            fn (): array => $details,
            new EmployeeRequestApi()->mapRequestCreate(...),
        ));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($older->uuid)->andReturn(new EHealthResponse(
            new Response(200),
            fn (): array => ['employee_id' => $employee->uuid],
        ));
        $this->instance(EmployeeRequestApi::class, $api);

        Bus::fake();
        $nextJob->withFakeBatch(options: [
            'token' => Crypt::encryptString('sync-test-token'),
            'user' => $oldUser,
            'sync_entity' => EmployeeRequestsSyncAll::ENTITY,
        ]);
        $nextJob->middleware();
        $nextJob->handle();

        $older->refresh();
        $this->assertSame(JobStatus::COMPLETED->value, $older->syncStatus);
        $this->assertTrue($older->appliedAt->equalTo(Carbon::parse($remoteUpdatedAt)));
        $this->assertSame($remoteUpdatedAt, $older->revision->ehealthResponse['data']['updated_at']);
        $this->assertSame($employee->uuid, $older->revision->data['employee_uuid']);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame(RevisionStatus::OUTDATED, $older->revision->status);
        $this->assertFalse($oldUser->fresh()->hasRole('OWNER', 'ehealth'));
        $this->assertTrue($newUser->fresh()->hasRole('OWNER', 'ehealth'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function supersededRefreshScenarios(): array
    {
        return [
            'superseded request has a later eHealth update' => ['2024-02-03T12:00:00Z', false],
            'same eHealth update time, superseded request has a higher local ID' => ['2024-02-02T12:00:00Z', true],
        ];
    }

    public function test_account_sync_accepts_an_approval_without_a_local_revision(): void
    {
        [$legalEntity, $employee, , $newUser, , , $newer] = $this->makeBatch(JobStatus::COMPLETED->value, true);
        $newer->revision->forceDelete();

        $selected = Repository::employee()->requestForEmployeeDetails($employee->fresh(), null, $employee->getRawOriginal('start_date'));
        Repository::employee()->syncEmployeeAccounts([], $legalEntity);

        $this->assertSame($newer->id, $selected?->id);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
    }

    public function test_login_recovery_accepts_an_approval_without_a_local_revision(): void
    {
        [$legalEntity, $employee, , , $email, , $newer] = $this->makeBatch(JobStatus::COMPLETED->value, false);
        $newer->revision->forceDelete();
        $employee->update(['user_id' => null]);
        $newUser = User::factory()->create(['email' => $email, 'party_id' => null, 'inserted_at' => '2025-01-01 00:00:00']);

        Repository::employee()->linkAccountFromApprovedEdit($newUser, $legalEntity);

        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame($employee->partyId, $newUser->fresh()->partyId);
    }

    public function test_an_outdated_revision_cannot_be_used_as_the_only_linked_request(): void
    {
        [, $employee, , , , , $newer] = $this->makeBatch(JobStatus::COMPLETED->value, true);
        $newer->delete();

        $selected = Repository::employee()->requestForEmployeeDetails($employee->fresh(), null, $employee->getRawOriginal('start_date'));

        $this->assertNull($selected);
    }

    public function test_an_unresolved_winning_approval_keeps_the_current_account_link(): void
    {
        [$legalEntity, $employee, $oldUser, , , , $newer] = $this->makeBatch(JobStatus::COMPLETED->value, true);
        $newer->refresh()->update(['sync_status' => JobStatus::PARTIAL->value]);
        $this->assertSame(JobStatus::PARTIAL->value, $newer->fresh()->syncStatus);

        $selected = Repository::employee()->requestForEmployeeDetails($employee->fresh(), null, $employee->getRawOriginal('start_date'));
        Repository::employee()->syncEmployeeAccounts([], $legalEntity);

        $this->assertSame($newer->id, $selected?->id);
        $this->assertSame($oldUser->id, $employee->fresh()->userId);
    }

    /**
     * Apply two approvals for the same position in a single batch.
     *
     * @param  string|null  $olderSyncStatus
     * @param  bool  $newAccountExists
     * @param  bool  $olderHasHigherId
     * @param  string|null  $olderUpdatedAt
     * @return array{LegalEntity, Employee, User, User|null, string, EmployeeRequest, EmployeeRequest}
     */
    protected function makeBatch(
        ?string $olderSyncStatus,
        bool $newAccountExists,
        bool $olderHasHigherId = false,
        ?string $olderUpdatedAt = '2024-01-02T12:00:00Z',
    ): array {
        config(['cache.default' => 'array', 'permission.cache.store' => 'array', 'session.driver' => 'array']);
        session()->forget('single_role_login');
        Auth::shouldUse('ehealth');
        $this->travelTo(Carbon::parse('2026-12-13 12:00:00'));
        $type = LegalEntityType::firstOrCreate(['name' => LegalEntity::TYPE_OUTPATIENT]);
        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id,
            'status' => 'ACTIVE', 'is_active' => true,
        ]);
        setPermissionsTeamId($legalEntity->id);
        $partyData = [
            'uuid' => (string) Str::uuid(), 'first_name' => 'Original', 'last_name' => 'Account',
            'tax_id' => '1234567890', 'birth_date' => '1990-01-01', 'gender' => 'MALE',
        ];
        $party = Party::create($partyData);
        $oldUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00']);
        $email = Str::uuid().'@example.test';
        $newUser = $newAccountExists ? User::factory()->create([
            'email' => $email, 'party_id' => null, 'inserted_at' => '2023-06-01 00:00:00',
        ]) : null;
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $party->id, 'user_id' => $oldUser->id, 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => 'APPROVED', 'is_active' => true, 'start_date' => '2024-01-01', 'inserted_at' => '2024-01-01 00:00:00',
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('OWNER', $guard);
            Role::findOrCreate('REORGANIZATION_OWNER', $guard);
        }
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        $requests = [];
        $remoteBatch = [];
        $requestEmails = [$oldUser->email, $email];
        foreach ($olderHasHigherId ? array_reverse($requestEmails, preserve_keys: true) : $requestEmails as $index => $requestEmail) {
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                'employee_id' => $employee->id, 'user_id' => $index === 0 ? $oldUser->id : $newUser?->id,
                'email' => $requestEmail, 'employee_type' => 'OWNER', 'position' => 'P1', 'status' => 'NEW',
                'sync_status' => $index === 0 ? $olderSyncStatus : JobStatus::PARTIAL->value,
                'start_date' => null, 'created_at' => $index === 0 ? '2024-01-01 12:00:00' : '2024-02-01 12:00:00',
            ]);
            $request->revision()->create([
                'status' => RevisionStatus::SENT,
                'data' => [
                    'employee_uuid' => $employee->uuid,
                    'employee_request_data' => ['employee_type' => 'OWNER', 'position' => 'P1'],
                    'party' => array_merge($partyData, ['first_name' => $index === 0 ? 'Obsolete' : 'Latest', 'email' => $requestEmail]),
                    'documents' => [], 'phones' => [],
                ],
            ]);
            $requests[$index] = $request;
            $remoteBatch[] = [
                'uuid' => $request->uuid, 'status' => 'APPROVED', 'employee_id' => $employee->uuid,
                'updated_at' => $index === 0 ? $olderUpdatedAt : '2024-02-02T12:00:00Z',
            ];
        }
        $this->app->make(EmployeeRequestProcessor::class)->processBatch($remoteBatch, $legalEntity);
        [$older, $newer] = $requests;
        $this->assertSame('Latest', $party->fresh()->firstName);
        $this->assertSame(RevisionStatus::APPLIED, $newer->fresh()->revision->status);
        $this->assertSame(JobStatus::COMPLETED->value, $newer->fresh()->syncStatus);
        $this->assertSame(RevisionStatus::OUTDATED, $older->fresh()->revision->status);
        if ($olderUpdatedAt === null) {
            $this->assertNull($older->fresh()->appliedAt);
        } else {
            $this->assertTrue($older->fresh()->appliedAt->equalTo(Carbon::parse($olderUpdatedAt)));
        }

        return [$legalEntity, $employee, $oldUser, $newUser, $email, $older, $newer];
    }
}
