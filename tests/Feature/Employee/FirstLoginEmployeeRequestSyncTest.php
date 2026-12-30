<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Auth\EHealth\Services\TokenStorage;
use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Events\EHealthUserLogin;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Http\Controllers\HomeController;
use App\Jobs\CompleteSync;
use App\Jobs\EmployeeAccountsSync;
use App\Jobs\EmployeeDetailsUpsert;
use App\Jobs\EmployeeRequestDetailsUpsert;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Jobs\EmployeeRoleSync;
use App\Jobs\EmployeeSync;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\MisLogin;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\EmployeeRequest\EmployeeRequestIndex;
use App\Listeners\eHealth\EmployeeCreate;
use App\Listeners\eHealth\EmployeeRequestActualize;
use App\Listeners\OnRegularLoginSyncronization;
use App\Listeners\Synchronization\FirstLoginSyncChain;
use App\Mail\UserCredentialsMail;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Revision;
use App\Models\Role;
use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redirect;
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
     * A daily batch can be queued while the previous sync still shows as completed.
     *
     * @return void
     * @throws \Throwable
     */
    public function test_manual_sync_waits_for_the_queued_daily_batch_before_the_worker_starts(): void
    {
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        config(['queue.default' => 'database']);
        $event = $this->requestSyncOwnerLogin();
        $component = new EmployeeRequestIndex();
        $component->boot();
        $this->assertFalse($component->isSync());

        new EmployeeRequestActualize()->handle($event);
        $this->assertSame(1, Queue::size('sync'));
        $this->assertSame(
            JobStatus::COMPLETED->value,
            $event->legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST)
        );
        $this->assertTrue($component->isSync());
        $this->mock(EmployeeRequestApi::class)->shouldNotReceive('getMany');

        // A click from an already open page must also be rejected on the server.
        $component->sync(app(EmployeeRequestProcessor::class));

        $this->assertSame(__('forms.errors.sync_already_running'), session('error'));
        $this->assertSame(1, Queue::size('sync'));
    }

    /**
     * A login during the manual first page must leave the daily sync available for a later login.
     *
     * @return void
     * @throws \Throwable
     */
    public function test_daily_sync_skips_the_manual_first_page_without_consuming_the_daily_run(): void
    {
        $event = $this->requestSyncOwnerLogin();
        $listener = new EmployeeRequestActualize();
        $this->mock(EmployeeRequestApi::class)->shouldReceive('getMany')->once()
            ->andReturnUsing(function () use ($listener, $event): EHealthResponse {
                $listener->handle($event);

                return $this->response([]);
            });

        $component = new EmployeeRequestIndex();
        $component->boot();
        $component->sync(app(EmployeeRequestProcessor::class));
        Bus::assertNothingBatched();
        $this->assertFalse($component->isSync());

        $listener->handle($event);
        Bus::assertBatchCount(1);
    }

    /**
     * Only active employee request batches for this legal entity should disable the button.
     *
     * @return void
     */
    public function test_manual_sync_checks_retries_and_ignores_other_legal_entities_and_finished_batches(): void
    {
        $event = $this->requestSyncOwnerLogin();
        $repository = app(BatchRepository::class);
        $repository->store(Bus::batch([])->name('EmployeeRequestsSyncAll')
            ->withOption('legal_entity_id', $this->legalEntity()->id));
        $component = new EmployeeRequestIndex();
        $component->boot();
        $this->assertFalse($component->isSync());

        $batch = $repository->store(Bus::batch([])->name('retry_EmployeeRequestDetailsSync')
            ->withOption('legal_entity_id', $event->legalEntity->id));
        $this->assertTrue($component->isSync());
        $repository->markAsFinished($batch->id);
        $this->assertFalse($component->isSync());
    }

    /**
     * Shared jobs block both entry points only when they belong to a request sync.
     *
     * @param  string  $name
     * @param  string  $syncEntity
     * @return void
     */
    #[TestWith([EmployeeDetailsUpsert::BATCH_NAME, LegalEntity::ENTITY_EMPLOYEE_REQUEST_FULL])]
    #[TestWith([CompleteSync::BATCH_NAME, LegalEntity::ENTITY_EMPLOYEE_REQUEST])]
    public function test_shared_batches_block_only_their_own_sync(string $name, string $syncEntity): void
    {
        $event = $this->requestSyncOwnerLogin();
        $repository = app(BatchRepository::class);
        $component = new EmployeeRequestIndex();
        $component->boot();
        $listener = new EmployeeRequestActualize();
        $repository->store(Bus::batch([])->name($name)
            ->withOption('legal_entity_id', $event->legalEntity->id)
            ->withOption('sync_entity', LegalEntity::ENTITY_EMPLOYEE));
        $this->assertFalse($component->isSync());

        $batch = $repository->store(Bus::batch([])->name($name)
            ->withOption('legal_entity_id', $event->legalEntity->id)
            ->withOption('sync_entity', $syncEntity));
        $this->assertTrue($component->isSync());
        $listener->handle($event);
        Bus::assertNothingBatched();

        $repository->markAsFinished($batch->id);
        $this->assertFalse($component->isSync());
        $listener->handle($event);
        Bus::assertBatchCount(1);
    }

    /**
     * Sign in an owner who can start either daily or manual synchronization.
     *
     * @return EHealthUserLogin
     */
    protected function requestSyncOwnerLogin(): EHealthUserLogin
    {
        $legalEntity = $this->legalEntity();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
        $this->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);
        Auth::shouldUse('ehealth');
        Role::findOrCreate('OWNER', 'ehealth');
        $owner = User::factory()->create();
        $owner->assignRole('OWNER');
        $this->signInForRequestSync($owner, $legalEntity);

        return new EHealthUserLogin($owner, $legalEntity, $owner->uuid, ['employee_request:read']);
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
     * Verify both approved requests are processed and the latest selects the account, regardless of details job order.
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
        $this->assertSame(JobStatus::PROCESSED->value, $employee->syncStatus);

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
        $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);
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

    /**
     * Check account recovery and role assignment in the legal entity selected at login.
     *
     * @param  string  $employeeType
     * @param  bool  $requestHasParty
     * @param  bool  $createAccountAfterSync
     * @param  bool  $provisionThroughMisLogin
     * @return void
     */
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
        setPermissionsTeamId($legalEntity->id);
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

    /**
     * Only an approved edit may transfer an assigned position to the account logging in.
     *
     * @param  string|null  $startDate
     * @param  bool  $isEdit
     * @return void
     */
    #[TestWith(['2023-01-01', false], 'creation')]
    #[TestWith([null, true], 'edit without a start date')]
    #[TestWith(['2023-01-01', true], 'edit retaining the position start date')]
    public function test_login_transfers_an_assigned_position_only_for_an_approved_edit(?string $startDate, bool $isEdit): void
    {
        [$legalEntity, , $oldUser, $newUser, $employee, $request] = $this->createEmployeeDateFixture(
            RequestStatus::APPROVED, $isEdit ? RevisionStatus::APPLIED : null, JobStatus::COMPLETED->value
        );
        $request->update(['start_date' => $startDate]);
        $this->actingAs($newUser, 'ehealth');

        new EmployeeCreate()->handle(new EHealthUserLogin($newUser, $legalEntity, $newUser->uuid, []));

        $this->assertSame($isEdit ? $newUser->id : $oldUser->id, $employee->fresh()->userId);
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
            'sync_status' => $scenario === 'partial approved request' ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            'applied_at' => '2024-01-02 12:00:00',
        ]);
        $request->revision()->create(['status' => 'APPLIED', 'data' => [
            'employee_uuid' => $scenario === 'conflicting revision' ? (string) Str::uuid() : $employee->uuid,
        ]]);
        if ($scenario === 'newer approved request' || $scenario === 'newer partial approved request') {
            $partial = $scenario === 'newer partial approved request';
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
            'partial approved request', 'newer approved request', 'newer partial approved request', 'two matching parties',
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
        $this->assertSame([], new ReflectionProperty($job, 'pendingEmployeeIds')->getValue($job));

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

    /**
     * Reconcile approved requests linked before or during the first login in one pass.
     *
     * @param  bool  $hasPartialRequest
     * @param  bool  $linkedRequests
     * @param  bool  $matchByPartyUuid  The first request has only the party UUID in its revision.
     * @return void
     */
    #[DataProvider('completedRequestScenarios')]
    public function test_first_login_reconciles_details_employees_with_completed_requests(
        bool $hasPartialRequest,
        bool $linkedRequests,
        bool $matchByPartyUuid = false
    ): void {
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
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                'party_id' => $matchByPartyUuid && $index === 0 ? null : $party->id,
                'employee_id' => $linkedRequests ? $employee->id : null, 'employee_type' => $type, 'position' => $position,
                'start_date' => $startDate, 'email' => $user->email, 'status' => 'APPROVED',
                'applied_at' => $partial ? null : $appliedAt,
                'sync_status' => $partial ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            ]);
            if ($matchByPartyUuid && $index === 0) {
                $request->revision()->create([
                    'status' => RevisionStatus::APPLIED, 'data' => ['party' => ['uuid' => $party->uuid]],
                ]);
            }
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
            $preventedLazyLoading = Model::preventsLazyLoading();
            try {
                Model::preventLazyLoading();
                $job = $this->runJob($job, $laterUser);
            } finally {
                Model::preventLazyLoading($preventedLazyLoading);
            }
        }
        $this->assertInstanceOf(CompleteSync::class, $job);

        $this->assertFalse(Repository::employee()->isAccountSyncNeeded($legalEntity));
        foreach ([$earlierUser, $laterUser] as $index => $user) {
            $employee = $employees[$index]->fresh();
            $request = $requests[$index]->fresh();
            $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);
            $this->assertSame($user->id, $employee->userId);
            $this->assertSame($request->getRawOriginal('applied_at'), $employee->getRawOriginal('inserted_at'));
            $this->assertSame($employee->id, $request->employeeId);
            $this->assertSame($party->id, $request->partyId);
            $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        }
        foreach (activeGuards() as $guard) {
            $this->assertTrue($earlierUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($laterUser->fresh()->hasRole('HR', $guard));
            $this->assertFalse($laterUser->fresh()->hasRole('ASSISTANT', $guard));
        }
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $employees[0]->id, 'user_id' => $laterUser->id]);
    }

    /**
     * @return array<string, array{bool, bool, 2?: bool}>
     */
    public static function completedRequestScenarios(): array
    {
        return [
            'all requests are completed and linked' => [false, true],
            'all requests are completed without employee links' => [false, false],
            'completed and partial requests share a party' => [true, true],
            'two positions with a party matched by revision UUID' => [true, false, true],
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
            'pending request' => [RequestStatus::NEW],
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
            'rejected with a stored approved request' => [RequestStatus::REJECTED, RevisionStatus::APPLIED, true],
            'expired with a stored approved request' => [RequestStatus::EXPIRED, RevisionStatus::APPLIED, true],
            'unresolved linked approved request' => [RequestStatus::APPROVED, RevisionStatus::APPLIED, false, JobStatus::PARTIAL->value],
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

    /**
     * Finishing employee details must not close a blocked account check or defer another position of this party.
     *
     * @param  string|null  $decisionDate
     * @return void
     * @throws \Throwable
     */
    #[TestWith([null], 'decision date missing')]
    #[TestWith(['2025-02-01'], 'decision dated but details still pending')]
    public function test_account_sync_defers_only_the_position_with_an_unresolved_request(?string $decisionDate): void
    {
        [$legalEntity, $party, $earlier, $later, $employee, $older] = $this->createEmployeeDateFixture(
            RequestStatus::APPROVED, RevisionStatus::APPLIED, JobStatus::COMPLETED->value,
        );
        $employee->setSyncStatus(JobStatus::PROCESSED);
        $newer = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'email' => $earlier->email, 'employee_type' => 'ASSISTANT',
            'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::PARTIAL->value, 'applied_at' => $decisionDate,
        ]);
        $hr = Employee::wherePartyId($party->id)->whereEmployeeType('HR')->sole();
        $other = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $hr->id, 'email' => $later->email, 'employee_type' => 'HR',
            'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::COMPLETED->value, 'applied_at' => '2025-01-01',
        ]);

        $repository = Repository::employee();
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertSame(JobStatus::COMPLETED->value, $employee->fresh()->syncStatus);
        $this->assertSame($earlier->id, $employee->fresh()->userId);
        $this->assertNull($older->fresh()->accountSyncStatus);
        $this->assertNull($newer->fresh()->accountSyncStatus);
        $this->assertSame(JobStatus::COMPLETED->value, $other->fresh()->accountSyncStatus);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));

        // Details can identify a different position, leaving the previous request in charge of this one.
        $newer->update(['employee_id' => $hr->id]);
        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertSame($later->id, $employee->fresh()->userId);
        $this->assertSame(JobStatus::COMPLETED->value, $older->fresh()->accountSyncStatus);
        $this->assertSame($later->id, $hr->fresh()->userId);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
    }

    public function test_request_sync_retries_an_unlinked_approved_request_after_the_position_completes(): void
    {
        [$legalEntity, $party, $oldUser, $newUser, $employee, $request] = $this->createEmployeeDateFixture(
            RequestStatus::APPROVED, null, JobStatus::PARTIAL->value,
        );
        $request->update(['employee_id' => null]);
        $employee->setSyncStatus(JobStatus::PROCESSED);

        $partyData = $this->partyData($newUser->email);
        $partyData['uuid'] = $party->uuid;
        $data = $this->requestData($legalEntity, $request->uuid, $partyData);
        $data['start_date'] = $employee->getRawOriginal('start_date');
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->twice()->with($request->uuid)->andReturn($this->requestResponse($data));
        $api->shouldReceive('getEmployeeIdWithMisToken')->twice()->with($request->uuid)->andReturn(
            $this->response(['employee_id' => null]),
            $this->response(['employee_id' => $employee->uuid]),
        );
        $api->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou], 1)
            ->andReturn($this->response([['uuid' => $request->uuid, 'status' => 'APPROVED']]));
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $oldUser, isFirstLogin: false);

        $this->assertSame(JobStatus::PARTIAL->value, $request->refresh()->syncStatus);
        $this->assertNull($request->employeeId);
        $this->assertNull($request->accountSyncStatus);
        $this->assertSame(JobStatus::COMPLETED->value, $employee->refresh()->syncStatus);
        $this->assertSame($oldUser->id, $employee->userId);
        $repository = Repository::employee();
        $match = $repository->requestForEmployeeDetails($employee, $employee->divisionUuid, $data['start_date']);
        $this->assertSame($request->id, $match?->id);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));

        $job = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $oldUser, isFirstLogin: false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
        $this->runJob($job, $oldUser, isFirstLogin: false);

        $this->assertSame(JobStatus::COMPLETED->value, $request->refresh()->syncStatus);
        $this->assertSame($employee->id, $request->employeeId);
        $this->assertSame(JobStatus::COMPLETED->value, $request->accountSyncStatus);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $newUser->id]);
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

    /**
     * Recover a stopped position without an approved request when a later request interrupted role synchronization.
     *
     * @param  bool  $freshChain
     * @param  bool  $hasPendingRequest
     * @return void
     */
    #[TestWith([true, true], 'fresh chain with unrelated request details')]
    #[TestWith([true, false], 'fresh chain without pending details')]
    #[TestWith([false, true], 'retry the serialized request job')]
    public function test_interrupted_sync_revokes_a_stopped_position_without_an_approved_request(
        bool $freshChain,
        bool $hasPendingRequest
    ): void {
        $legalEntity = $this->legalEntity();
        setPermissionsTeamId($legalEntity->id);
        Auth::shouldUse('ehealth');
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('HR', $guard);
        }

        $owner = User::factory()->create();
        $partyData = $this->partyData('worker@example.test');
        $party = Party::create(Arr::only($partyData, ['uuid', 'first_name', 'last_name', 'tax_id']));
        $worker = User::factory()->create([
            'party_id' => $party->id, 'email' => $partyData['email'], 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $position = [
            'uuid' => (string) Str::uuid(), 'employee_type' => 'HR', 'position' => 'P14', 'start_date' => '2023-11-19',
        ];
        $employee = Employee::create($position + [
            'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id, 'user_id' => $worker->id,
            'status' => 'APPROVED', 'is_active' => true, 'inserted_at' => '2023-11-19 00:00:00',
        ]);
        $employee->setSyncStatus(JobStatus::PARTIAL);
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        $link = ['employee_id' => $employee->id, 'user_id' => $worker->id];
        $this->assertDatabaseHas('employee_users', $link);
        $this->assertTrue($worker->fresh()->hasRole('HR', 'ehealth'));

        // eHealth can return is_active=true even after the position has stopped.
        $employees = Mockery::mock(EmployeeApi::class);
        $employees->shouldReceive('withToken')->once()->andReturnSelf();
        $employees->shouldReceive('getDetails')->once()->with($employee->uuid, null, true)
            ->andReturn($this->response([
                'employee' => new EmployeeDetails($position + [
                    'status' => 'STOPPED', 'is_active' => true, 'end_date' => '2026-12-03',
                ]),
                'party' => $partyData, 'division' => null, 'documents' => [], 'phones' => [],
            ]));
        $this->instance(EmployeeApi::class, $employees);

        $other = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::REJECTED, 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $requests = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requests->shouldReceive('withToken')->andReturnSelf();
        $requests->shouldReceive('getMany')->times($freshChain ? 2 : 1)
            ->andReturn($this->response([['uuid' => $other->uuid, 'status' => 'REJECTED']]));
        $requests->shouldReceive('getDetails')->once()->with($other->uuid)
            ->andThrow(new RuntimeException('Request details unavailable'));
        $this->instance(EmployeeRequestApi::class, $requests);

        $options = ['can_read_employee_details' => true];
        $job = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $owner, false, $options);
        $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
        $job = $this->runJob($job, $owner, false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
        $this->assertThrows(fn () => $this->runJob($job, $owner, false), RuntimeException::class, 'Request details unavailable');
        $this->assertSame(JobStatus::PROCESSED->value, $employee->refresh()->syncStatus);
        $this->assertSame('STOPPED', $employee->getRawOriginal('status'));
        $this->assertTrue($employee->isActive);
        $this->assertDatabaseHas('employee_users', $link);

        if ($hasPendingRequest) {
            $data = $this->requestData($legalEntity, $other->uuid, $this->partyData('other@example.test'));
            $data['status'] = 'REJECTED';
            $requests->shouldReceive('getDetails')->once()->with($other->uuid)->andReturn($this->requestResponse($data));
        } else {
            $other->update(['sync_status' => JobStatus::COMPLETED->value]);
        }
        if ($freshChain) {
            $job = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $owner, false, $options);
        }
        if ($hasPendingRequest) {
            $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
            $job = $this->runJob($job, $owner, false);
        }

        $this->assertInstanceOf(CompleteSync::class, $job);
        $this->assertDatabaseMissing('employee_requests', ['employee_id' => $employee->id]);
        $this->assertSame(JobStatus::COMPLETED->value, $employee->refresh()->syncStatus);
        $this->assertTrue($employee->isActive);
        $this->assertDatabaseMissing('employee_users', $link);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($worker->fresh()->hasRole('HR', $guard));
        }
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
     * Check the batch token for activity lookups and access before and after the batch finishes.
     *
     * @param  string  $role
     * @param  bool|null  $remoteActive  Null models a list response without is_active.
     * @param  bool  $existingInactive
     * @param  bool  $expectedActive
     * @return void
     */
    #[TestWith(['OWNER', true, false, true], 'active owner from list')]
    #[TestWith(['OWNER', null, false, true], 'details confirm active owner')]
    #[TestWith(['OWNER', null, false, false], 'details confirm inactive owner')]
    #[TestWith(['DOCTOR', true, false, true], 'new active doctor')]
    #[TestWith(['OWNER', false, false, false], 'new explicitly inactive owner')]
    #[TestWith(['HR', false, false, false], 'new explicitly inactive HR')]
    #[TestWith(['OWNER', null, true, false], 'approved request for an existing inactive owner')]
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
        $insertedAt = $existingInactive ? '2023-12-31 12:00:00' : null;
        $request = EmployeeRequest::create($position + [
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'employee_id' => $existing?->id,
            'email' => $user->email, 'user_id' => $user->id, 'status' => RequestStatus::NEW, 'inserted_at' => $insertedAt,
        ]);
        $request->revision()->create(['status' => RevisionStatus::SENT, 'data' => [
            'employee_uuid' => $existing?->uuid, 'employee_request_data' => $position, 'party' => $party,
        ]]);

        $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $requestApi->shouldReceive('withToken')->twice()->andReturnSelf();
        $requestApi->shouldReceive('getMany')->once()->andReturn($this->response([[
            'uuid' => $request->uuid, 'status' => 'APPROVED', 'inserted_at' => '2024-01-01T12:00:00Z',
        ]]));
        $details = array_replace($this->requestData($legalEntity, $request->uuid, $party), $position);
        $requestApi->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse($details));
        $requestApi->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
            ->andThrow(new RuntimeException('Temporary employee lookup failure'));
        $this->instance(EmployeeRequestApi::class, $requestApi);
        $remote = $position + ['uuid' => $employeeUuid, 'status' => 'APPROVED', 'party' => $party];
        if ($remoteActive !== null) {
            $remote['is_active'] = $remoteActive;
        }
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $needsDetails = $remoteActive === null && !$existingInactive;
        $employeeApi->shouldReceive('withToken')->with('sync-test-token')->times($needsDetails ? 2 : 1)->andReturnSelf();
        $employeeApi->shouldReceive('getMany')->once()->andReturn($this->response([$remote]));
        if ($needsDetails) {
            $employeeApi->shouldReceive('when')->passthru();
            $employeeApi->shouldReceive('getDetails')->once()->with($employeeUuid)
                ->andReturn($this->response($remote + ['is_active' => $expectedActive]));
        } else {
            $employeeApi->shouldNotReceive('getDetails');
        }
        $this->instance(EmployeeApi::class, $employeeApi);

        $next = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $user, isFirstLogin: false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $next);
        $employee = Employee::whereUuid($employeeUuid)->sole();
        $request->refresh();
        $this->assertSame(JobStatus::PARTIAL->value, $request->syncStatus);
        $this->assertSame(RevisionStatus::APPLIED, $request->revision->status);
        $this->assertSame($employee->id, $request->employeeId);
        $this->assertNull($request->appliedAt);
        $this->assertNull($employee->insertedAt);
        $this->assertSame($expectedActive, (bool) $employee->isActive);
        $this->assertSame($expectedActive, $employee->users()->whereKey($user->id)->exists());
        foreach (activeGuards() as $guard) {
            $this->assertSame($expectedActive, $user->fresh()->hasRole($role, $guard));
        }
        $this->assertSame(
            $insertedAt ?? Carbon::parse($details['inserted_at'])->setTimezone(config('app.timezone'))->toDateTimeString(),
            $request->getRawOriginal('inserted_at'),
        );
        $requestInsertedAt = $request->getRawOriginal('inserted_at');

        $next = $this->runJob($next, $user, isFirstLogin: false);
        $this->assertInstanceOf(CompleteSync::class, $next);
        $employee->refresh();
        $request->refresh();
        $this->assertSame(JobStatus::COMPLETED->value, $request->syncStatus);
        $this->assertSame(RevisionStatus::APPLIED, $request->revision->status);
        $this->assertSame($employee->id, $request->employeeId);
        $this->assertSame($requestInsertedAt, $request->getRawOriginal('inserted_at'));
        $this->assertTrue($request->appliedAt->equalTo(Carbon::parse($details['updated_at'])));
        $this->assertSame(
            $existingInactive ? null : $request->getRawOriginal('applied_at'),
            $employee->getRawOriginal('inserted_at'),
        );
        $this->assertSame($user->id, $employee->userId);
        $this->assertSame($expectedActive, (bool) $employee->isActive);
        $this->assertSame($expectedActive, $employee->users()->whereKey($user->id)->exists());
        $this->assertSame($expectedActive, User::withLegalEntityAccess($user->uuid, $legalEntity->uuid)->exists());
        foreach (activeGuards() as $guard) {
            $this->assertSame($expectedActive, $user->fresh()->hasRole($role, $guard));
        }
    }

    /**
     * Retry with the session token without creating a position or granting access on failure.
     *
     * @param  string|null  $mismatchedField
     * @return void
     */
    #[TestWith([null], 'details request failed')]
    #[TestWith(['uuid'], 'different employee')]
    #[TestWith(['legal_entity_uuid'], 'different legal entity')]
    public function test_single_approved_request_retries_missing_activity_without_granting_access_on_failure(?string $mismatchedField): void
    {
        $legalEntity = $this->legalEntity();
        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('RECEPTIONIST', $guard);
        }
        $user = User::factory()->create(['inserted_at' => '2023-01-01']);
        $party = $this->partyData($user->email);
        $position = ['employee_type' => 'RECEPTIONIST', 'position' => 'P10', 'start_date' => '2024-01-01'];
        $request = EmployeeRequest::create($position + [
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'email' => $user->email, 'user_id' => $user->id, 'status' => RequestStatus::NEW,
        ]);
        $request->revision()->create(['status' => RevisionStatus::SENT, 'data' => [
            'employee_request_data' => $position, 'party' => $party,
        ]]);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'sync-test-token');
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('getDetails')->twice()->with($request->uuid)
            ->andReturn($this->requestResponse($position + $this->requestData($legalEntity, $request->uuid, $party)));
        $this->instance(EmployeeRequestApi::class, $api);
        $uuid = (string) Str::uuid();
        $remote = $position + ['uuid' => $uuid, 'status' => 'APPROVED', 'party' => $party];
        $employees = Mockery::mock(EmployeeApi::class);
        $employees->shouldReceive('when')->passthru();
        $employees->shouldNotReceive('withToken');
        $employees->shouldReceive('getMany')->twice()->andReturn($this->response([$remote]));
        $details = $remote + ['is_active' => true, 'legal_entity_uuid' => $legalEntity->uuid];
        $firstAttempt = $employees->shouldReceive('getDetails')->once()->with($uuid);
        if ($mismatchedField === null) {
            $firstAttempt->andThrow(new RuntimeException('Activity lookup failed'));
        } else {
            $firstAttempt->andReturn($this->response([$mismatchedField => (string) Str::uuid()] + $details));
        }
        $employees->shouldReceive('getDetails')->once()->with($uuid)->andReturn($this->response($details));
        $this->instance(EmployeeApi::class, $employees);
        $processor = app(EmployeeRequestProcessor::class);

        $this->assertThrows(
            fn () => $processor->syncSinglePendingRequest($request, $legalEntity),
            RuntimeException::class,
            $mismatchedField === null ? 'Activity lookup failed' : __('employees.request_employee_mismatch'),
        );
        $this->assertSame(RequestStatus::NEW, $request->refresh()->status);
        $this->assertSame(RevisionStatus::SENT, $request->revision->status);
        $this->assertNull($request->employeeId);
        $this->assertDatabaseMissing('employees', ['uuid' => $uuid]);
        $this->assertDatabaseMissing('employee_users', ['user_id' => $user->id]);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($user->fresh()->hasRole('RECEPTIONIST', $guard));
        }

        $result = $processor->syncSinglePendingRequest($request, $legalEntity);
        $this->assertSame(EmployeeRequestProcessor::OUTCOME_APPROVED, $result['outcome']);
        $employee = Employee::whereUuid($uuid)->sole();
        $this->assertTrue($employee->isActive);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole('RECEPTIONIST', $guard));
        }
    }

    /**
     * Sign in the owner with the scope required to synchronize employee requests.
     *
     * @param  User  $owner
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    protected function signInForRequestSync(User $owner, LegalEntity $legalEntity): void
    {
        $this->actingAs($owner, 'ehealth');
        $permission = Permission::findOrCreate('employee_request:read', 'ehealth');
        $permission->legalEntityTypes()->syncWithoutDetaching([$legalEntity->legalEntityTypeId]);
        Role::findByName('OWNER', 'ehealth')->givePermissionTo($permission);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'sync-test-token');
        $owner->syncPermissions('employee_request:read');
        app(TokenStorage::class)->storeScopesFromUserPermissions($owner);
        $this->assertTrue($owner->can('employee_request:read'));
    }

    /**
     * Report one translated error without applying the request or scheduling the next page.
     *
     * @param  string  $scenario
     * @return void
     */
    #[TestWith(['list'])]
    #[TestWith(['batch search'])]
    #[TestWith(['single search'])]
    public function test_manual_request_sync_reports_ehealth_errors_once(string $scenario): void
    {
        $legalEntity = $this->legalEntity();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EMPLOYEE_REQUEST);
        $this->app->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);
        Auth::shouldUse('ehealth');
        Role::findOrCreate('OWNER', 'ehealth');
        $owner = User::factory()->create();
        $owner->assignRole('OWNER');
        $this->signInForRequestSync($owner, $legalEntity);

        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::NEW, 'employee_type' => 'ASSISTANT', 'position' => 'P1',
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::SENT,
            'data' => [
                'employee_request_data' => ['employee_type' => 'ASSISTANT', 'position' => 'P1'],
                'party' => $this->partyData('pending@example.test'),
            ],
        ]);
        $approvedRequest = ['uuid' => $request->uuid, 'status' => 'APPROVED'];
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $employees = Mockery::mock(EmployeeApi::class);
        $this->instance(EmployeeRequestApi::class, $api);
        $this->instance(EmployeeApi::class, $employees);

        if ($scenario === 'list') {
            $error = new EHealthValidationException(['error' => ['type' => 'validation_failed']]);
            $api->shouldReceive('getMany')->once()->andThrow($error);
            $expected = $error->getFormattedMessage();
        } elseif ($scenario === 'batch search') {
            $api->shouldReceive('getMany')->once()->andReturn($this->response([$approvedRequest], 1, 2));
            $employees->shouldReceive('getMany')->once()->andThrow(new EHealthConnectionException('Search unavailable'));
            $expected = __('messages.connection_exception');
        } else {
            $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->response($approvedRequest));
            $employees->shouldReceive('getMany')->once()->andThrow(
                new EHealthResponseException(new EHealthResponse(new Response(429, [], '{}'))),
            );
            $expected = __('errors.ehealth.messages.too_many_requests');
        }

        $component = new EmployeeRequestIndex();
        $component->boot();
        $processor = app(EmployeeRequestProcessor::class);
        if ($scenario === 'single search') {
            $component->syncOne($request->id, $processor);
        } else {
            $component->sync($processor);
        }

        $events = \Livewire\store($component)->get('dispatched', []);
        $this->assertCount(1, $events);
        $this->assertSame([
            'name' => 'flashMessage',
            'params' => [['message' => $expected, 'type' => 'error']],
        ], $events[0]->serialize());
        $this->assertFalse(session()->has('error'));
        $this->assertSame(
            $scenario === 'single search' ? JobStatus::COMPLETED->value : JobStatus::FAILED->value,
            $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST),
        );
        $this->assertSame(RequestStatus::NEW, $request->refresh()->status);
        $this->assertNull($request->syncStatus);
        $this->assertSame(RevisionStatus::SENT, $request->revision()->firstOrFail()->status);
        Bus::assertNothingBatched();
    }

    /**
     * An empty page must not start account recovery in Livewire, even for synchronized approved requests.
     *
     * @param  string  $work
     * @param  string|null  $resume
     * @return void
     */
    #[TestWith(['none'])]
    #[TestWith(['approvedRequest'])]
    #[TestWith(['approvedRequest', 'button'])]
    #[TestWith(['processed', 'login'])]
    public function test_empty_manual_sync_defers_local_work_until_the_worker_runs(string $work, ?string $resume = null): void
    {
        // Exercise the actual batch payload, including its recovery after logout.
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        config(['queue.default' => 'database']);
        $legalEntity = $this->legalEntity();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $this->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);
        Auth::shouldUse('ehealth');
        Role::findOrCreate('OWNER', 'ehealth');
        $owner = User::factory()->create();
        $owner->assignRole('OWNER');
        $this->signInForRequestSync($owner, $legalEntity);
        $party = Party::create(['first_name' => 'Test', 'last_name' => 'Staff']);
        $user = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-01-01']);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
        }
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'start_date' => '2024-01-01',
            'user_id' => $user->id, 'status' => 'APPROVED', 'is_active' => true,
        ]);
        $employee->setSyncStatus($work === 'processed' ? JobStatus::PROCESSED : JobStatus::COMPLETED);
        if ($work === 'approvedRequest') {
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                'employee_id' => $employee->id, 'status' => RequestStatus::APPROVED, 'employee_type' => 'ASSISTANT',
                'position' => 'P1', 'sync_status' => JobStatus::COMPLETED->value, 'applied_at' => '2024-01-02',
            ]);
        }
        $positionReads = 0;
        Event::listen('eloquent.retrieved: ' . Employee::class, function () use (&$positionReads): void {
            $positionReads++;
        });
        $this->mock(EmployeeRequestApi::class)->shouldReceive('getMany')
            ->times($work === 'none' ? 1 : 2)->andReturn($this->response([]));
        $component = new EmployeeRequestIndex();
        $component->boot();
        $component->sync(app(EmployeeRequestProcessor::class));

        $this->assertSame(0, $positionReads, 'The HTTP request should only check whether local work exists.');
        $this->assertFalse($user->fresh()->hasRole('ASSISTANT', 'ehealth'));
        if ($work === 'none') {
            $this->assertSame(0, Queue::size('sync'));
            $this->assertSame(JobStatus::COMPLETED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));

            return;
        }

        $this->assertSame(JobStatus::PROCESSING->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
        $component->sync(app(EmployeeRequestProcessor::class));
        $this->assertSame(1, Queue::size('sync'), 'A second click must not enqueue the same work.');
        $job = Queue::pop('sync');
        $this->assertSame(EmployeeAccountsSync::class, $job->resolveName());

        if ($resume !== null) {
            $failure = new RuntimeException('Worker interrupted');
            $job->fail($failure);
            app('queue.failer')->log('database', 'sync', $job->getRawBody(), $failure);
            $this->assertSame(JobStatus::FAILED->value, $legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));

            if ($resume === 'login') {
                Auth::guard('ehealth')->logout();
                session()->flush();
                $this->actingAs($owner, 'ehealth');
                session()->put(config('ehealth.api.oauth.bearer_token'), 'new-login-token');
                $event = new EHealthUserLogin($owner, $legalEntity, $owner->uuid, ['employee_request:read']);
                new OnRegularLoginSyncronization()->handle($event);
            } else {
                $component->sync(app(EmployeeRequestProcessor::class));
            }
            $this->assertDatabaseMissing('failed_jobs', ['uuid' => $job->uuid()]);
            $job = Queue::pop('sync');
            $this->assertSame(EmployeeAccountsSync::class, $job->resolveName());
        }

        // The worker needs no active login or additional request to eHealth.
        Auth::guard('ehealth')->logout();
        session()->flush();
        $job->fire();

        $this->assertSame(0, Queue::size('sync'));
        $this->assertSame(JobStatus::COMPLETED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
        $this->assertSame(JobStatus::COMPLETED->value, $employee->fresh()->syncStatus);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole('ASSISTANT', $guard));
        }

        $this->signInForRequestSync($owner, $legalEntity->refresh());
        $component = new EmployeeRequestIndex();
        $component->boot();
        $component->sync(app(EmployeeRequestProcessor::class));
        $this->assertSame(0, Queue::size('sync'), 'An unchanged approved request must not queue another reconciliation.');
        $this->assertSame(JobStatus::COMPLETED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
    }

    /**
     * A manual sync transfers owner access after the last list page, even with no detail jobs.
     *
     * @param  bool  $paginated
     * @param  bool  $failTransfer
     * @param  bool  $unresolvedFirst  Exercise missing and ambiguous matches before the approved OWNER request.
     * @return void
     */
    #[TestWith([false], 'one page')]
    #[TestWith([true], 'two pages')]
    #[TestWith([false, true], 'one page with a failed account transfer')]
    #[TestWith([true, false, true], 'unresolved manual and queued pages before OWNER transfer')]
    public function test_manual_request_sync_transfers_owner_access_without_pending_details(
        bool $paginated,
        bool $failTransfer = false,
        bool $unresolvedFirst = false
    ): void {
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
        $this->signInForRequestSync($previousOwner, $legalEntity);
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
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $approvedRequest = [
            'uuid' => $request->uuid, 'status' => 'APPROVED', 'updated_at' => '2024-01-02T12:00:00Z',
        ];
        $pages = $paginated ? [[$approvedRequest], []] : [[$approvedRequest]];
        $deferred = [];
        if ($unresolvedFirst) {
            $pages = [];
            foreach ([1, 2] as $page) {
                $historical = EmployeeRequest::create([
                    'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                    'status' => RequestStatus::NEW, 'sync_status' => JobStatus::PARTIAL->value,
                    'employee_type' => 'ASSISTANT', 'position' => 'P1',
                ]);
                $historical->revision()->create([
                    'status' => RevisionStatus::SENT,
                    'data' => [
                        'employee_request_data' => ['employee_type' => 'ASSISTANT', 'position' => 'P1'],
                        'party' => $this->partyData("historical{$page}@example.test"),
                    ],
                ]);
                $deferred[] = $historical;
                $pages[] = [['uuid' => $historical->uuid, 'status' => 'APPROVED']];
            }
            $pages[] = [$approvedRequest];
            $candidate = ['employee_type' => 'ASSISTANT', 'position' => 'P1'];
            $employeeApi->shouldReceive('withToken')->twice()->with('sync-test-token')->andReturnSelf();
            $employeeApi->shouldReceive('getMany')->times(3)->andReturn(
                $this->response([]),
                $this->response([
                    ['uuid' => (string) Str::uuid()] + $candidate,
                    ['uuid' => (string) Str::uuid()] + $candidate,
                ]),
                $this->response([$position]),
            );
        } else {
            $employeeApi->shouldReceive('getMany')->once()->andReturn($this->response([$position]));
        }

        $api->shouldNotReceive('getDetails');
        foreach ($pages as $index => $data) {
            $args = [$filters];
            if ($index > 0) {
                $api->shouldReceive('withToken')->once()->andReturnSelf();
                $args[] = $index + 1;
            }
            $api->shouldReceive('getMany')->once()->with(...$args)
                ->andReturn($this->response($data, $index + 1, count($pages)));
        }
        $this->instance(EmployeeRequestApi::class, $api);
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

        $this->assertSame($previousOwner->id, $employee->fresh()->userId);
        $this->assertSame(JobStatus::PROCESSING->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
        $batch = Bus::batched(fn ($batch): bool => true)->sole();
        $job = $batch->jobs->sole();
        if ($paginated) {
            $this->assertInstanceOf(EmployeeRequestsSyncAll::class, $job);
            $this->assertInstanceOf(CompleteSync::class, $this->runJob($job, $previousOwner, isFirstLogin: false));
        } else {
            $this->assertInstanceOf(EmployeeAccountsSync::class, $job);
            $job = unserialize(serialize($job));
            $job->withFakeBatch(options: $batch->options);
            $job->middleware();
            if ($failTransfer) {
                $this->assertThrows(fn () => $job->handle(), RuntimeException::class, 'Account transfer failed');
                $job->failed(new RuntimeException('Account transfer failed'));
            } else {
                $job->handle();
                $this->assertSame(JobStatus::COMPLETED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
            }
        }

        foreach ($deferred as $historical) {
            $this->assertSame(JobStatus::FAILED->value, $historical->refresh()->syncStatus);
            $this->assertSame(RequestStatus::NEW, $historical->status);
            $this->assertNull($historical->appliedAt);
            $this->assertSame(RevisionStatus::SENT, $historical->revision()->firstOrFail()->status);
        }
        $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->syncStatus);
        if ($failTransfer) {
            $this->assertSame(JobStatus::FAILED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST));
            $this->assertSame($previousOwner->id, $employee->fresh()->userId);
            $this->assertTrue($previousOwner->fresh()->hasRole('OWNER', 'ehealth'));
            $this->assertFalse($newOwner->fresh()->hasRole('OWNER', 'ehealth'));
            Bus::assertBatchCount(1);

            return;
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
     * The specialist signs in with their own scopes after the owner's synchronization.
     *
     * @param  bool  $throughDetailsJob
     * @return void
     */
    #[TestWith([false], 'manual request list followed by queued details')]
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
        $this->signInForRequestSync($owner, $legalEntity);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($edit->uuid)->andReturn($this->requestResponse(
            array_replace($this->requestData($legalEntity, $edit->uuid, ['email' => $newUser->email] + $partyData), [
                'employee_type' => 'SPECIALIST', 'position' => 'P10', 'updated_at' => '2025-01-02T12:00:00Z',
            ]),
        ));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($edit->uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));
        if (!$throughDetailsJob) {
            $api->shouldReceive('getMany')->once()->with(['edrpou' => $legalEntity->edrpou])
                ->andReturn($this->response([[
                    'uuid' => $edit->uuid, 'status' => 'APPROVED', 'inserted_at' => '2024-01-01T12:00:00Z',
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
                $job = new EmployeeRequestDetailsUpsert($edit, $legalEntity);
            } else {
                $component->sync($processor);
                $this->assertSame(JobStatus::PARTIAL->value, $edit->fresh()->syncStatus);
                $this->assertSame($oldUser->id, $employee->fresh()->userId);
                $job = Bus::batched(fn ($batch): bool => true)->sole()->jobs->sole();
                $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
            }

            $this->assertInstanceOf(CompleteSync::class, $this->runJob($job, $owner, isFirstLogin: false));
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
        session()->put(config('ehealth.api.oauth.bearer_token'), 'specialist-test-token');
        $newUser->syncPermissions(['person_request:write']);
        app(TokenStorage::class)->storeScopesFromUserPermissions($newUser);
        $this->assertTrue($newUser->can('person_request:write'));
        $this->assertSame(route('persons.index', ['legalEntity' => $legalEntity]), new HomeController()->dashboard()->getTargetUrl());
    }

    /**
     * Verify the account and its roles in the legal entity of the approved edit.
     *
     * @param  array  $editedFields
     * @return void
     */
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
        setPermissionsTeamId($legalEntity->id);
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

    /**
     * Keep the current account link while the latest approved request waits for details.
     *
     * @param  string|null  $decisionDate
     * @return void
     */
    #[TestWith(['2024-07-01 12:00:00'], 'decision date already known')]
    #[TestWith([null], 'decision date pending')]
    public function test_a_failed_refresh_of_the_latest_approved_request_keeps_the_current_account_link(?string $decisionDate): void
    {
        $legalEntity = $this->legalEntity();
        $party = Party::create(['first_name' => 'Тест', 'last_name' => 'Працівник']);
        $oldUser = User::factory()->create(['party_id' => $party->id]);
        $newUser = User::factory()->create(['party_id' => $party->id]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'user_id' => $newUser->id, 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => 'APPROVED', 'start_date' => '2024-01-01', 'is_active' => true,
        ]);
        foreach ([
            [$oldUser, 'APPROVED', JobStatus::COMPLETED, '2024-01-02 12:00:00'],
            [$newUser, 'APPROVED', JobStatus::PARTIAL, $decisionDate],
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

        EmployeeRequest::whereEmployeeId($employee->id)->update(['start_date' => null]);
        Repository::employee()->linkAccountFromApprovedEdit($oldUser, $legalEntity);

        $this->assertSame($newUser->id, $employee->fresh()->userId);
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

    /**
     * A stale details response cannot reopen a locally superseded request.
     *
     * @return void
     */
    public function test_new_details_do_not_reopen_a_superseded_request(): void
    {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::EXPIRED, 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $request->revision()->create(['status' => RevisionStatus::OUTDATED, 'data' => []]);
        $details = $this->requestData($legalEntity, $request->uuid, $this->partyData($user->email));
        $details['status'] = 'NEW';
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($this->requestResponse($details));
        $api->shouldNotReceive('getEmployeeIdWithMisToken');
        $this->instance(EmployeeRequestApi::class, $api);

        $this->runJob(new EmployeeRequestDetailsUpsert($request, $legalEntity), $user);

        $request->refresh();
        $this->assertSame(RequestStatus::EXPIRED, $request->status);
        $this->assertSame(JobStatus::PARTIAL->value, $request->syncStatus);
        $this->assertNull($request->appliedAt);
        $this->assertSame(RevisionStatus::OUTDATED, $request->revision->status);
    }

    /**
     * Complete only the positions whose party transaction committed and retry the others.
     * The account sync status on an approved request must also recover work without a PROCESSED position.
     *
     * @param  bool  $processed
     * @return void
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_account_sync_rolls_back_only_the_failed_party_and_can_retry_synchronized_approved_requests(bool $processed): void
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
                $employee->setSyncStatus($processed ? JobStatus::PROCESSED : JobStatus::COMPLETED);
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
            $failed = in_array($index, [1, 2], true);
            $this->assertSame($failed ? null : $user->id, $employee->refresh()->userId);
            $this->assertSame($failed && $processed ? JobStatus::PROCESSED->value : JobStatus::COMPLETED->value, $employee->syncStatus);
            $this->assertSame($failed ? null : JobStatus::COMPLETED->value,
                EmployeeRequest::whereEmployeeId($employee->id)->value('account_sync_status'));
        }

        $retried = [];
        Event::listen('eloquent.saving: ' . Employee::class, function (Employee $employee) use (&$retried): void {
            $retried[] = $employee->id;
        });
        Repository::employee()->syncEmployeeAccounts([], $legalEntity);
        $this->assertSame([$positions[1][0]->id, $positions[2][0]->id], $retried);
        $this->assertFalse(Repository::employee()->isAccountSyncNeeded($legalEntity));
        foreach ($positions as [$employee, $user]) {
            $this->assertSame($user->id, $employee->refresh()->userId);
            $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);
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

    /**
     * A list retry must schedule details when eHealth approved a request before its first import finished.
     *
     * @return void
     */
    public function test_interrupted_import_recovers_an_approved_request_without_a_local_revision(): void
    {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $uuid = (string) Str::uuid();
        $partyData = $this->partyData($user->email);
        $data = $this->requestData($legalEntity, $uuid, $partyData);
        $new = ['uuid' => $uuid, 'status' => 'NEW', 'inserted_at' => $data['inserted_at']];
        $approved = Arr::only($data, ['uuid', 'status', 'inserted_at', 'updated_at']);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getMany')->times(3)->andReturn(
            $this->response([$new]), $this->response([$approved]), $this->response([$approved]),
        );
        $this->instance(EmployeeRequestApi::class, $api);

        $first = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $user, isFirstLogin: false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $first);
        $request = EmployeeRequest::whereUuid($uuid)->sole();
        $this->assertSame(RequestStatus::NEW, $request->status);
        $this->assertSame(JobStatus::PARTIAL->value, $request->syncStatus);
        $this->assertNull($request->revision);

        // Discard the scheduled job on each interruption. Only the last retry can supply the details.
        for ($retry = 0; $retry < 2; $retry++) {
            Bus::fake();
            $details = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $user, isFirstLogin: false);
            $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $details);
            $this->assertSame($request->id, $details->employeeRequest->id);
            $this->assertSame(JobStatus::PARTIAL->value, $request->refresh()->syncStatus);
            $this->assertNull($request->revision);
        }

        $party = Party::create(Arr::except($partyData, ['documents', 'phones', 'email']));
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'start_date' => '2024-01-01',
            'is_active' => true, 'status' => 'APPROVED',
        ]);
        $api->shouldReceive('getDetails')->once()->with($uuid)->andReturn($this->requestResponse($data));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($uuid)
            ->andReturn($this->response(['employee_id' => $employee->uuid]));

        $next = $this->runJob($details, $user, isFirstLogin: false);

        $this->assertInstanceOf(CompleteSync::class, $next);
        $this->assertSame(RequestStatus::APPROVED, $request->refresh()->status);
        $this->assertSame(JobStatus::COMPLETED->value, $request->syncStatus);
        $this->assertSame(RevisionStatus::APPLIED, $request->revision->status);
        $this->assertSame($employee->id, $request->employeeId);
        $this->assertSame($party->id, $request->partyId);
        $this->assertSame(strtotime($data['updated_at']), $request->appliedAt->getTimestamp());
    }

    /**
     * A dated decision must not prevent a later sync from importing the missing request details.
     *
     * @param  RequestStatus  $status
     * @param  bool  $isSingleSync
     * @return void
     * @throws \Throwable
     */
    #[TestWith([RequestStatus::REJECTED, false], 'rejected in batch')]
    #[TestWith([RequestStatus::EXPIRED, false], 'expired in batch')]
    #[TestWith([RequestStatus::REJECTED, true], 'rejected during single sync')]
    #[TestWith([RequestStatus::EXPIRED, true], 'expired during single sync')]
    public function test_interrupted_import_recovers_details_after_a_dated_decision(
        RequestStatus $status,
        bool $isSingleSync
    ): void {
        $legalEntity = $this->legalEntity();
        $user = User::factory()->create();
        $uuid = (string) Str::uuid();
        $data = $this->requestData($legalEntity, $uuid, $this->partyData($user->email));
        $data['status'] = $status->value;
        $listItem = Arr::only($data, ['uuid', 'status', 'inserted_at']);
        $processor = app(EmployeeRequestProcessor::class);
        $processor->processBatch([['status' => 'NEW'] + $listItem], $legalEntity);
        $request = EmployeeRequest::whereUuid($uuid)->sole();
        $this->assertSame(JobStatus::PARTIAL->value, $request->syncStatus);
        $this->assertNull($request->revision);

        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getMany')->once()->andReturn($this->response([$listItem]));
        $api->shouldReceive('getDetails')->times($isSingleSync ? 2 : 1)->with($uuid)
            ->andReturn($this->requestResponse($data));
        $api->shouldNotReceive('getEmployeeIdWithMisToken');
        $this->instance(EmployeeRequestApi::class, $api);

        if ($isSingleSync) {
            session()->put(config('ehealth.api.oauth.bearer_token'), 'sync-test-token');
            $processor->syncSinglePendingRequest($request, $legalEntity);
        } else {
            $processor->processBatch([$listItem + ['updated_at' => $data['updated_at']]], $legalEntity);
        }

        $this->assertSame($status, $request->refresh()->status);
        $this->assertSame(strtotime($data['updated_at']), $request->appliedAt->getTimestamp());
        $this->assertSame(JobStatus::PARTIAL->value, $request->syncStatus);
        $this->assertNull($request->revision);

        $details = $this->runJob(new EmployeeRequestsSyncAll($legalEntity), $user, isFirstLogin: false);
        $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $details);
        $this->assertSame($request->id, $details->employeeRequest->id);
        $next = $this->runJob($details, $user, isFirstLogin: false);

        $this->assertInstanceOf(CompleteSync::class, $next);
        $this->assertSame($status, $request->refresh()->status);
        $this->assertSame(JobStatus::COMPLETED->value, $request->syncStatus);
        $this->assertSame($data['position'], $request->position);
        $this->assertSame($user->email, $request->revision->data['party']['email']);
    }

    /**
     * Recover incomplete positions before processing requests, using the scope of the original login.
     *
     * @param  bool  $paginated
     * @param  bool  $canReadDetails
     * @param  string|null  $status
     * @param  bool  $pendingRequest
     * @return void
     */
    #[TestWith([false, true, JobStatus::PARTIAL->value], 'partial employee')]
    #[TestWith([true, true, null], 'employee without status on the last page')]
    #[TestWith([true, true, JobStatus::PARTIAL->value, true], 'employee before request details')]
    #[TestWith([false, false, JobStatus::PARTIAL->value], 'request scope only')]
    #[TestWith([true, false, JobStatus::PARTIAL->value], 'request scope only on the last page')]
    public function test_regular_request_sync_recovers_pending_employee_details(
        bool $paginated,
        bool $canReadDetails,
        ?string $status,
        bool $pendingRequest = false
    ): void {
        $legalEntity = $this->legalEntity();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $this->app->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);
        Auth::shouldUse('ehealth');
        Role::findOrCreate('OWNER', 'ehealth');
        $owner = User::factory()->create();
        $owner->assignRole('OWNER');
        $this->signInForRequestSync($owner, $legalEntity);
        if ($canReadDetails) {
            app(TokenStorage::class)->storeScopes(['employee_request:read', 'employee:details']);
        }

        $worker = User::factory()->create(['party_id' => null]);
        $party = $this->partyData($worker->email);
        $position = [
            'uuid' => (string) Str::uuid(), 'employee_type' => 'ASSISTANT', 'position' => 'P1',
            'start_date' => '2024-01-01', 'status' => 'APPROVED', 'is_active' => true,
        ];
        $employee = Employee::create(['legal_entity_id' => $legalEntity->id, 'is_active' => false] + $position);
        $employee->forceFill(['sync_status' => $status])->save();

        $filters = ['edrpou' => $legalEntity->edrpou];
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('getMany')->once()->with($filters)->andReturn($this->response([], 1, $paginated ? 2 : 1));
        $api->shouldReceive('withToken')->andReturnSelf();
        if ($paginated) {
            $api->shouldReceive('getMany')->once()->with($filters, 2)->andReturn($this->response([], 2, 2));
        }
        if ($pendingRequest) {
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
                'status' => RequestStatus::APPROVED, 'sync_status' => JobStatus::PARTIAL->value,
            ]);
            $api->shouldReceive('getDetails')->once()->with($request->uuid)
                ->andReturn($this->requestResponse($this->requestData($legalEntity, $request->uuid, $party)));
            $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($request->uuid)
                ->andReturn($this->response(['employee_id' => $employee->uuid]));
        }
        $this->instance(EmployeeRequestApi::class, $api);
        $employeeApi = Mockery::mock(EmployeeApi::class);
        if ($canReadDetails) {
            $employeeApi->shouldReceive('withToken')->once()->andReturnSelf();
            $employeeApi->shouldReceive('getDetails')->once()->with($employee->uuid, null, true)
                ->andReturn($this->response([
                    'employee' => new EmployeeDetails($position), 'party' => $party,
                    'division' => null, 'documents' => [], 'phones' => [],
                ]));
        }
        $this->instance(EmployeeApi::class, $employeeApi);

        $component = new EmployeeRequestIndex();
        $component->boot();
        $component->sync(app(EmployeeRequestProcessor::class));
        if (!$paginated && !$canReadDetails) {
            Bus::assertNothingBatched();
            $this->assertSame($status, $employee->fresh()->syncStatus);

            return;
        }

        $batch = Bus::batched(fn ($batch): bool => true)->sole();
        $job = $batch->jobs->sole();
        if ($paginated) {
            $this->assertInstanceOf(EmployeeRequestsSyncAll::class, $job);
            $job = $this->runJob($job, $owner, false, $batch->options);
        }
        if ($canReadDetails) {
            $this->assertInstanceOf(EmployeeDetailsUpsert::class, $job);
            $job = $this->runJob($job, $owner, false);
            $expected = $pendingRequest ? JobStatus::PROCESSED : JobStatus::COMPLETED;
            $this->assertSame($expected->value, $employee->fresh()->syncStatus);
            $this->assertTrue($employee->fresh()->isActive);
        } else {
            $this->assertSame($status, $employee->fresh()->syncStatus);
        }
        if ($pendingRequest) {
            $this->assertInstanceOf(EmployeeRequestDetailsUpsert::class, $job);
            $this->assertNull($employee->fresh()->userId);
            $job = $this->runJob($job, $owner, false);
            $this->assertSame($worker->id, $employee->refresh()->userId);
            $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);
        }
        $this->assertInstanceOf(CompleteSync::class, $job);
    }

    /**
     * The daily batch must use the scopes of the login that supplied its token.
     *
     * @param  bool  $canReadDetails
     * @return void
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_daily_request_sync_uses_login_scopes_for_pending_employees(bool $canReadDetails): void
    {
        $event = $this->requestSyncLogin();
        $event->legalEntity->setEntityStatus(JobStatus::COMPLETED);
        if ($canReadDetails) {
            $event->scopes[] = 'employee:details';
        }
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $event->legalEntity->id,
            'employee_type' => 'ASSISTANT', 'position' => 'P1', 'status' => 'APPROVED', 'start_date' => '2024-01-01',
        ]);
        $employee->setSyncStatus(JobStatus::PARTIAL);

        new EmployeeRequestActualize()->handle($event);
        $batch = Bus::batched(fn ($batch): bool => true)->sole();
        $job = $batch->jobs->sole();
        $job->withFakeBatch(options: $batch->options);
        $next = new ReflectionMethod($job, 'getNextEntityJob')->invoke($job);

        $this->assertInstanceOf($canReadDetails ? EmployeeDetailsUpsert::class : CompleteSync::class, $next);
    }

    /**
     * Provision an account from an imported approved request and link it only after eHealth authorizes the role.
     *
     * @param  string|null  $denial
     * @return void
     */
    #[TestWith([null], 'assistant chooses their own role')]
    #[TestWith(['external'], 'eHealth denies HR on its own page without a callback')]
    #[TestWith(['authorization'], 'eHealth returns an authorization error to the callback')]
    #[TestWith(['token'], 'eHealth denies HR during token exchange')]
    public function test_first_mis_login_after_employee_and_request_sync(?string $denial): void
    {
        Mail::fake();
        $this->withoutVite();
        config(['ehealth.api.callback_prod' => true, 'ehealth.api.domain' => 'https://ehealth.example.test']);
        $legalEntity = $this->legalEntity();
        setPermissionsTeamId($legalEntity->id);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            foreach (['ASSISTANT' => 'encounter:write', 'HR' => 'employee_request:read'] as $role => $scope) {
                $permission = Permission::findOrCreate($scope, $guard);
                $permission->legalEntityTypes()->syncWithoutDetaching([$legalEntity->legalEntityTypeId]);
                Role::findOrCreate($role, $guard)->syncPermissions([$permission]);
            }
        }

        $email = Str::uuid().'@example.test';
        $party = $this->partyData($email);
        [$employee, $request] = $this->syncEmployeeBeforeFirstLogin($legalEntity, $party);
        $this->assertSame(RequestStatus::APPROVED, $request->status);
        $this->assertSame($email, $request->email);
        $this->assertSame($party['uuid'], $employee->party->uuid);
        $this->assertSame($employee->partyId, $request->partyId);
        $this->assertSame(RevisionStatus::APPLIED, $request->revision->status);
        $this->assertSame(JobStatus::COMPLETED->value, $request->syncStatus);
        $this->assertSame(JobStatus::COMPLETED->value, $employee->syncStatus);
        $this->assertSame($employee->id, $request->employeeId);
        $this->assertNull($request->userId);
        $this->assertNull($employee->userId);
        $this->assertFalse($employee->users()->exists());
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->completeFirstMisSignIn($legalEntity, $email);
        $user = User::whereEmail($email)->sole();
        $this->assertNull($user->uuid);
        $this->assertFalse($user->roles()->exists());
        $this->assertFalse($user->permissions()->exists());
        $tokens = Http::fakeSequence('ehealth.example.test/oauth/tokens');
        if ($denial !== null) {
            $this->selectFirstLoginRole($legalEntity, 'HR', 'employee_request:read');
            if ($denial === 'external') {
                // No code reaches MIS when eHealth refuses the selected role on its own page.
                Http::assertNothingSent();
            } else {
                if ($denial === 'token') {
                    $tokens->push(['error' => ['message' => 'access_denied']], 403);
                }
                $query = $denial === 'token' ? ['code' => 'denied-code'] : ['error' => 'access_denied'];
                $this->get(route('ehealth.oauth.callback', $query))->assertRedirect(route('login'))
                    ->assertSessionMissing('error')
                    ->assertSessionMissing('single_role_login')
                    ->assertSessionMissing('selected_legal_entity_uuid_for_ehealth');
                Http::assertSentCount($denial === 'token' ? 1 : 0);
            }
            $this->get(route('login'))->assertOk()
                ->assertDontSeeText(__('auth.login.error.access_denied'))
                ->assertDontSeeText('API Exception')
                ->assertDontSeeText('access_denied');
            $this->assertGuest('ehealth');
            $this->assertGuest('web');
            $this->assertFalse(app(TokenStorage::class)->hasBearerToken());
            $this->assertNull($user->fresh()->uuid);
            $this->assertFalse($user->fresh()->roles()->exists());
            $this->assertFalse($user->fresh()->permissions()->exists());
            $this->assertNull($employee->fresh()->userId);
            $this->assertNull($request->fresh()->userId);
            $this->assertFalse($employee->users()->exists());
        }

        $this->selectFirstLoginRole($legalEntity, 'ASSISTANT', 'encounter:write');
        $remoteUser = (string) Str::uuid();
        $tokens->push(['data' => [
            'value' => 'test-access-token', 'user_id' => $remoteUser, 'expires_at' => now()->addHour()->timestamp,
            'details' => ['client_id' => $legalEntity->uuid, 'refresh_token' => 'test-refresh', 'scope' => 'encounter:write'],
        ]]);
        Http::fake([
            'ehealth.example.test/oauth/user' => Http::response(['data' => [
                'id' => $remoteUser, 'email' => $email, 'is_blocked' => false,
                'inserted_at' => '2023-01-01T00:00:00Z', 'updated_at' => '2024-01-01T00:00:00Z',
            ]]),
        ]);
        $this->get(route('ehealth.oauth.callback', ['code' => 'test-code']))->assertRedirect(route('dashboard', [$legalEntity]));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['token']['scope'] === 'encounter:write');

        $this->assertAuthenticatedAs($user, 'ehealth');
        $this->assertSame($user->id, User::whereEmail($email)->sole()->id);
        $this->assertSame($remoteUser, $user->refresh()->uuid);
        $this->assertSame($employee->id, Employee::whereLegalEntityId($legalEntity->id)->sole()->id);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
        $this->assertSame($employee->partyId, $user->partyId);
        $this->assertSame($user->id, $request->fresh()->userId);
        $this->assertSame($user->id, $employee->fresh()->userId);
        $this->assertSame([$user->id], $employee->users()->get()->modelKeys());
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($user->hasRole('ASSISTANT', $guard));
            $this->assertFalse($user->hasRole('HR', $guard));
        }
        $this->assertTrue($user->can('encounter:write'));
        $this->assertFalse($user->can('employee_request:read'));
    }

    /**
     * Import the position and its request before the employee has a local account.
     *
     * @param  LegalEntity  $legalEntity
     * @param  array<string, mixed>  $party
     * @return array{Employee, EmployeeRequest}
     */
    protected function syncEmployeeBeforeFirstLogin(LegalEntity $legalEntity, array $party): array
    {
        $position = [
            'uuid' => (string) Str::uuid(), 'employee_type' => 'ASSISTANT', 'position' => 'P1',
            'status' => 'APPROVED', 'is_active' => true, 'start_date' => '2024-01-01',
        ];
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('withToken')->andReturnSelf();
        $employeeApi->shouldReceive('getMany')->once()->with(['legal_entity_id' => $legalEntity->uuid], 1, true)
            ->andReturn($this->response([$position + ['party' => $party]]));
        $employeeApi->shouldReceive('getDetails')->once()->with($position['uuid'], null, true)
            ->andReturn($this->response([
                'employee' => new EmployeeDetails($position), 'party' => $party,
                'division' => null, 'documents' => [], 'phones' => [],
            ]));
        $this->instance(EmployeeApi::class, $employeeApi);
        $uuid = (string) Str::uuid();
        $data = $this->requestData($legalEntity, $uuid, $party);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getMany')->once()->andReturn($this->response([Arr::only($data, ['uuid', 'status', 'inserted_at', 'updated_at'])]));
        $api->shouldReceive('getDetails')->once()->with($uuid)->andReturn($this->requestResponse($data));
        $api->shouldReceive('getEmployeeIdWithMisToken')->once()->with($uuid)
            ->andReturn($this->response(['employee_id' => $position['uuid']]));
        $this->instance(EmployeeRequestApi::class, $api);

        $operator = User::factory()->create();
        $job = new EmployeeRequestsSyncAll($legalEntity, nextEntity: new EmployeeSync($legalEntity, isFirstLogin: true), isFirstLogin: true);
        foreach ([EmployeeSync::class, EmployeeDetailsUpsert::class, EmployeeRequestDetailsUpsert::class, CompleteSync::class] as $next) {
            $job = $this->runJob($job, $operator);
            $this->assertInstanceOf($next, $job);
        }
        $job->withFakeBatch(options: [
            'token' => Crypt::encryptString('sync-test-token'), 'user' => $operator, 'sync_entity' => '',
        ]);
        $job->middleware();
        $job->handle();
        $legalEntity->refresh();
        $request = EmployeeRequest::whereUuid($uuid)->sole();
        $employee = Employee::whereUuid($position['uuid'])->sole();
        $employeeApi->shouldReceive('getMany')->once()->with([
            'legal_entity_id' => $legalEntity->uuid, 'tax_id' => $party['tax_id'], 'page_size' => config('ehealth.api.page_size'),
        ], 1, true)->andReturn($this->response([$position + ['party' => $party]]));

        return [$employee, $request];
    }

    /**
     * Use the delivered credentials and one-time code, then replace the temporary password.
     *
     * @param  LegalEntity  $legalEntity
     * @param  string  $email
     * @return void
     */
    protected function completeFirstMisSignIn(LegalEntity $legalEntity, string $email): void
    {
        Livewire::test(MisLogin::class)->set('isFirstLogin', true)->set('email', $email)->call('login')->assertHasNoErrors();
        $user = User::whereEmail($email)->sole();
        $credentials = Mail::sent(UserCredentialsMail::class)->sole();
        $this->assertTrue($credentials->hasTo($email));
        $form = Livewire::test(MisLogin::class)->set('email', $email)->set('password', $credentials->userPassword)
            ->call('login')->assertHasNoErrors()->assertSet('showCodeForm', true);
        $notification = Notification::sent($user, TwoFactorCodeNotification::class)->sole();
        $code = new ReflectionProperty($notification, 'code')->getValue($notification);
        $form->set('code', $code)->call('verify')->assertHasNoErrors()->assertRedirect(route('login'));
        // Livewire binds a new redirector per component, while the facade caches it across test requests.
        Redirect::clearResolvedInstance('redirect');
        $reset = Livewire::test(Login::class)->set('legalEntityUuid', $legalEntity->uuid)->call('login')
            ->assertHasNoErrors()->assertRedirectContains('/mis/reset-password/');
        $token = basename(parse_url($reset->effects['redirect'], PHP_URL_PATH));
        $password = Str::password(20);
        Livewire::test(ResetPassword::class, ['token' => $token])->set('email', $email)
            ->set('password', $password)->set('passwordConfirmation', $password)
            ->call('resetPassword')->assertHasNoErrors()->assertRedirect(route('login'));
        $this->assertFalse((bool) $user->fresh()->mustChangePassword);
    }

    /**
     * Select a role in the first login form and verify the requested eHealth scope.
     *
     * @param  LegalEntity  $legalEntity
     * @param  string  $role
     * @param  string  $scope
     * @return void
     */
    protected function selectFirstLoginRole(LegalEntity $legalEntity, string $role, string $scope): void
    {
        Redirect::clearResolvedInstance('redirect');
        $this->get(route('login'))->assertOk();
        $form = Livewire::test(Login::class)->set('legalEntityUuid', $legalEntity->uuid)
            ->call('login')->assertHasNoErrors()->assertSet('showRoleSelect', true);
        Redirect::clearResolvedInstance('redirect');
        $form->set('role', $role)->call('login')->assertHasNoErrors()->assertRedirectContains('scope='.urlencode($scope));
        $this->assertStringStartsWith(config('ehealth.api.auth_host').'?', $form->effects['redirect']);
        $this->assertFalse(session()->has('dev_login_callback'));
        $this->assertSame($role, session('single_role_login'));
        Redirect::clearResolvedInstance('redirect');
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

    /**
     * An interrupted first login can leave only account work. A changed approved request must reopen it.
     *
     * @return void
     */
    public function test_first_login_recovers_an_approved_request_without_pending_details_and_rechecks_an_email_change(): void
    {
        [$legalEntity, , $earlier, $later, $employee, $request] = $this->createEmployeeDateFixture(
            RequestStatus::APPROVED, RevisionStatus::APPLIED, JobStatus::COMPLETED->value,
        );
        Employee::whereLegalEntityId($legalEntity->id)->update(['sync_status' => JobStatus::COMPLETED->value]);
        $complete = new CompleteSync($legalEntity);
        $job = new EmployeeSync($legalEntity, nextEntity: $complete, isFirstLogin: true);
        $repository = Repository::employee();

        $this->assertSame($complete, new ReflectionMethod($job, 'getNextEntityJob')->invoke($job));
        $this->assertSame($later->id, $employee->fresh()->userId);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));

        // Keep the original model to simulate details loaded before the first transaction committed.
        $request->update(['email' => $earlier->email, 'user_id' => $earlier->id]);
        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertSame($earlier->id, $employee->fresh()->userId);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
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

    /**
     * Execute a queued job with its batch context and return the next scheduled job.
     *
     * @param  EHealthJob  $job
     * @param  User  $user
     * @param  bool  $isFirstLogin
     * @param  array<string, mixed>  $options
     * @return EHealthJob
     */
    protected function runJob(EHealthJob $job, User $user, bool $isFirstLogin = true, array $options = []): EHealthJob
    {
        // Restore models as the queue does between jobs, including jobs serialized before earlier details were saved.
        $job = unserialize(serialize($job));
        [, $batch] = $job->withFakeBatch(options: $options + [
            'token' => Crypt::encryptString('sync-test-token'), 'user' => $user,
            'sync_entity' => $isFirstLogin ? '' : EmployeeRequestsSyncAll::ENTITY,
        ]);
        $job->middleware();
        $job->handle();

        if ($batch->added !== []) {
            $this->assertCount(1, $batch->added);

            return $this->runJob($batch->added[0], $user, $isFirstLogin, $options);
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
