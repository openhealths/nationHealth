<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Events\EHealthUserLogin;
use App\Http\Controllers\HomeController;
use App\Jobs\CompleteSync;
use App\Jobs\EmployeeDetailsUpsert;
use App\Jobs\EmployeeRequestDetailsUpsert;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Jobs\EmployeeRoleSync;
use App\Jobs\EmployeeSync;
use App\Livewire\Auth\MisLogin;
use App\Livewire\EmployeeRequest\EmployeeRequestIndex;
use App\Listeners\eHealth\EmployeeCreate;
use App\Listeners\eHealth\EmployeeRequestActualize;
use App\Listeners\Synchronization\FirstLoginSyncChain;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Revision;
use App\Models\Role;
use App\Models\User;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestProcessor;
use Carbon\Carbon;
use GuzzleHttp\Psr7\Response;
use Illuminate\Bus\BatchRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class FirstLoginEmployeeRequestSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'permission.cache.store' => 'array', 'session.driver' => 'array']);
        Bus::fake();
        Notification::fake();
        Http::preventStrayRequests();
    }

    /**
     * A relogin may resume the first sync even after midnight without starting a daily sync alongside it.
     *
     * @return void
     */
    public function test_relogin_waits_for_first_sync_to_finish_before_starting_daily_request_sync(): void
    {
        $event = $this->requestSyncLogin();
        $listener = new EmployeeRequestActualize();
        $this->travelTo(now()->setTime(23, 59));

        foreach ([JobStatus::PROCESSING, JobStatus::PAUSED, JobStatus::FAILED] as $status) {
            $event->legalEntity->setEntityStatus($status);
            $event->legalEntity->setEntityStatus($status, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
            $listener->handle($event);
            $this->travel(2)->minutes();
        }
        Bus::assertNothingBatched();

        $event->legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $event->legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
        $listener->handle($event);
        $listener->handle($event);
        Bus::assertBatchCount(1);

        $this->travel(1)->day();
        $listener->handle($event);
        Bus::assertBatchCount(2);
    }

    /**
     * A queued or failed request batch still owns the work even before a worker updates the status.
     *
     * @return void
     */
    public function test_daily_request_sync_skips_running_and_failed_request_batches(): void
    {
        $event = $this->requestSyncLogin();
        $event->legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $listener = new EmployeeRequestActualize();
        $repository = app(BatchRepository::class);

        $names = [
            'Full Employee Requests Sync for LE: ' . $event->legalEntity->id,
            'EmployeeRequestsSyncAll',
            'retry_EmployeeRequestDetailsSync',
        ];
        foreach ($names as $name) {
            $batch = $repository->store(Bus::batch([])->name($name)->withOption('legal_entity_id', $event->legalEntity->id));
            $listener->handle($event);
            Bus::assertNothingBatched();

            $repository->incrementFailedJobs($batch->id, (string) Str::uuid());
            $repository->cancel($batch->id);
            $listener->handle($event);
            Bus::assertNothingBatched();
            $repository->delete($batch->id);
        }

        $repository->store(Bus::batch([])->name('DivisionSync')->withOption('legal_entity_id', $event->legalEntity->id));
        $event->legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
        $listener->handle($event);
        Bus::assertNothingBatched();

        $event->legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
        $listener->handle($event);
        Bus::assertBatchCount(1);
    }

    /**
     * Build a regular login with permission to read employee requests.
     *
     * @return EHealthUserLogin
     */
    protected function requestSyncLogin(): EHealthUserLogin
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('can')->with('employee_request:read')->andReturnTrue();
        session()->put(config('ehealth.api.oauth.bearer_token'), 'token');

        return new EHealthUserLogin($user, $this->legalEntity(), (string) Str::uuid(), ['employee_request:read']);
    }

    /**
     * Verify both approvals are processed and the latest selects the account, regardless of details job order.
     *
     * @param  bool  $requestPages
     * @param  bool  $employeePages
     * @param  bool  $positionChanged
     * @param  string  $employeeType
     * @param  bool  $newestFirst
     * @return void
     */
    #[DataProvider('paginationScenarios')]
    public function test_first_login_links_both_approved_versions_after_employee_details(
        bool $requestPages,
        bool $employeePages,
        bool $positionChanged,
        string $employeeType = 'ASSISTANT',
        bool $newestFirst = false,
    ): void {
        $legalEntity = $this->legalEntity();
        $owner = User::factory()->create();
        $worker = User::factory()->create(['party_id' => null]);
        $previousUser = $employeeType === 'OWNER' ? User::factory()->create(['party_id' => null]) : $worker;
        $employeeUuid = (string) Str::uuid();
        $party = $this->partyData($worker->email);
        $requestUuids = [(string) Str::uuid(), (string) Str::uuid()];
        $importOrder = $newestFirst ? array_reverse($requestUuids) : $requestUuids;
        $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requestApi->shouldReceive('withToken')->andReturnSelf();
        $rows = array_map(fn(string $uuid) => ['uuid' => $uuid, 'status' => 'APPROVED'], $importOrder);
        $requestApi->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou], 1)
            ->andReturn($this->response($requestPages ? [$rows[0]] : $rows, 1, $requestPages ? 2 : 1));
        if ($requestPages) {
            $requestApi->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou], 2)
                ->andReturn($this->response([$rows[1]], 2, 2));
        }
        foreach ($requestUuids as $index => $uuid) {
            $email = $index === 0 ? $previousUser->email : $worker->email;
            $data = $this->requestData($legalEntity, $uuid, ['email' => $email] + $party);
            $data['employee_type'] = $employeeType;
            $data['updated_at'] = '2024-01-0' . ($index + 2) . 'T12:00:00Z';
            $data['position'] = $positionChanged && $index === 0 ? 'P0' : 'P1';
            if ($index === 1) {
                $data['employee_id'] = $employeeUuid;
            }
            $requestApi->shouldReceive('getDetails')->once()->with($uuid)->andReturn($this->requestResponse($data));
            $requestApi->shouldReceive('getEmployeeIdWithMisToken')->once()->with($uuid)
                ->andReturn($this->response(['employee_id' => $employeeUuid]));
        }
        $this->instance(EmployeeRequestApi::class, $requestApi);

        $position = [
            'uuid' => $employeeUuid, 'status' => 'APPROVED', 'position' => 'P1',
            'employee_type' => $employeeType, 'start_date' => '2024-01-01', 'is_active' => true,
        ];
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('withToken')->andReturnSelf();
        $employeeApi->shouldReceive('getMany')->once()->with(['legal_entity_id' => $legalEntity->uuid], 1, true)
            ->andReturn($this->response([$position + ['party' => $party]], 1, $employeePages ? 2 : 1));
        $employeeApi->shouldReceive('getDetails')->once()->with($employeeUuid, null, true)
            ->andReturn($this->response([
                'employee' => new EmployeeDetails($position), 'party' => $party,
                'division' => null, 'documents' => [], 'phones' => [],
            ]));
        if ($employeePages) {
            $otherPosition = array_replace($position, ['uuid' => (string) Str::uuid(), 'start_date' => '2024-02-01']);
            $employeeApi->shouldReceive('getMany')->once()->with(['legal_entity_id' => $legalEntity->uuid], 2, true)
                ->andReturn($this->response([$otherPosition + ['party' => $party]], 2, 2));
            $employeeApi->shouldReceive('getDetails')->once()->with($otherPosition['uuid'], null, true)
                ->andReturn($this->response([
                    'employee' => new EmployeeDetails($otherPosition), 'party' => $party,
                    'division' => null, 'documents' => [], 'phones' => [],
                ]));
        }
        $this->instance(EmployeeApi::class, $employeeApi);

        $chain = app(FirstLoginSyncChain::class)->build($legalEntity, [], $owner);
        $job = new ReflectionProperty(EHealthJob::class, 'nextEntity')->getValue($chain);
        $this->assertInstanceOf(EmployeeRequestsSyncAll::class, $job);
        $job = $this->runJob($job, $owner);
        $this->assertInstanceOf(EmployeeSync::class, $job);
        $this->assertDatabaseCount('employee_requests', 2);

        $job = $this->runJob($job, $owner);
        $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
        $job = $this->runJob($job, $owner);
        if ($employeePages) {
            $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
            $job = $this->runJob($job, $owner);
        }
        $employee = Employee::whereUuid($employeeUuid)->sole();
        $this->assertNotNull($employee->partyId);
        $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);

        $processedRequestUuids = [];
        for ($index = 0; $index < count($requestUuids); $index++) {
            $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
            $processedRequestUuids[] = $job->employeeRequest->uuid;
            $this->assertNull($employee->fresh()->userId);
            $job = $this->runJob($job, $owner);
        }
        $this->assertEqualsCanonicalizing($requestUuids, $processedRequestUuids);
        $this->assertInstanceOf(EmployeeRoleSync::class, $job);

        foreach (EmployeeRequest::whereIn('uuid', $requestUuids)->get() as $request) {
            $this->assertSame($employee->id, $request->employeeId);
            $this->assertSame($employee->partyId, $request->partyId);
            $this->assertSame($request->uuid === $requestUuids[0] ? $previousUser->id : $worker->id, $request->userId);
            $this->assertSame(JobStatus::COMPLETED->value, $request->syncStatus);
        }
        $employee->refresh();
        $creationRequest = EmployeeRequest::whereUuid($requestUuids[0])->sole();
        $editRequest = EmployeeRequest::whereUuid($requestUuids[1])->sole();
        $this->assertSame($worker->id, $employee->userId);
        $this->assertSame($creationRequest->getRawOriginal('applied_at'), $employee->getRawOriginal('inserted_at'));
        $this->assertTrue($editRequest->appliedAt->gt($employee->insertedAt));

        // Login can recover the party from the imported requests before employee matching calls eHealth.
        $employeeApi->shouldReceive('getMany')->once()->andReturn($this->response([]));
        new EmployeeCreate()->handle(new EHealthUserLogin($worker, $legalEntity, $worker->uuid, []));
        $this->assertSame($employee->partyId, $worker->fresh()->partyId);
    }

    public static function paginationScenarios(): array
    {
        return [
            'single pages' => [false, false, false],
            'multiple request pages' => [true, false, false],
            'multiple employee pages' => [false, true, false],
            'multiple request and employee pages' => [true, true, false],
            'edited position' => [false, false, true],
            'owner with old email first' => [true, false, false, 'OWNER', false],
            'owner with new email first' => [true, false, false, 'OWNER', true],
        ];
    }

    #[DataProvider('approvedEditPartyScenarios')]
    public function test_login_recovers_the_party_after_a_synced_email_edit_without_a_start_date(
        string $employeeType,
        bool $requestHasParty,
        bool $createAccountAfterSync = false,
        bool $provisionThroughMisLogin = false,
    ): void {
        $legalEntity = $this->legalEntity();
        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $oldUser = User::factory()->create(['email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00']);
        $email = Str::uuid().'@example.test';
        $newUser = $createAccountAfterSync ? null : User::factory()->create([
            'email' => $email, 'party_id' => null, 'inserted_at' => '2023-06-01 00:00:00',
        ]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $oldUser->id, 'employee_type' => $employeeType, 'position' => 'P1', 'status' => 'APPROVED',
            'start_date' => '2024-01-01', 'inserted_at' => '2024-01-02 12:00:00', 'is_active' => true,
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate($employeeType, $guard);
            if ($employeeType === 'OWNER') {
                Role::findOrCreate('REORGANIZATION_OWNER', $guard);
            }
        }
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'user_id' => $oldUser->id, 'email' => $oldUser->email,
            'status' => 'APPROVED', 'sync_status' => JobStatus::COMPLETED->value,
            'employee_type' => $employeeType, 'position' => 'P1', 'start_date' => '2024-01-01', 'applied_at' => '2024-01-02 12:00:00',
        ]);
        $edit = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $data = array_replace($this->requestData($legalEntity, $edit->uuid, ['email' => $email] + $partyData), [
            'employee_type' => $employeeType, 'start_date' => null, 'updated_at' => '2024-07-01T12:00:00Z',
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($edit->uuid)->andReturn($this->requestResponse($data));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($edit->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($edit, $legalEntity), $oldUser, isFirstLogin: false);
        $this->assertSame($newUser?->id ?? $oldUser->id, $employee->fresh()->userId);
        $this->assertNull($edit->fresh()->startDate);
        if (!$requestHasParty) {
            $edit->update(['party_id' => null]);
        }
        if ($provisionThroughMisLogin) {
            Mail::fake();
            $this->withoutVite();
            Livewire::test(MisLogin::class)
                ->set('isFirstLogin', true)
                ->set('email', $email)
                ->call('login')
                ->assertHasNoErrors();
            $newUser = User::whereEmail($email)->sole();
            $newUser->forceFill(['uuid' => (string) Str::uuid(), 'inserted_at' => '2024-08-01 00:00:00'])->save();
        }
        $newUser ??= User::factory()->create(['email' => $email, 'party_id' => null, 'inserted_at' => '2024-08-01 00:00:00']);
        $this->assertSame($provisionThroughMisLogin ? $party->id : null, $newUser->fresh()->partyId);
        $this->actingAs($newUser, 'ehealth');
        session()->put('single_role_login', $employeeType);

        $beforeEmployee = $employee->fresh()->getRawOriginal();
        $beforeRequest = $edit->fresh()->getRawOriginal();
        $beforeRevision = $edit->fresh()->revision->getRawOriginal();
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldNotReceive('getMany');
        $this->instance(EmployeeApi::class, $employeeApi);

        $login = new EHealthUserLogin($newUser, $legalEntity, $newUser->uuid, []);
        $listener = new EmployeeCreate();
        $listener->handle($login);
        $listener->handle($login);

        $this->assertSame($party->id, $newUser->fresh()->partyId);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame(
            Arr::except($beforeEmployee, ['user_id', 'updated_at']),
            Arr::except($employee->fresh()->getRawOriginal(), ['user_id', 'updated_at']),
        );
        $this->assertSame($beforeRequest, $edit->fresh()->getRawOriginal());
        $this->assertSame($beforeRevision, $edit->fresh()->revision->getRawOriginal());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole($employeeType, $guard));
            if ($employeeType === 'OWNER') {
                $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
                $this->assertFalse($oldUser->fresh()->hasRole('OWNER', $guard));
                $this->assertFalse($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            }
        }
    }

    public static function approvedEditPartyScenarios(): array
    {
        return [
            'employee edit with a request party' => ['ASSISTANT', true],
            'employee edit without a request party' => ['ASSISTANT', false],
            'owner edit with a request party' => ['OWNER', true],
            'owner edit without a request party' => ['OWNER', false],
            'employee account created after sync without party' => ['ASSISTANT', true, true],
            'employee account provisioned by MIS login after sync' => ['ASSISTANT', true, true, true],
            'owner account created after sync without party' => ['OWNER', true, true],
        ];
    }

    #[DataProvider('skippedEditPartyScenarios')]
    public function test_login_keeps_the_party_unchanged_when_an_edit_cannot_be_used_for_recovery(string $scenario): void
    {
        $legalEntity = $this->legalEntity();
        $otherEntity = $this->legalEntity();
        $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Тест', 'last_name' => 'Працівник']);
        $otherParty = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Інша', 'last_name' => 'Особа']);
        $user = User::factory()->create(['party_id' => $scenario === 'existing party' ? $otherParty->id : null]);
        $otherUserId = $scenario === 'other account' ? User::factory()->create()->id : null;
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $scenario === 'foreign employee' ? $otherEntity->id : $legalEntity->id,
            'party_id' => $party->id, 'user_id' => $otherUserId,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'status' => 'APPROVED', 'start_date' => '2024-01-01',
            'is_active' => $scenario !== 'inactive employee',
        ]);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $scenario === 'foreign request' ? $otherEntity->id : $legalEntity->id,
            'email' => $user->email,
            'employee_id' => $scenario === 'unlinked request' ? null : $employee->id,
            'party_id' => match ($scenario) {
                'conflicting party' => $otherParty->id,
                'pending edit', 'missing request party' => null,
                default => $party->id,
            },
            'status' => $scenario === 'pending edit' ? 'NEW' : 'APPROVED', 'start_date' => null,
            'sync_status' => $scenario === 'partial approval' ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            'applied_at' => '2024-01-02 12:00:00',
        ]);
        $request->revision()->create(['status' => 'APPLIED', 'data' => [
            'employee_uuid' => $scenario === 'conflicting revision' ? (string) Str::uuid() : $employee->uuid,
        ]]);
        if ($scenario === 'newer approval' || $scenario === 'newer partial approval') {
            $partial = $scenario === 'newer partial approval';
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                'email' => $partial ? $user->email : Str::uuid().'@example.test',
                'employee_id' => $employee->id, 'party_id' => $party->id,
                'status' => 'APPROVED', 'start_date' => $partial ? null : '2024-01-01', 'applied_at' => '2024-07-01 12:00:00',
                'sync_status' => $partial ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            ]);
        }
        if ($scenario === 'two matching parties') {
            $otherEmployee = $employee->replicate();
            $otherEmployee->uuid = (string) Str::uuid();
            $otherEmployee->partyId = $otherParty->id;
            $otherEmployee->save();
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                'email' => $user->email, 'employee_id' => $otherEmployee->id, 'party_id' => $otherParty->id,
                'status' => 'APPROVED', 'applied_at' => '2024-01-02 12:00:00', 'sync_status' => JobStatus::COMPLETED->value,
            ]);
        }
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldNotReceive('getMany');
        $this->instance(EmployeeApi::class, $employeeApi);

        new EmployeeCreate()->handle(new EHealthUserLogin($user, $legalEntity, $user->uuid, []));

        $this->assertSame($scenario === 'existing party' ? $otherParty->id : null, $user->fresh()->partyId);
        $this->assertSame($otherUserId, $employee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
    }

    public static function skippedEditPartyScenarios(): array
    {
        $scenarios = [
            'foreign request', 'foreign employee', 'conflicting revision', 'conflicting party', 'other account',
            'unlinked request', 'pending edit', 'existing party', 'inactive employee', 'missing request party',
            'partial approval', 'newer approval', 'newer partial approval', 'two matching parties',
        ];

        return array_combine($scenarios, array_map(fn (string $scenario): array => [$scenario], $scenarios));
    }

    /**
     * @param  bool  $legacyPayload  Whether to restore the final job without the employee IDs field.
     * @return void
     */
    #[DataProvider('finalRejectedRequestPayloads')]
    public function test_a_final_rejected_request_still_completes_the_previous_employee_link(bool $legacyPayload): void
    {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'position' => 'P1', 'employee_type' => 'ASSISTANT', 'start_date' => '2024-01-01',
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        foreach (['APPROVED', 'REJECTED'] as $status) {
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                'status' => $status, 'sync_status' => JobStatus::PARTIAL->value,
            ]);
            $data = $this->requestData($legalEntity, $request->uuid, $this->partyData($user->email));
            $data['status'] = $status;
            $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse($data));
            $requests[$status] = $request;
        }
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($requests['APPROVED']->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $this->instance(EmployeeRequestApi::class, $api);

        $last = new EmployeeRequestDetailsUpsert($requests['REJECTED'], $legalEntity);
        $job = $this->runJob(new EmployeeRequestDetailsUpsert($requests['APPROVED'], $legalEntity, $last), $user);
        $this->assertNull($employee->fresh()->userId);

        if ($legacyPayload) {
            $payload = $job->__serialize();
            unset($payload["\0*\0pendingEmployeeIds"]);
            $job = (new ReflectionClass(EmployeeRequestDetailsUpsert::class))->newInstanceWithoutConstructor();
            $job->__unserialize($payload);
        }

        $this->assertInstanceOf(CompleteSync::class, $this->runJob($job, $user));
        $this->assertSame($user->id, $employee->fresh()->userId);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function finalRejectedRequestPayloads(): array
    {
        return [
            'current payload' => [false],
            'legacy payload without employee IDs' => [true],
        ];
    }

    #[DataProvider('completedRequestScenarios')]
    public function test_first_login_reconciles_details_employees_with_completed_requests(bool $hasPartialRequest, bool $linkedRequests): void
    {
        $legalEntity = $this->legalEntity();
        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $earlierUser = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $laterUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-06-01 00:00:00']);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
            Role::findOrCreate('HR', $guard);
        }
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('withToken')->andReturnSelf();
        $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requestApi->shouldReceive('withToken')->andReturnSelf();
        $employees = $requests = $positions = [];
        foreach ([
            [$earlierUser, 'ASSISTANT', 'P1', '2024-01-01', '2024-01-02 12:00:00'],
            [$laterUser, 'HR', 'P2', '2024-07-01', '2024-07-02 12:00:00'],
        ] as $index => [$user, $type, $position, $startDate, $appliedAt]) {
            $attributes = [
                'uuid' => (string) Str::uuid(), 'employee_type' => $type, 'position' => $position,
                'status' => 'APPROVED', 'start_date' => $startDate, 'is_active' => true,
            ];
            $employee = Employee::create($attributes + ['legal_entity_id' => $legalEntity->id, 'party_id' => $party->id]);
            $partial = $hasPartialRequest && $index === 1;
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                'employee_id' => $linkedRequests ? $employee->id : null, 'employee_type' => $type, 'position' => $position,
                'start_date' => $startDate, 'email' => $user->email, 'status' => 'APPROVED',
                'applied_at' => $partial ? null : $appliedAt,
                'sync_status' => $partial ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            ]);
            $employeeApi->shouldReceive('getDetails')->once()->with($employee->uuid, null, true)
                ->andReturn($this->response([
                    'employee' => new EmployeeDetails($attributes), 'party' => $partyData,
                    'division' => null, 'documents' => [], 'phones' => [],
                ]));
            if ($partial) {
                $data = array_replace(
                    $this->requestData($legalEntity, $request->uuid, ['email' => $user->email] + $partyData),
                    ['employee_type' => $type, 'position' => $position, 'start_date' => $startDate, 'updated_at' => $appliedAt],
                );
                $requestApi->shouldReceive('getDetails')->once()->with($request->uuid)
                    ->andReturn($this->requestResponse($data));
                $requestApi->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
                    ->andReturn($this->response(['employee_id' => $employee->uuid]));
            }
            $employees[] = $employee;
            $requests[] = $request;
            $positions[] = $attributes + ['party' => $partyData];
        }
        $employeeApi->shouldReceive('getMany')->once()->with(['legal_entity_id' => $legalEntity->uuid], 1, true)
            ->andReturn($this->response($positions));
        $this->instance(EmployeeApi::class, $employeeApi);
        $this->instance(EmployeeRequestApi::class, $requestApi);

        $complete = new CompleteSync($legalEntity, isFirstLogin: true);
        $job = $this->runJob(new EmployeeSync($legalEntity, nextEntity: $complete, isFirstLogin: true), $laterUser);
        $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
        $job = $this->runJob($job, $laterUser);
        $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
        $this->assertNull($employees[0]->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
        }
        $job = $this->runJob($job, $laterUser);
        if ($hasPartialRequest) {
            $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
            $this->assertNull($employees[0]->fresh()->userId);
            $job = $this->runJob($job, $laterUser);
        }
        $this->assertInstanceOf(CompleteSync::class, $job);

        foreach ([$earlierUser, $laterUser] as $index => $user) {
            $employee = $employees[$index]->fresh();
            $request = $requests[$index]->fresh();
            $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);
            $this->assertSame($user->id, $employee->userId);
            $this->assertSame($request->getRawOriginal('applied_at'), $employee->getRawOriginal('inserted_at'));
            $this->assertSame($employee->id, $request->employeeId);
            $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        }
        foreach (activeGuards() as $guard) {
            $this->assertTrue($earlierUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($laterUser->fresh()->hasRole('HR', $guard));
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
        }
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employees[0]->id, 'user_id' => $laterUser->id]);
    }

    public static function completedRequestScenarios(): array
    {
        return [
            'all requests are completed and linked' => [false, true],
            'all requests are completed without employee links' => [false, false],
            'completed and partial requests share a party' => [true, true],
        ];
    }

    public function test_final_account_sync_does_not_grant_roles_from_positions_with_unknown_application_dates(): void
    {
        $legalEntity = $this->legalEntity();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $user = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-06-01 00:00:00']);
        $unknown = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'status' => 'APPROVED',
            'start_date' => '2024-01-01', 'is_active' => true,
        ]);
        $known = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $user->id, 'employee_type' => 'HR', 'position' => 'P2', 'status' => 'APPROVED',
            'start_date' => '2024-07-01', 'is_active' => true,
        ]);
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $known->id, 'employee_type' => 'HR', 'position' => 'P2', 'start_date' => '2024-07-01',
            'email' => $user->email, 'status' => 'APPROVED', 'sync_status' => JobStatus::COMPLETED->value,
            'applied_at' => '2024-07-02 12:00:00',
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
            Role::findOrCreate('HR', $guard);
        }

        Repository::employee()->syncEmployeeAccounts([$unknown->id, $known->id], $legalEntity);

        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole('HR', $guard));
            $this->assertFalse($user->fresh()->hasRole('ASSISTANT', $guard));
        }
        $this->assertNull($unknown->fresh()->getRawOriginal('inserted_at'));
        $this->assertNull($unknown->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $unknown->id, 'user_id' => $user->id]);
    }

    #[DataProvider('unapprovedOwnerRequestStatuses')]
    public function test_final_account_sync_does_not_grant_owner_access_from_an_unapproved_request(RequestStatus $status): void
    {
        $legalEntity = $this->legalEntity();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $user = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => 'OWNER', 'position' => 'P1', 'status' => 'APPROVED', 'start_date' => '2024-01-01',
        ]);
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'employee_type' => 'OWNER', 'position' => 'P2',
            'email' => $user->email, 'status' => $status, 'sync_status' => JobStatus::COMPLETED->value,
            'applied_at' => $status === RequestStatus::NEW ? null : '2024-01-02 12:00:00',
        ]);
        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('OWNER', $guard);
            Role::findOrCreate('REORGANIZATION_OWNER', $guard);
        }

        Repository::employee()->syncEmployeeAccounts([$employee->id], $legalEntity);

        $this->assertNull($employee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($user->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($user->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
    }

    public static function unapprovedOwnerRequestStatuses(): array
    {
        return [
            'rejected' => [RequestStatus::REJECTED],
            'expired' => [RequestStatus::EXPIRED],
            'awaiting approval' => [RequestStatus::NEW],
        ];
    }

    #[DataProvider('unapprovedEditDates')]
    public function test_account_sync_does_not_use_an_unapproved_edits_date_for_role_inheritance(
        RequestStatus $status,
        ?RevisionStatus $revisionStatus,
        bool $hasApprovedRequest = false,
        string $syncStatus = 'COMPLETED',
        ?string $insertedAt = '2023-01-01 00:00:00',
    ): void {
        [$legalEntity, $party, $earlierUser, $laterUser, $employee] = $this->createEmployeeDateFixture($status, $revisionStatus, $syncStatus, $insertedAt);
        if ($hasApprovedRequest) {
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                'employee_id' => $employee->id, 'employee_type' => 'ASSISTANT', 'position' => 'P1',
                'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::COMPLETED->value,
                'email' => $earlierUser->email, 'applied_at' => $insertedAt,
            ]);
        }

        Repository::employee()->syncEmployeeAccounts([$employee->id], $legalEntity);

        $this->assertSame($insertedAt, $employee->fresh()->getRawOriginal('inserted_at'));
        $this->assertSame($earlierUser->id, $employee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $laterUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($laterUser->fresh()->hasRole('HR', $guard));
            $this->assertTrue($earlierUser->fresh()->hasRole('ASSISTANT', $guard));
        }
    }

    public static function unapprovedEditDates(): array
    {
        return [
            'rejected with an applied revision' => [RequestStatus::REJECTED, RevisionStatus::APPLIED],
            'expired with an applied revision' => [RequestStatus::EXPIRED, RevisionStatus::APPLIED],
            'rejected without a revision' => [RequestStatus::REJECTED, null],
            'expired without a revision' => [RequestStatus::EXPIRED, null],
            'rejected with an outdated revision' => [RequestStatus::REJECTED, RevisionStatus::OUTDATED],
            'expired with an outdated revision' => [RequestStatus::EXPIRED, RevisionStatus::OUTDATED],
            'rejected with a stored approval' => [RequestStatus::REJECTED, RevisionStatus::APPLIED, true],
            'expired with a stored approval' => [RequestStatus::EXPIRED, RevisionStatus::APPLIED, true],
            'unresolved linked approval' => [RequestStatus::APPROVED, RevisionStatus::APPLIED, false, JobStatus::PARTIAL->value],
            'rejected with an unknown position date' => [RequestStatus::REJECTED, RevisionStatus::APPLIED, false, JobStatus::COMPLETED->value, null],
            'expired with an unknown position date' => [RequestStatus::EXPIRED, RevisionStatus::APPLIED, false, JobStatus::COMPLETED->value, null],
        ];
    }

    #[DataProvider('rejectedEditStatuses')]
    public function test_rejected_edit_jobs_preserve_the_position_date_and_inherited_roles(RequestStatus $status): void
    {
        [$legalEntity, $party, $earlierUser, $laterUser, $employee, $request] = $this->createEmployeeDateFixture(RequestStatus::NEW, RevisionStatus::SENT, JobStatus::PARTIAL->value);
        $partyData = $this->partyData($laterUser->email);
        $partyData['uuid'] = $party->uuid;
        $remoteRequest = array_replace($this->requestData($legalEntity, $request->uuid, $partyData), [
            'status' => $status->value, 'position' => 'P2', 'start_date' => null,
            'updated_at' => '2025-01-01T00:00:00Z',
        ]);
        $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requestApi->shouldReceive('withToken')->andReturnSelf();
        $requestApi->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse($remoteRequest));
        $requestApi->shouldNotReceive('getEmployeeIdWithMisToken');
        $this->instance(EmployeeRequestApi::class, $requestApi);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $earlierUser, isFirstLogin: false);

        $this->assertSame(RevisionStatus::APPLIED, $request->fresh()->revision->status);
        $this->assertSame($status, $request->fresh()->status);
        $this->assertSame('2023-01-01 00:00:00', $employee->fresh()->getRawOriginal('inserted_at'));
        $position = [
            'uuid' => $employee->uuid, 'status' => 'APPROVED', 'position' => 'P1', 'employee_type' => 'ASSISTANT',
            'start_date' => '2023-01-01', 'is_active' => true,
        ];
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('withToken')->andReturnSelf();
        $employeeApi->shouldReceive('getDetails')->once()->with($employee->uuid, null, true)->andReturn($this->response([
            'employee' => new EmployeeDetails($position), 'party' => $partyData,
            'division' => null, 'documents' => [], 'phones' => [],
        ]));
        $this->instance(EmployeeApi::class, $employeeApi);

        $this->runJob(new EmployeeDetailsUpsert($employee->fresh(), $legalEntity, standalone: true), $earlierUser, isFirstLogin: false);

        $this->assertSame('2023-01-01 00:00:00', $employee->fresh()->getRawOriginal('inserted_at'));
        $this->assertSame($earlierUser->id, $employee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $laterUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($laterUser->fresh()->hasRole('HR', $guard));
        }
    }

    public static function rejectedEditStatuses(): array
    {
        return ['rejected' => [RequestStatus::REJECTED], 'expired' => [RequestStatus::EXPIRED]];
    }

    #[DataProvider('positionCreationDates')]
    public function test_a_completed_edit_updates_the_account_and_preserves_the_position_creation_date(?string $insertedAt): void
    {
        [$legalEntity, $party, , $laterUser, $employee, $request] = $this->createEmployeeDateFixture(
            RequestStatus::NEW, RevisionStatus::SENT, JobStatus::PARTIAL->value, $insertedAt,
        );
        $partyData = $this->partyData($laterUser->email);
        $partyData['uuid'] = $party->uuid;
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse(
            $this->requestData($legalEntity, $request->uuid, $partyData),
        ));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $laterUser, isFirstLogin: false);

        $this->assertSame($insertedAt, $employee->fresh()->getRawOriginal('inserted_at'));
        $this->assertSame(RequestStatus::APPROVED, $request->fresh()->status);
        $this->assertNotNull($request->fresh()->appliedAt);
        $this->assertSame($employee->uuid, $request->fresh()->revision->data['employee_uuid']);
        $this->assertSame($laterUser->id, $employee->fresh()->userId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $laterUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($laterUser->fresh()->hasRole('ASSISTANT', $guard));
        }
    }

    public static function positionCreationDates(): array
    {
        return ['known date' => ['2023-01-01 00:00:00'], 'unknown date' => [null]];
    }

    #[DataProvider('unresolvedAccountLinks')]
    public function test_final_account_sync_does_not_attach_an_account_from_an_unresolved_approved_request(bool $linked): void
    {
        $legalEntity = $this->legalEntity();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $user = User::factory()->create(['party_id' => $party->id]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => 'OWNER', 'position' => 'P1', 'status' => 'APPROVED', 'start_date' => '2024-01-01',
        ]);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $linked ? $employee->id : null, 'employee_type' => 'OWNER', 'position' => 'P1', 'start_date' => '2024-01-01',
            'email' => $user->email, 'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
            'applied_at' => '2024-01-02 12:00:00',
        ]);

        Repository::employee()->syncEmployeeAccounts([$employee->id], $legalEntity);

        $this->assertNull($employee->fresh()->userId);
        $this->assertSame($linked ? $employee->id : null, $request->fresh()->employeeId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
    }

    public static function unresolvedAccountLinks(): array
    {
        return [
            'employee lookup has never succeeded' => [false],
            'a previously resolved employee link exists' => [true],
        ];
    }

    /**
     * Verify that the older position is linked only to the account that existed when it was applied.
     */
    public function test_first_login_does_not_grant_an_older_positions_role_to_a_later_party_account(): void
    {
        $legalEntity = $this->legalEntity();
        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $earlierUser = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $laterUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-06-01 00:00:00']);
        $existingEmployee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $laterUser->id, 'employee_type' => 'HR', 'position' => 'P2', 'status' => 'APPROVED',
            'start_date' => '2024-07-01', 'inserted_at' => '2024-07-01 00:00:00', 'is_active' => true,
        ]);
        $existingEmployee->users()->attach($laterUser->id);
        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
            $laterUser->assignRole(Role::findOrCreate('HR', $guard));
        }
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $position = [
            'uuid' => (string) Str::uuid(), 'status' => 'APPROVED', 'position' => 'P1', 'employee_type' => 'ASSISTANT',
            'start_date' => '2024-01-01', 'is_active' => true,
        ];
        $existingPosition = [
            'uuid' => $existingEmployee->uuid, 'status' => 'APPROVED', 'position' => 'P2', 'employee_type' => 'HR',
            'start_date' => '2024-07-01', 'is_active' => true,
        ];
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('withToken')->andReturnSelf();
        $employeeApi->shouldReceive('getMany')->once()->with(['legal_entity_id' => $legalEntity->uuid], 1, true)
            ->andReturn($this->response([$position + ['party' => $partyData]]));
        $employeeApi->shouldReceive('getDetails')->once()->with($position['uuid'], null, true)
            ->andReturn($this->response([
                'employee' => new EmployeeDetails($position), 'party' => $partyData,
                'division' => null, 'documents' => [], 'phones' => [],
            ]));
        $employeeApi->shouldReceive('getDetails')->once()->with($existingPosition['uuid'], null, true)
            ->andReturn($this->response([
                'employee' => new EmployeeDetails($existingPosition), 'party' => $partyData,
                'division' => null, 'documents' => [], 'phones' => [],
            ]));
        $this->instance(EmployeeApi::class, $employeeApi);
        $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requestApi->shouldReceive('withToken')->andReturnSelf();
        $requestApi->shouldReceive('getDetails')->once()->with($request->uuid)
            ->andReturn($this->requestResponse($this->requestData($legalEntity, $request->uuid, $partyData)));
        $requestApi->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
            ->andReturn($this->response(['employee_id' => $position['uuid']]));
        $this->instance(EmployeeRequestApi::class, $requestApi);

        $job = $this->runJob(new EmployeeSync($legalEntity, isFirstLogin: true), $laterUser);
        $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
        $job = $this->runJob($job, $laterUser);
        $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
        $job = $this->runJob($job, $laterUser);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
        }
        $this->runJob($job, $laterUser);

        $employee = Employee::whereUuid($position['uuid'])->sole();
        $this->assertSame($earlierUser->id, $employee->userId);
        $this->assertSame($request->fresh()->getRawOriginal('applied_at'), $employee->getRawOriginal('inserted_at'));
        foreach (activeGuards() as $guard) {
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($laterUser->fresh()->hasRole('HR', $guard));
            $this->assertTrue($earlierUser->fresh()->hasRole('ASSISTANT', $guard));
        }
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $laterUser->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $earlierUser->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $existingEmployee->id, 'user_id' => $laterUser->id]);
    }

    #[DataProvider('ownerRetryScenarios')]
    public function test_regular_sync_relinks_owner_access_when_a_newer_request_lookup_succeeds_on_retry(bool $hasOtherOwnerPosition): void
    {
        $legalEntity = $this->legalEntity();
        $ownerScope = 'connection:write';
        $reorganizationScope = 'capitation_report:read';
        $sharedScope = 'employee:read';
        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $oldUser = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $newUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-06-01 00:00:00']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => 'OWNER', 'position' => 'P1', 'status' => 'APPROVED',
            'start_date' => '2024-01-01', 'is_active' => true,
        ]);
        setPermissionsTeamId($legalEntity->id);
        $savedGuard = Auth::getDefaultDriver();
        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            foreach ([
                'OWNER' => [$ownerScope, $sharedScope],
                'REORGANIZATION_OWNER' => [$reorganizationScope],
                'HR' => [$sharedScope],
            ] as $roleName => $scopes) {
                $role = Role::findOrCreate($roleName, $guard);
                foreach ($scopes as $scope) {
                    $permission = Permission::findOrCreate($scope, $guard);
                    $permission->legalEntityTypes()->syncWithoutDetaching([$legalEntity->legal_entity_type_id]);
                    $role->givePermissionTo($permission);
                }
            }
            $oldUser->assignRole('HR');
        }
        Auth::shouldUse($savedGuard);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $requests = [];
        foreach ([$oldUser, $newUser] as $index => $user) {
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
            ]);
            $data = $this->requestData($legalEntity, $request->uuid, ['email' => $user->email] + $partyData);
            $data['employee_type'] = 'OWNER';
            $data['updated_at'] = $index === 0 ? '2024-01-02T12:00:00Z' : '2024-07-01T12:00:00Z';
            $api->shouldReceive('getDetails')->twice()->with($request->uuid)
                ->andReturn($this->requestResponse($data));
            $requests[] = $request;
        }
        [$older, $newer] = $requests;
        $api->shouldReceive('getEmployeeIdWithMisToken')->twice()->with($older->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($newer->uuid)
            ->andThrow(new RuntimeException('Temporary employee lookup failure'));
        $this->instance(EmployeeRequestApi::class, $api);

        $job = $this->runJob(new EmployeeRequestDetailsUpsert(
            $older, $legalEntity, new EmployeeRequestDetailsUpsert($newer, $legalEntity),
        ), $oldUser);
        $this->runJob($job, $oldUser);
        $this->assertSame(JobStatus::PARTIAL->value, $newer->fresh()->syncStatus);
        $this->assertSame($oldUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            Auth::shouldUse($guard);
            $oldUser->unsetRelation('roles')->givePermissionTo($ownerScope, $reorganizationScope, $sharedScope);
        }
        Auth::shouldUse($savedGuard);
        $oldUserWithCachedRoles = $oldUser->fresh()->load('roles.permissions', 'permissions');
        $this->assertTrue($oldUserWithCachedRoles->hasPermissionTo($ownerScope));
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);

        if ($hasOtherOwnerPosition) {
            $otherOwner = $employee->fresh()->replicate();
            $otherOwner->uuid = (string) Str::uuid();
            $otherOwner->save();
            $otherOwner->users()->attach($oldUser->id);
        }

        $otherEntity = $this->legalEntity();
        setPermissionsTeamId($otherEntity->id);
        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            $oldUser->assignRole(Role::findOrCreate('OWNER', $guard));
            $oldUser->assignRole(Role::findOrCreate('REORGANIZATION_OWNER', $guard));
            $oldUser->unsetRelation('permissions')->givePermissionTo($ownerScope, $reorganizationScope);
        }
        Auth::shouldUse($savedGuard);
        setPermissionsTeamId($legalEntity->id);
        $api->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou], 1)
            ->andReturn($this->response([['uuid' => $newer->uuid, 'status' => 'APPROVED']]));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($newer->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));

        $job = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $oldUser, isFirstLogin: false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
        $this->runJob($job, $oldUser, isFirstLogin: false);

        $this->assertSame(JobStatus::COMPLETED->value, $newer->fresh()->syncStatus);
        $this->assertSame($employee->id, $newer->fresh()->employeeId);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame($older->fresh()->getRawOriginal('applied_at'), $employee->fresh()->getRawOriginal('inserted_at'));
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);
        $formerOwner = $oldUser->fresh();
        foreach (activeGuards() as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertSame($hasOtherOwnerPosition, $formerOwner->hasRole('OWNER', $guard));
            $this->assertSame($hasOtherOwnerPosition, $formerOwner->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($formerOwner->hasRole('HR', $guard));
            $this->assertSame($hasOtherOwnerPosition, $formerOwner->hasDirectPermission(Permission::findByName($ownerScope, $guard)));
            $this->assertSame($hasOtherOwnerPosition, $formerOwner->hasDirectPermission(Permission::findByName($reorganizationScope, $guard)));
            $this->assertTrue($formerOwner->hasDirectPermission(Permission::findByName($sharedScope, $guard)));
        }
        $this->assertSame($hasOtherOwnerPosition, $formerOwner->hasPermissionTo($ownerScope));
        session()->put('single_role_login', 'HR');
        $this->assertSame($hasOtherOwnerPosition, $formerOwner->hasPermissionTo($ownerScope));
        $this->assertTrue($formerOwner->hasPermissionTo($sharedScope));
        session()->forget('single_role_login');

        $oldUserWithCachedRoles->syncPermissions($ownerScope, $reorganizationScope, $sharedScope);
        $this->assertSame($hasOtherOwnerPosition, $oldUser->fresh()->hasPermissionTo($ownerScope));
        $this->assertTrue($oldUser->fresh()->hasPermissionTo($sharedScope));
        if ($hasOtherOwnerPosition) {
            $this->assertDatabaseHas('employee_users', ['employee_id' => $otherOwner->id, 'user_id' => $oldUser->id]);
        }

        $this->runJob(new EmployeeRequestDetailsUpsert($older->fresh(), $legalEntity), $oldUser, isFirstLogin: false);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
            $this->assertSame($hasOtherOwnerPosition, $oldUser->fresh()->hasRole('OWNER', $guard));
        }
        setPermissionsTeamId($otherEntity->id);
        $userInOtherEntity = $oldUser->fresh();
        foreach (activeGuards() as $guard) {
            $this->assertTrue($userInOtherEntity->hasRole('OWNER', $guard));
            $this->assertTrue($userInOtherEntity->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($userInOtherEntity->hasDirectPermission(Permission::findByName($ownerScope, $guard)));
            $this->assertTrue($userInOtherEntity->hasDirectPermission(Permission::findByName($reorganizationScope, $guard)));
        }
    }

    public static function ownerRetryScenarios(): array
    {
        return [
            'the transferred position was the only OWNER position' => [false],
            'another OWNER position still belongs to the old account' => [true],
        ];
    }

    #[DataProvider('restartedRequestSyncScenarios')]
    public function test_restarted_request_sync_recovers_a_completed_owner_account_transfer(bool $firstLogin, bool $hasPartialRequest): void
    {
        $legalEntity = $this->legalEntity();
        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $oldUser = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $newUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-06-01 00:00:00']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $oldUser->id, 'employee_type' => 'OWNER', 'position' => 'P1', 'status' => 'APPROVED',
            'start_date' => '2024-01-01', 'inserted_at' => '2024-01-02 12:00:00', 'is_active' => true,
        ]);
        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('OWNER', $guard);
            Role::findOrCreate('REORGANIZATION_OWNER', $guard);
        }
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $transfer = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $laterRequest = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => 'REJECTED', 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $data = $this->requestData($legalEntity, $transfer->uuid, ['email' => $newUser->email] + $partyData);
        $data['employee_type'] = 'OWNER';
        $data['updated_at'] = '2024-07-01T12:00:00Z';
        $api->shouldReceive('getDetails')->once()->with($transfer->uuid)->andReturn($this->requestResponse($data));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($transfer->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $failure = new RuntimeException('Request details are temporarily unavailable');
        $api->shouldReceive('getDetails')->times(3)->with($laterRequest->uuid)->andThrow($failure);
        $this->instance(EmployeeRequestApi::class, $api);

        $failedJob = $this->runJob(new EmployeeRequestDetailsUpsert(
            $transfer, $legalEntity, new EmployeeRequestDetailsUpsert($laterRequest, $legalEntity),
        ), $oldUser, isFirstLogin: $firstLogin);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $this->runJob($failedJob, $oldUser, isFirstLogin: $firstLogin);
                $this->fail('The later request should fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }
        }
        $this->assertSame(JobStatus::COMPLETED->value, $transfer->fresh()->syncStatus);
        $this->assertSame($employee->id, $transfer->fresh()->employeeId);
        $this->assertSame($oldUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($newUser->fresh()->hasRole('OWNER', $guard));
        }

        $data = $this->requestData($legalEntity, $laterRequest->uuid, $partyData);
        $data['status'] = 'REJECTED';
        if ($hasPartialRequest) {
            $api->shouldReceive('getDetails')->once()->with($laterRequest->uuid)->andReturn($this->requestResponse($data));
        } else {
            // The failed request may have been completed separately before a fresh synchronization starts.
            $laterRequest->update(['sync_status' => JobStatus::COMPLETED->value]);
        }
        $api->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou], 1)
            ->andReturn($this->response([
                ['uuid' => $transfer->uuid, 'status' => 'APPROVED'],
                ['uuid' => $laterRequest->uuid, 'status' => 'REJECTED'],
            ]));

        // A new chain has none of the employee IDs held by the abandoned failed job.
        $job = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $oldUser, isFirstLogin: false);
        if ($hasPartialRequest) {
            $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
            $this->assertSame($laterRequest->id, $job->employeeRequest->id);
            $this->assertSame([], new ReflectionProperty($job, 'pendingEmployeeIds')->getValue($job));
            $this->assertSame($oldUser->id, $employee->fresh()->userId);
            $job = $this->runJob($job, $oldUser, isFirstLogin: false);
        }

        $this->assertInstanceOf(CompleteSync::class, $job);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame('2024-01-02 12:00:00', $employee->fresh()->getRawOriginal('inserted_at'));
        $this->assertSame(JobStatus::COMPLETED->value, $laterRequest->fresh()->syncStatus);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertFalse($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
    }

    public static function restartedRequestSyncScenarios(): array
    {
        return [
            'failed first login, remaining partial request' => [true, true],
            'failed regular sync, remaining partial request' => [false, true],
            'failed first login, no partial requests remain' => [true, false],
            'failed regular sync, no partial requests remain' => [false, false],
        ];
    }

    /**
     * Apply an approval and finish the request batch before checking the account's access.
     *
     * @param  string  $role
     * @param  bool|null  $remoteActive  Null models a list response without is_active.
     * @param  bool  $existingInactive
     * @param  bool  $expectedActive
     * @return void
     */
    #[TestWith(['OWNER', null, false, true], 'new owner with no activity flag')]
    #[TestWith(['DOCTOR', true, false, true], 'new active doctor')]
    #[TestWith(['OWNER', false, false, false], 'new explicitly inactive owner')]
    #[TestWith(['HR', false, false, false], 'new explicitly inactive HR')]
    #[TestWith(['OWNER', null, true, false], 'approval for an existing inactive owner')]
    public function test_request_batch_respects_position_activity_when_linking_accounts(
        string $role,
        ?bool $remoteActive,
        bool $existingInactive,
        bool $expectedActive,
    ): void {
        $legalEntity = $this->legalEntity(LegalEntity::TYPE_PRIMARY_CARE);
        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate($role, $guard);
            Role::findOrCreate('REORGANIZATION_OWNER', $guard);
        }

        $user = User::factory()->create(['inserted_at' => '2023-01-01']);
        $party = $this->partyData($user->email);
        $position = [
            'employee_type' => $role,
            'position' => match ($role) { 'DOCTOR' => 'P7', 'HR' => 'P14', 'OWNER' => 'P1' },
            'start_date' => '2024-01-01',
        ];
        $employeeUuid = (string) Str::uuid();
        $existing = $existingInactive ? Employee::create($position + [
            'uuid' => $employeeUuid, 'legal_entity_id' => $legalEntity->id, 'status' => 'APPROVED', 'is_active' => false,
        ]) : null;
        $request = EmployeeRequest::create($position + [
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'employee_id' => $existing?->id,
            'email' => $user->email, 'user_id' => $user->id, 'status' => RequestStatus::NEW,
        ]);
        $request->revision()->create(['status' => RevisionStatus::SENT, 'data' => [
            'employee_request_data' => $position, 'party' => $party,
        ]]);

        $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requestApi->shouldReceive('withToken')->once()->andReturnSelf();
        $requestApi->shouldReceive('getMany')->once()->andReturn($this->response([['uuid' => $request->uuid, 'status' => 'APPROVED']]));
        $this->instance(EmployeeRequestApi::class, $requestApi);
        $remote = $position + ['uuid' => $employeeUuid, 'status' => 'APPROVED', 'party' => $party];
        if ($remoteActive !== null) {
            $remote['is_active'] = $remoteActive;
        }
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('withToken')->once()->andReturnSelf();
        $employeeApi->shouldReceive('getMany')->once()->andReturn($this->response([$remote]));
        $this->instance(EmployeeApi::class, $employeeApi);

        $next = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $user, isFirstLogin: false);
        $this->assertInstanceOf(CompleteSync::class, $next);
        $employee = Employee::whereUuid($employeeUuid)->sole();
        $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->syncStatus);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
        $this->assertSame($user->id, $employee->userId);
        $this->assertSame($expectedActive, (bool) $employee->isActive);
        $this->assertSame($expectedActive, $employee->users()->whereKey($user->id)->exists());
        $this->assertSame($expectedActive, User::withLegalEntityAccess($user->uuid, $legalEntity->uuid)->exists());
        foreach (activeGuards() as $guard) {
            $this->assertSame($expectedActive, $user->fresh()->hasRole($role, $guard));
        }
    }

    /**
     * A manual sync transfers owner access after the last list page, even with no detail jobs.
     *
     * @param  bool  $paginated
     * @return void
     */
    #[TestWith([false], 'one page')]
    #[TestWith([true], 'two pages')]
    #[TestWith([false, true], 'one page with a failed account transfer')]
    public function test_manual_request_sync_transfers_owner_access_without_pending_details(bool $paginated, bool $failTransfer = false): void
    {
        $legalEntity = $this->legalEntity();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $this->app->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);

        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'tax_id' => $partyData['tax_id'],
            'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $previousOwner = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $newOwner = User::factory()->create(['party_id' => null, 'inserted_at' => '2023-06-01 00:00:00']);
        $position = [
            'uuid' => (string) Str::uuid(), 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => 'APPROVED', 'start_date' => '2024-01-01', 'is_active' => true,
        ];
        $employee = Employee::create($position + [
            'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id, 'user_id' => $previousOwner->id,
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('OWNER', $guard);
            Role::findOrCreate('REORGANIZATION_OWNER', $guard);
        }
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        $this->actingAs($previousOwner, 'ehealth');
        session()->put(config('ehealth.api.oauth.bearer_token'), 'sync-test-token');
        $this->assertTrue($previousOwner->hasRole('OWNER', 'ehealth'));

        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'employee_id' => $employee->id,
            'party_id' => $party->id, 'user_id' => $newOwner->id, 'email' => $newOwner->email,
            'employee_type' => 'OWNER', 'position' => 'P1', 'start_date' => '2024-01-01',
            'status' => RequestStatus::NEW, 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::SENT,
            'data' => [
                'employee_uuid' => $employee->uuid,
                'employee_request_data' => ['employee_type' => 'OWNER', 'position' => 'P1'],
                'party' => ['email' => $newOwner->email] + $partyData,
            ],
        ]);

        $filters = ['edrpou' => $legalEntity->edrpou];
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('getMany')->once()->with($filters)
            ->andReturn($this->response([['uuid' => $request->uuid, 'status' => 'APPROVED']], 1, $paginated ? 2 : 1));
        $api->shouldNotReceive('getDetails');
        if ($paginated) {
            $api->shouldReceive('withToken')->once()->andReturnSelf();
            $api->shouldReceive('getMany')->once()->with($filters, 2)->andReturn($this->response([], 2, 2));
        }
        $this->instance(EmployeeRequestApi::class, $api);
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('getMany')->once()->andReturn($this->response([$position]));
        $this->instance(EmployeeApi::class, $employeeApi);

        if ($failTransfer) {
            Event::listen('eloquent.saving: ' . Employee::class, function (Employee $position) use ($newOwner): void {
                if ($position->userId === $newOwner->id) {
                    throw new RuntimeException('Account transfer failed');
                }
            });
        }

        $component = new EmployeeRequestIndex();
        $component->boot();
        $component->sync(app(EmployeeRequestProcessor::class));

        $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->syncStatus);
        if ($failTransfer) {
            $this->assertSame(JobStatus::FAILED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
            $this->assertSame($previousOwner->id, $employee->fresh()->userId);
            Bus::assertNothingBatched();

            return;
        }
        if ($paginated) {
            $this->assertSame($previousOwner->id, $employee->fresh()->userId);
            $batch = Bus::batched(fn ($batch): bool => true)->sole();
            $job = $batch->jobs->sole();
            $this->assertInstanceOf(EmployeeRequestsSyncAll::class, $job);
            $this->assertInstanceOf(CompleteSync::class, $this->runJob($job, $previousOwner, isFirstLogin: false));
        }

        $this->assertSame($newOwner->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($previousOwner->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($previousOwner->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($newOwner->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($newOwner->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
    }

    /**
     * Apply an accepted email edit with two party accounts and multiple positions under the local lazy-loading restriction.
     * Both list synchronization and a restored details job must link the account, roles and patient dashboard destination.
     *
     * @param  bool  $throughDetailsJob
     * @return void
     */
    #[TestWith([false], 'manual request list')]
    #[TestWith([true], 'queued request details')]
    public function test_owner_sync_applies_a_specialists_email_change_when_lazy_loading_is_disabled(bool $throughDetailsJob): void
    {
        $legalEntity = $this->legalEntity();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
        $this->app->instance('legalEntity', $legalEntity);
        Auth::shouldUse('ehealth');
        setPermissionsTeamId($legalEntity->id);
        session()->forget('single_role_login');

        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create(Arr::except($partyData, ['email', 'documents', 'phones']));
        $oldUser = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $position = [
            'uuid' => (string) Str::uuid(), 'employee_type' => 'SPECIALIST', 'position' => 'P10',
            'status' => 'APPROVED', 'start_date' => '2024-01-01', 'is_active' => true,
        ];
        $employee = Employee::create($position + [
            'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $party->id, 'user_id' => $oldUser->id, 'inserted_at' => '2024-01-02 12:00:00',
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('OWNER', $guard);
            $permission = Permission::findOrCreate('person_request:write', $guard);
            $permission->legalEntityTypes()->syncWithoutDetaching([$legalEntity->legalEntityTypeId]);
            Role::findOrCreate('SPECIALIST', $guard)->givePermissionTo($permission);
        }
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        $this->assertTrue($oldUser->fresh()->hasRole('SPECIALIST', 'ehealth'));
        $creation = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'user_id' => $oldUser->id, 'email' => $oldUser->email,
            'employee_type' => 'SPECIALIST', 'position' => 'P10', 'start_date' => '2024-01-01',
            'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::COMPLETED->value,
            'applied_at' => '2024-01-02 12:00:00',
        ]);
        // Eloquent applies the lazy-loading restriction when hydrating more than one position.
        $otherEmployee = $employee->replicate();
        $otherEmployee->uuid = (string) Str::uuid();
        $otherEmployee->save();
        $otherCreation = $creation->replicate();
        $otherCreation->uuid = (string) Str::uuid();
        $otherCreation->employeeId = $otherEmployee->id;
        $otherCreation->save();
        $newUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2025-01-01 00:00:00']);
        $edit = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'user_id' => $newUser->id, 'email' => $newUser->email,
            'employee_type' => 'SPECIALIST', 'position' => 'P10', 'start_date' => '2024-01-01',
            'status' => RequestStatus::NEW, 'sync_status' => JobStatus::COMPLETED->value,
        ]);
        $edit->revision()->create([
            'status' => RevisionStatus::APPLIED,
            'data' => [
                'employee_uuid' => $employee->uuid,
                'employee_request_data' => Arr::only($position, ['employee_type', 'position', 'start_date']),
                'party' => ['email' => $newUser->email] + $partyData,
            ],
        ]);
        $processor = app(EmployeeRequestProcessor::class);
        $processor->processBatch([['uuid' => $edit->uuid, 'status' => 'NEW']], $legalEntity);
        $this->assertSame($oldUser->id, $employee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
        $this->assertFalse($newUser->fresh()->hasRole('SPECIALIST', 'ehealth'));

        $owner = User::factory()->create();
        $owner->assignRole('OWNER');
        $this->actingAs($owner, 'ehealth');
        session()->put(config('ehealth.api.oauth.bearer_token'), 'sync-test-token');
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        if ($throughDetailsJob) {
            $api->shouldReceive('withToken')->once()->andReturnSelf();
            $api->shouldReceive('getDetails')->once()->with($edit->uuid)->andReturn($this->requestResponse(
                array_replace($this->requestData($legalEntity, $edit->uuid, ['email' => $newUser->email] + $partyData), [
                    'employee_type' => 'SPECIALIST', 'position' => 'P10', 'updated_at' => '2025-01-02T12:00:00Z',
                ]),
            ));
            $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($edit->uuid)
                ->andReturn($this->response(['employee_id' => $employee->uuid]));
        } else {
            $api->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou])
                ->andReturn($this->response([[
                    'uuid' => $edit->uuid, 'status' => 'APPROVED', 'updated_at' => '2025-01-02T12:00:00Z',
                ]]));
        }
        $this->instance(EmployeeRequestApi::class, $api);
        $employeeApi = Mockery::mock(EmployeeApi::class);
        if ($throughDetailsJob) {
            $employeeApi->shouldNotReceive('getMany');
        } else {
            $employeeApi->shouldReceive('getMany')->once()->andReturn($this->response([$position]));
        }
        $this->instance(EmployeeApi::class, $employeeApi);
        $component = new EmployeeRequestIndex();
        $component->boot();

        $syncErrors = [];
        Log::spy()->shouldReceive('error')->andReturnUsing(function (string $message) use (&$syncErrors): void {
            $syncErrors[] = $message;
        });
        $preventedLazyLoading = Model::preventsLazyLoading();
        try {
            Model::preventLazyLoading();
            if ($throughDetailsJob) {
                $this->assertInstanceOf(CompleteSync::class, $this->runJob(
                    new EmployeeRequestDetailsUpsert($edit, $legalEntity), $owner, isFirstLogin: false,
                ));
            } else {
                $component->sync($processor);
            }
        } finally {
            Model::preventLazyLoading($preventedLazyLoading);
        }

        $this->assertSame([], $syncErrors);
        $this->assertSame(RequestStatus::APPROVED, $edit->fresh()->status);
        $this->assertSame(
            Carbon::parse('2025-01-02T12:00:00Z')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            $edit->fresh()->getRawOriginal('applied_at'),
        );
        $this->assertSame(JobStatus::COMPLETED->value, $edit->fresh()->syncStatus);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame($oldUser->id, $otherEmployee->fresh()->userId);
        $this->assertSame($creation->getRawOriginal('applied_at'), $employee->fresh()->getRawOriginal('inserted_at'));
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('SPECIALIST', $guard));
        }

        $newUser->refresh();
        $this->actingAs($newUser, 'ehealth');
        $newUser->syncPermissions(['person_request:write']);
        $this->assertTrue($newUser->can('person_request:write'));
        $this->assertSame(route('persons.index', ['legalEntity' => $legalEntity]), new HomeController()->dashboard()->getTargetUrl());
    }

    #[DataProvider('editedRequestFields')]
    public function test_request_only_sync_uses_the_linked_approved_edit_when_employee_details_are_outdated(array $editedFields): void
    {
        $legalEntity = $this->legalEntity();
        $partyData = $this->partyData(Str::uuid().'@example.test');
        $party = Party::create([
            'uuid' => $partyData['uuid'], 'first_name' => $partyData['first_name'], 'last_name' => $partyData['last_name'],
        ]);
        $oldUser = User::factory()->create([
            'email' => $partyData['email'], 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $newUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-06-01 00:00:00']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $oldUser->id, 'employee_type' => 'ASSISTANT', 'position' => 'P1', 'status' => 'APPROVED',
            'start_date' => '2024-01-01', 'inserted_at' => '2024-05-01 12:00:00', 'is_active' => true,
        ]);
        $employee->users()->attach($oldUser->id);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
        }
        $older = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'employee_type' => 'ASSISTANT', 'position' => 'P1',
            'start_date' => '2024-01-01', 'email' => $oldUser->email, 'status' => 'APPROVED',
            'sync_status' => JobStatus::COMPLETED->value, 'applied_at' => '2024-01-02 12:00:00',
        ]);
        $newer = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $data = array_replace(
            $this->requestData($legalEntity, $newer->uuid, ['email' => $newUser->email] + $partyData),
            ['updated_at' => '2024-07-01T12:00:00Z', 'employee_id' => $employee->uuid],
            $editedFields,
        );
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou], 1)
            ->andReturn($this->response([['uuid' => $newer->uuid, 'status' => 'APPROVED']]));
        $api->shouldReceive('getDetails')->once()->with($newer->uuid)->andReturn($this->requestResponse($data));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($newer->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $this->instance(EmployeeRequestApi::class, $api);

        $job = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $oldUser, isFirstLogin: false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
        $this->runJob($job, $oldUser, isFirstLogin: false);

        $employee->refresh();
        $this->assertSame($employee->id, $newer->fresh()->employeeId);
        $this->assertSame(JobStatus::COMPLETED->value, $newer->fresh()->syncStatus);
        $this->assertSame($newUser->id, $employee->userId);
        $this->assertSame($older->fresh()->getRawOriginal('applied_at'), $employee->getRawOriginal('inserted_at'));
        $this->assertSame($employee->id, $older->fresh()->employeeId);
        $this->assertSame('P1', $employee->position);
        $this->assertNull($employee->divisionUuid);
        $this->assertSame('2024-01-01', $employee->getRawOriginal('start_date'));
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('ASSISTANT', $guard));
        }
    }

    public static function editedRequestFields(): array
    {
        $divisionUuid = '00000000-0000-4000-8000-000000000042';

        return [
            'changed position' => [['position' => 'P2']],
            'changed division' => [['division_uuid' => $divisionUuid]],
            'changed start date' => [['start_date' => '2024-02-01']],
            'all editable fields changed' => [['position' => 'P2', 'division_uuid' => $divisionUuid, 'start_date' => '2024-02-01']],
        ];
    }

    public function test_a_failed_refresh_of_the_latest_approved_request_keeps_the_current_account_link(): void
    {
        $legalEntity = $this->legalEntity();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $oldUser = User::factory()->create(['party_id' => $party->id]);
        $newUser = User::factory()->create(['party_id' => $party->id]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $newUser->id, 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => 'APPROVED', 'start_date' => '2024-01-01',
        ]);
        foreach ([
            [$oldUser, 'APPROVED', JobStatus::COMPLETED, '2024-01-02 12:00:00'],
            [$newUser, 'APPROVED', JobStatus::PARTIAL, '2024-07-01 12:00:00'],
            [$oldUser, 'REJECTED', JobStatus::COMPLETED, '2024-08-01 12:00:00'],
        ] as [$user, $status, $syncStatus, $appliedAt]) {
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                'employee_id' => $employee->id, 'employee_type' => 'OWNER', 'position' => 'P1',
                'start_date' => '2024-01-01', 'email' => $user->email,
                'status' => $status, 'sync_status' => $syncStatus->value, 'applied_at' => $appliedAt,
            ]);
        }

        Repository::employee()->linkEmployeeRequest($employee);

        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertNull($employee->fresh()->getRawOriginal('inserted_at'));
    }

    #[DataProvider('localLinkFallbacks')]
    public function test_approved_request_uses_only_a_matching_local_employee_when_mis_returns_no_uuid(bool $throws, bool $matches): void
    {
        $legalEntity = $this->legalEntity();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $user = User::factory()->create(['party_id' => $party->id]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $matches ? $legalEntity->id : $this->legalEntity()->id,
            'party_id' => $party->id, 'position' => 'P1', 'employee_type' => 'ASSISTANT', 'start_date' => '2024-01-01',
        ]);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'employee_id' => $employee->id,
            'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse(
            $this->requestData($legalEntity, $request->uuid, $this->partyData($user->email)),
        ));
        $lookup = $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid);
        if ($throws) {
            $lookup->andThrow(new RuntimeException('MIS token unavailable'));
        } else {
            $lookup->andReturn($this->response(['employee_id' => null]));
        }
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $user);

        $this->assertSame($matches ? JobStatus::COMPLETED->value : JobStatus::PARTIAL->value, $request->fresh()->syncStatus);
        $this->assertSame($matches ? $user->id : null, $employee->fresh()->userId);
    }

    public static function localLinkFallbacks(): array
    {
        return [
            'MIS token unavailable' => [true, true],
            'empty employee UUID' => [false, true],
            'employee belongs to another legal entity' => [true, false],
        ];
    }

    #[DataProvider('lookupFailures')]
    public function test_unresolved_approved_request_stays_partial_and_can_be_retried(string $failure, bool $linked): void
    {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'position' => 'P1', 'employee_type' => 'ASSISTANT', 'start_date' => '2024-01-01',
        ]);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::PARTIAL->value,
            'employee_id' => $linked ? $employee->id : null,
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->twice()->with($request->uuid)->andReturn($this->requestResponse(
            $this->requestData($legalEntity, $request->uuid, $this->partyData($user->email)),
        ));
        $lookup = $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid);
        if ($failure === 'exception') {
            $lookup->andThrow(new RuntimeException('MIS token unavailable'));
        } else {
            $lookup->andReturn($this->response(['employee_id' => $failure === 'missing_position' ? (string) Str::uuid() : null]));
        }
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $user);
        $request->refresh();
        $this->assertSame(JobStatus::PARTIAL->value, $request->syncStatus);
        $this->assertNull($request->employeeId);

        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $user);
        $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->syncStatus);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
    }

    public static function lookupFailures(): array
    {
        return [
            'lookup failed' => ['exception', false],
            'empty employee UUID' => ['empty', false],
            'position has not been imported' => ['missing_position', false],
            'returned position replaces an existing link' => ['missing_position', true],
        ];
    }

    #[DataProvider('unapprovedStatuses')]
    public function test_unapproved_request_completes_without_an_employee_lookup(string $status): void
    {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => $status, 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $data = $this->requestData($legalEntity, $request->uuid, $this->partyData($user->email));
        $data['status'] = $status;
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse($data));
        $api->shouldNotReceive('getEmployeeIdWithMisToken');
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $user);

        $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->syncStatus);
        $this->assertNull($request->fresh()->employeeId);
    }

    public static function unapprovedStatuses(): array
    {
        return [['NEW'], ['REJECTED'], ['EXPIRED']];
    }

    public function test_account_sync_rolls_back_only_the_failed_party_and_can_retry_completed_approvals(): void
    {
        $legalEntity = $this->legalEntity();
        $positions = [];
        foreach ([1, 2, 1] as $count) {
            $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
            $user = User::factory()->create(['party_id' => $party->id]);
            for ($i = 0; $i < $count; $i++) {
                $employee = Employee::create([
                    'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                    'position' => 'P1', 'employee_type' => 'ASSISTANT', 'start_date' => '2024-01-01',
                ]);
                EmployeeRequest::create([
                    'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                    'employee_id' => $employee->id, 'email' => $user->email, 'status' => 'APPROVED',
                    'sync_status' => JobStatus::COMPLETED->value, 'applied_at' => '2024-01-02 12:00:00',
                ]);
                $positions[] = [$employee, $user];
            }
        }

        $failOnce = true;
        Event::listen('eloquent.saving: ' . Employee::class, function (Employee $employee) use (&$failOnce, $positions): void {
            if ($failOnce && $employee->id === $positions[2][0]->id) {
                $failOnce = false;
                throw new RuntimeException('Second position failed');
            }
        });

        try {
            Repository::employee()->syncEmployeeAccounts([], $legalEntity);
            $this->fail('The caller must be notified of a failed party.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Second position failed', $exception->getMessage());
        }

        foreach ($positions as $index => [$employee, $user]) {
            $this->assertSame(in_array($index, [1, 2], true) ? null : $user->id, $employee->fresh()->userId);
        }

        Repository::employee()->syncEmployeeAccounts([], $legalEntity);
        foreach ($positions as [$employee, $user]) {
            $this->assertSame($user->id, $employee->fresh()->userId);
        }
    }

    #[DataProvider('transactionFailures')]
    public function test_save_failure_is_logged_and_rolls_back_only_the_failed_transaction(string $failingModel): void
    {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'position' => 'P1', 'employee_type' => 'ASSISTANT', 'start_date' => '2024-01-01',
            'party_id' => $party->id,
        ]);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse(
            $this->requestData($legalEntity, $request->uuid, $this->partyData($user->email)),
        ));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        $this->instance(EmployeeRequestApi::class, $api);
        Log::spy();
        $failure = new RuntimeException('Save failed');
        Event::listen('eloquent.saving: ' . $failingModel, fn() => throw $failure);

        try {
            $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $user);
            $this->fail('The save should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNull($employee->fresh()->userId);
        if ($failingModel === Employee::class) {
            Log::shouldHaveReceived('error')->withArgs(
                fn(string $message, array $context): bool
                => ($context['employee_id'] ?? null) === $employee->id && ($context['error'] ?? null) === $failure->getMessage(),
            )->once();
            $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->syncStatus);
            $this->assertSame($employee->id, $request->fresh()->employeeId);
            $this->assertNotNull($request->fresh()->revision);

            return;
        }

        Log::shouldHaveReceived('error')->withArgs(
            fn(string $message, array $context): bool
            => ($context['employee_request_id'] ?? null) === $request->id && ($context['error'] ?? null) === $failure->getMessage(),
        )->once();
        $this->assertSame(JobStatus::PARTIAL->value, $request->fresh()->syncStatus);
        $this->assertNull($request->fresh()->employeeId);
        $this->assertNull($request->fresh()->revision);
    }

    public static function transactionFailures(): array
    {
        return [
            'saving the revision' => [Revision::class],
            'linking the employee' => [Employee::class],
        ];
    }

    public function test_regular_request_sync_still_fetches_details(): void
    {
        $legalEntity = $this->legalEntity();
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $job = new EmployeeRequestsSyncAll($legalEntity);
        $next = new ReflectionMethod($job, 'getNextEntityJob')->invoke($job);

        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $next);
        $this->assertSame($request->id, $next->employeeRequest->id);
    }

    public function test_first_login_without_employees_or_partial_requests_continues_the_chain(): void
    {
        $legalEntity = $this->legalEntity();
        $complete = new CompleteSync($legalEntity);
        $job = new EmployeeSync($legalEntity, nextEntity: $complete, isFirstLogin: true);

        $this->assertSame($complete, new ReflectionMethod($job, 'getNextEntityJob')->invoke($job));
    }

    protected function createEmployeeDateFixture(
        RequestStatus $status,
        ?RevisionStatus $revisionStatus,
        string $syncStatus,
        ?string $insertedAt = '2023-01-01 00:00:00',
    ): array {
        Auth::shouldUse('ehealth');
        session()->forget('single_role_login');
        $legalEntity = $this->legalEntity();
        setPermissionsTeamId($legalEntity->id);
        $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Role']);
        $earlierUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2022-01-01 00:00:00']);
        $laterUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-01-01 00:00:00']);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $party->id, 'user_id' => $earlierUser->id, 'employee_type' => 'ASSISTANT', 'position' => 'P1',
            'status' => 'APPROVED', 'is_active' => true, 'start_date' => '2023-01-01', 'inserted_at' => $insertedAt,
        ]);
        Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $party->id, 'user_id' => $laterUser->id, 'employee_type' => 'HR', 'position' => 'P2',
            'status' => 'APPROVED', 'is_active' => true, 'start_date' => '2024-02-01', 'inserted_at' => '2024-02-01 00:00:00',
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
            Role::findOrCreate('HR', $guard);
        }
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($laterUser->fresh()->hasRole('HR', $guard));
        }
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'user_id' => $laterUser->id, 'email' => $laterUser->email,
            'employee_type' => 'ASSISTANT', 'position' => 'P2', 'start_date' => null,
            'status' => $status, 'sync_status' => $syncStatus,
            'applied_at' => $status === RequestStatus::NEW ? null : '2025-01-01 00:00:00',
        ]);
        if ($revisionStatus !== null) {
            $request->revision()->create(['status' => $revisionStatus, 'data' => ['employee_uuid' => $employee->uuid]]);
        }

        return [$legalEntity, $party, $earlierUser, $laterUser, $employee, $request];
    }

    protected function runJob(EHealthJob $job, User $user, bool $isFirstLogin = true): EHealthJob
    {
        // Restore models as the queue does between jobs, including jobs serialized before earlier details were saved.
        $job = unserialize(serialize($job));
        [, $batch] = $job->withFakeBatch(options: [
            'token' => Crypt::encryptString('sync-test-token'), 'user' => $user,
            'sync_entity' => $isFirstLogin ? '' : EmployeeRequestsSyncAll::ENTITY,
        ]);
        $job->middleware();
        $job->handle();

        if ($batch->added !== []) {
            $this->assertCount(1, $batch->added);

            return $this->runJob($batch->added[0], $user, $isFirstLogin);
        }

        return Bus::batched(fn($batch): bool => true)->last()->jobs[0];
    }

    protected function response(array $data, int $page = 1, int $totalPages = 1): EHealthResponse
    {
        $body = json_encode([
            'data' => $data, 'paging' => ['page_number' => $page, 'total_pages' => $totalPages],
        ], JSON_THROW_ON_ERROR);

        return new EHealthResponse(new Response(200, [], $body), fn(): array => $data);
    }

    protected function requestResponse(array $data): EHealthResponse
    {
        return new EHealthResponse(
            new Response(200, [], json_encode(['data' => $data], JSON_THROW_ON_ERROR)),
            fn(): array => $data,
            new EmployeeRequestApi()->mapRequestCreate(...),
        );
    }

    protected function requestData(LegalEntity $legalEntity, string $uuid, array $party): array
    {
        return [
            'uuid' => $uuid, 'status' => 'APPROVED', 'legal_entity_uuid' => $legalEntity->uuid,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'start_date' => '2024-01-01',
            'inserted_at' => '2024-01-01T12:00:00Z', 'created_at' => '2024-01-01T12:00:00Z',
            'updated_at' => '2024-01-02T12:00:00Z', 'email' => $party['email'], 'party' => $party,
        ];
    }

    protected function partyData(string $email): array
    {
        return [
            'uuid' => (string) Str::uuid(), 'email' => $email, 'tax_id' => '1234567890',
            'first_name' => 'Тест', 'last_name' => 'Працівник', 'second_name' => null,
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'documents' => [], 'phones' => [],
        ];
    }

    /**
     * Create a legal entity that permits the employee roles used in the scenario.
     *
     * @param  string  $typeName
     * @return LegalEntity
     */
    protected function legalEntity(string $typeName = LegalEntity::TYPE_OUTPATIENT): LegalEntity
    {
        $type = LegalEntityType::firstOrCreate(['name' => $typeName]);

        return LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id,
            'edrpou' => '12345678', 'status' => 'ACTIVE', 'is_active' => true,
        ]);
    }
}
