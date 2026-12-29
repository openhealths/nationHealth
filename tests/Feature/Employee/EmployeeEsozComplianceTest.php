<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RequestStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Events\EHealthUserLogin;
use App\Events\EntitySyncFinished;
use App\Jobs\CompleteSync;
use App\Jobs\EmployeeDetailsUpsert;
use App\Jobs\EmployeeRequestsSyncAll;
use App\Jobs\EmployeeSync;
use App\Listeners\eHealth\EmployeeRequestActualize;
use App\Livewire\Employee\EmployeeIndex;
use App\Livewire\EmployeeRequest\EmployeeRequestIndex;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\User;
use App\Notifications\SyncNotification;
use Dom\HTMLDocument;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ConfiguresBroadcasting;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

class EmployeeEsozComplianceTest extends TestCase
{
    use ConfiguresBroadcasting;
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->fakeEmployeeDictionaries();
    }

    public static function deniedDeactivations(): array
    {
        return [
            'another legal entity' => [true, Status::APPROVED, true],
            'new employee' => [false, Status::NEW, true],
            'stopped employee' => [false, Status::STOPPED, true],
        ];
    }

    #[DataProvider('deniedDeactivations')]
    public function test_denied_deactivation_has_no_api_or_database_side_effects(bool $foreign, Status $status, bool $canDeactivate): void
    {
        [$legalEntity, $employee] = $this->fixture($foreign, $status, $canDeactivate);
        $this->assertTrue(Gate::allows('viewAny', Employee::class));
        $this->assertTrue(Gate::denies('deactivate', $employee));
        $before = $employee->fresh()->getRawOriginal();
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldNotReceive('deactivate');
        $this->instance(EmployeeApi::class, $api);

        $component = Livewire::test(EmployeeIndex::class, ['legalEntity' => $legalEntity])
            ->assertStatus(200)
            ->call('showModalDeactivate', $employee->id)
            ->assertSet('showDeactivateModal', false)
            ->assertSee(__('employees.policy.deactivate_denied'))
            ->assertNotDispatched('flashMessage');
        $this->assertFalse(Session::has('error'));
        $component->call('$refresh')->assertDontSee(__('employees.policy.deactivate_denied'))
            ->set('deactivation.status', Status::ENTERED_IN_ERROR->value)
            ->call('deactivate')
            ->assertStatus(200)
            ->assertNotDispatched('flashMessage')
            ->assertNoRedirect();

        $this->assertSame($before, $employee->fresh()->getRawOriginal());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('deactivation.employeeId', $employee->id);
    }

    public static function allowedDeactivations(): array
    {
        return [
            'stopped' => [Status::STOPPED, '2024-02-29', 'STOPPED'],
            'entered in error' => [Status::ENTERED_IN_ERROR, null, 'ENTERED IN ERROR'],
        ];
    }

    #[DataProvider('allowedDeactivations')]
    public function test_authorized_deactivation_preserves_the_expected_payload(
        Status $status,
        ?string $endDate,
        string $remoteStatus
    ): void {
        [$legalEntity, $employee] = $this->fixture();
        $this->assertTrue(Gate::allows('deactivate', $employee));
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(['employee' => new EmployeeDetails([
            'uuid' => $employee->uuid, 'status' => $remoteStatus, 'position' => 'P8', 'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-01', 'end_date' => $endDate, 'is_active' => false,
        ])]);
        $api = Mockery::mock(EmployeeApi::class);
        $payload = ['status' => $status->value] + ($endDate === null ? [] : ['end_date' => $endDate]);
        $api->shouldReceive('deactivate')->once()->with($employee->uuid, $payload)->andReturn($response);
        $this->instance(EmployeeApi::class, $api);

        Livewire::test(EmployeeIndex::class, ['legalEntity' => $legalEntity])
            ->call('showModalDeactivate', $employee->id)
            ->assertSet('showDeactivateModal', true)
            ->set('deactivation.status', $status->value)
            ->set('deactivation.endDate', '2024-02-29')
            ->call('deactivate')
            ->assertStatus(200)
            ->assertSet('showDeactivateModal', false);

        $employee->refresh();
        $this->assertSame($status, $employee->status);
        $this->assertSame($endDate, $employee->getRawOriginal('end_date'));
        $this->assertFalse($employee->isActive);
    }

    public function test_employee_list_displays_the_record_identifier_and_employment_dates(): void
    {
        [$legalEntity, $employee] = $this->fixture(status: Status::STOPPED);
        $employee->update(['end_date' => '2024-02-29']);

        $component = Livewire::test(EmployeeIndex::class, ['legalEntity' => $legalEntity])
            ->set('status', [Status::STOPPED->value])
            ->assertStatus(200);
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$component->html());
        $cells = new \DOMXPath($document);
        $text = implode(' ', array_map(
            static fn (\DOMNode $node): string => $node->textContent,
            iterator_to_array($cells->query('//tbody/tr/td'))
        ));

        $this->assertStringContainsString($employee->uuid, $text);
        $this->assertStringContainsString($employee->startDate, $text);
        $this->assertStringContainsString($employee->endDate, $text);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_daily_request_sync_keeps_the_list_locked_until_the_final_job_stops(bool $failed): void
    {
        [$legalEntity, $employee] = $this->fixture();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $employee->setSyncStatus(JobStatus::COMPLETED);
        $user = auth()->user();
        $user->givePermissionToParent(Permission::findOrCreate('employee_request:read', 'web'));
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
        $this->configureBroadcasting();
        Queue::fake();
        Notification::fake();
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([]);
        $response->shouldReceive('isNotLast')->once()->andReturnFalse();
        $api = $this->mock(EmployeeRequestApi::class);
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getMany')->once()->andReturn($response);

        (new EmployeeRequestActualize())->handle(new EHealthUserLogin($user, $legalEntity, $employee->uuid, []));
        $list = Livewire::test(EmployeeRequestIndex::class, compact('legalEntity'))
            ->assertSeeHtml('data-sync-entities="employee_request_"');
        $worker = Queue::pushed(EmployeeRequestsSyncAll::class)->sole();
        $worker->middleware();
        $worker->handle();
        $list->call('checkSyncStatus')->assertSet('syncStatus', JobStatus::PROCESSING->value);
        Queue::assertNotPushed(BroadcastEvent::class);

        $final = Queue::pushed(CompleteSync::class)->sole();
        if ($failed) {
            $final->failed(new \RuntimeException('Finalizer failed'));
        } else {
            $final->middleware();
            $final->handle();
        }

        $list->call('checkSyncStatus')->assertDontSeeHtml('checkSyncStatus')
            ->assertSet('syncStatus', $failed ? JobStatus::FAILED->value : JobStatus::COMPLETED->value);
        $this->assertFalse($list->instance()->isSync());
        $this->assertSame($failed, $list->instance()->isSyncResumable());
        $this->assertSame(JobStatus::COMPLETED->value, $legalEntity->fresh()->getEntityStatus());
        $this->assertSame(LegalEntity::ENTITY_EMPLOYEE_REQUEST, Queue::pushed(BroadcastEvent::class)->sole()->event->entity);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_employee_sync_button_unlocks_after_the_final_worker_without_repeating_the_import(bool $broadcasting): void
    {
        [$legalEntity, $employee] = $this->fixture();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DIVISION);
        $employee->setSyncStatus(JobStatus::COMPLETED);
        if ($broadcasting) {
            $this->configureBroadcasting();
        }
        Queue::fake();
        Notification::fake();
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([]);
        $response->shouldReceive('isNotLast')->once()->andReturnFalse();
        $this->mock(EmployeeApi::class)->shouldReceive('getMany')->once()->andReturn($response);

        $page = Livewire::test(EmployeeIndex::class, compact('legalEntity'))
            ->call('sync')->assertSet('syncStatus', JobStatus::PROCESSING->value);
        $this->assertSyncButtonDisabled($page->html(), true);
        if ($broadcasting) {
            $page->assertSeeHtml('data-sync-entities="employee_"')->assertSeeHtml('wire:poll.30s="checkSyncStatus"');
        } else {
            $page->assertDontSeeHtml('data-sync-entities')->assertDontSeeHtml('wire:poll')->assertSeeHtml('wire:click="checkSyncStatus"');
        }
        $page->call('checkSyncStatus');
        $this->assertSyncButtonDisabled($page->html(), true);
        Queue::assertNotPushed(BroadcastEvent::class);

        $worker = Queue::pushed(CompleteSync::class)->sole();
        $worker->legalEntity = $legalEntity->fresh();
        $worker->middleware();
        $worker->handle();
        Notification::assertSentTo(auth()->user(), SyncNotification::class, static function (SyncNotification $notification): bool {
            return $notification->toArray(auth()->user())['action'] === 'completed';
        });
        Queue::assertPushedTimes(BroadcastEvent::class, $broadcasting ? 1 : 0);
        if ($broadcasting) {
            $event = Queue::pushed(BroadcastEvent::class)->sole()->event;
            $this->assertInstanceOf(EntitySyncFinished::class, $event);
            $this->assertSame('private-sync.' . $legalEntity->id, $event->broadcastOn()->name);
            $this->assertSame(['entity' => LegalEntity::ENTITY_EMPLOYEE], get_object_vars($event));
        }
        $page->call('checkSyncStatus')->assertSet('syncStatus', JobStatus::COMPLETED->value)
            ->assertDontSeeHtml('checkSyncStatus')->assertNoRedirect();
        $this->assertSyncButtonDisabled($page->html(), false);
    }

    public function test_finishing_the_list_batch_keeps_sync_locked_until_the_employee_details_worker_stops(): void
    {
        [$legalEntity, $employee] = $this->fixture();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DIVISION);
        $employee->setSyncStatus(JobStatus::PARTIAL);
        $this->configureBroadcasting();
        Queue::fake();
        Notification::fake();
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->twice()->andReturn([]);
        $response->shouldReceive('isNotLast')->twice()->andReturn(true, false);
        $response->shouldReceive('json')->with('data')->andReturn([]);
        $api = $this->mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->twice()->andReturn($response);
        $api->shouldReceive('withToken')->once()->with('test-token')->andReturnSelf();

        $page = Livewire::test(EmployeeIndex::class, compact('legalEntity'))->call('sync');
        $list = Queue::pushed(EmployeeSync::class)->sole();
        $list->middleware();
        $list->handle();
        $page->call('checkSyncStatus')->assertSet('syncStatus', JobStatus::PROCESSING->value);
        $this->assertSyncButtonDisabled($page->html(), true);
        Queue::assertNotPushed(BroadcastEvent::class);

        $details = Queue::pushed(EmployeeDetailsUpsert::class)->sole();
        $details->legalEntity = $legalEntity->fresh();
        $details->failed(new \RuntimeException('Employee details unavailable'));
        Queue::assertPushedTimes(BroadcastEvent::class, 1);
        $page->call('checkSyncStatus')->assertSee(__('forms.sync_retry'))->assertDontSeeHtml('checkSyncStatus');
        $this->assertSyncButtonDisabled($page->html(), false);
    }

    #[TestWith([JobStatus::FAILED])]
    #[TestWith([JobStatus::PAUSED])]
    public function test_employee_sync_retry_waits_for_dependencies(JobStatus $status): void
    {
        [$legalEntity] = $this->fixture();
        $legalEntity->setEntityStatus(JobStatus::COMPLETED);
        $legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_DIVISION);
        $legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE);
        $this->configureBroadcasting();
        Queue::fake();
        $page = Livewire::test(EmployeeIndex::class, compact('legalEntity'));
        $worker = $legalEntity->fresh();
        $worker->setEntityStatus($status, LegalEntity::ENTITY_EMPLOYEE);
        $page->call('checkSyncStatus')->assertSeeHtml('data-sync-entities="division_"');
        $this->assertSyncButtonDisabled($page->html(), true);

        $worker->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DIVISION);
        $page->call('checkSyncStatus')->assertSee(__('forms.sync_retry'))->assertDontSeeHtml('checkSyncStatus');
        $this->assertSyncButtonDisabled($page->html(), false);
        Queue::assertPushedTimes(BroadcastEvent::class, 2);
    }

    public static function singleSyncStatuses(): array
    {
        return [
            'dismissed' => ['STOPPED', Status::STOPPED],
            'automatic deactivation' => ['AUTODEACTIVATED', Status::AUTODEACTIVATED],
            'entered in error' => ['ENTERED IN ERROR', Status::ENTERED_IN_ERROR],
            'another position' => ['STOPPED', null, false],
            'invalid employee status' => ['DRAFT', null],
            'dismissed while waiting for details' => ['APPROVED', null, true, true],
        ];
    }

    #[DataProvider('singleSyncStatuses')]
    public function test_sync_one_saves_only_the_selected_positions_status(
        string $remote,
        ?Status $syncedStatus,
        bool $matchingUuid = true,
        bool $dismissDuringRequest = false,
    ): void {
        [, $employee] = $this->fixture();
        auth()->user()->update(['party_id' => $employee->partyId]);
        $employee->update(['employee_type' => 'RECEPTIONIST']);
        $other = $employee->replicate()->fill(['uuid' => (string) Str::uuid()]);
        $other->save();
        session([config('ehealth.api.oauth.bearer_token') => 'test-token']);
        config(['ehealth.api.domain' => 'https://ehealth.example.test']);
        $details = [
            'id' => $matchingUuid ? $employee->uuid : $other->uuid, 'status' => $remote, 'is_active' => true,
            'employee_type' => 'RECEPTIONIST', 'position' => 'P1', 'start_date' => '2024-01-01',
            'party' => [
                'id' => $employee->party->uuid, 'first_name' => 'Іван', 'last_name' => 'Тестовий',
                'no_tax_id' => false, 'tax_id' => '1234567890', 'birth_date' => '1990-01-01',
                'declaration_count' => 0, 'declaration_limit' => 0, 'verification_status' => 'VERIFIED',
                'phones' => [['type' => 'MOBILE', 'number' => '+380501234567']],
                'documents' => [['type' => 'PASSPORT', 'number' => 'AB123456']],
            ],
        ];
        $api = new EmployeeApi(app(Factory::class));
        $api->preventStrayRequests()->stub([function (Request $request) use ($employee, $details, $dismissDuringRequest) {
            $this->assertSame('/api/employees/'.$employee->uuid, parse_url($request->url(), PHP_URL_PATH));
            if ($dismissDuringRequest) {
                $employee->update(['status' => Status::STOPPED]);
            }

            return Http::response(['data' => $details]);
        }]);
        $this->instance(EmployeeApi::class, $api);

        $index = new EmployeeIndex();
        $index->syncOne($employee->id);

        $this->assertSame($syncedStatus ?? ($dismissDuringRequest ? Status::STOPPED : Status::APPROVED), $employee->fresh()->status);
        $this->assertSame(Status::APPROVED, $other->fresh()->status);
        $this->assertSame($syncedStatus !== null, $index->refreshTrigger === 1);
    }

    public function test_sync_one_closes_pending_requests_before_the_fresh_details(): void
    {
        [$legalEntity, $employee] = $this->fixture();
        auth()->user()->update(['party_id' => $employee->partyId]);
        $employee->update(['employee_type' => 'RECEPTIONIST']);
        session([config('ehealth.api.oauth.bearer_token') => 'test-token']);
        config(['ehealth.api.domain' => 'https://ehealth.example.test']);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'employee_id' => $employee->id,
            'party_id' => $employee->partyId, 'status' => RequestStatus::NEW, 'employee_type' => 'RECEPTIONIST',
            'position' => 'P1', 'start_date' => '2024-01-01',
        ]);

        $calls = [];
        $requestApi = new EmployeeRequestApi(app(Factory::class));
        $requestApi->preventStrayRequests()->stub([function () use (&$calls, $request) {
            $calls[] = 'pending request';

            return Http::response(['data' => [[
                'id' => $request->uuid, 'status' => 'APPROVED', 'inserted_at' => '2024-01-01T10:00:00.000Z',
                'edrpou' => '12345678', 'legal_entity_name' => 'Заклад', 'first_name' => 'Іван', 'last_name' => 'Тестовий',
            ]]]);
        }]);
        $this->instance(EmployeeRequestApi::class, $requestApi);

        $api = new EmployeeApi(app(Factory::class));
        $api->preventStrayRequests()->stub([function () use (&$calls, $employee) {
            $calls[] = 'details';

            return Http::response(['data' => [
                'id' => $employee->uuid, 'status' => 'DISMISSED', 'is_active' => false, 'end_date' => '2025-02-01',
                'employee_type' => 'RECEPTIONIST', 'position' => 'P1', 'start_date' => '2024-01-01',
                'party' => [
                    'id' => $employee->party->uuid, 'first_name' => 'Іван', 'last_name' => 'Тестовий',
                    'no_tax_id' => false, 'tax_id' => '1234567890', 'birth_date' => '1990-01-01',
                    'verification_status' => 'VERIFIED',
                ],
            ]]);
        }]);
        $this->instance(EmployeeApi::class, $api);

        (new EmployeeIndex())->syncOne($employee->id);

        $this->assertSame(['pending request', 'details'], $calls);
        $this->assertSame(RequestStatus::APPROVED, $request->fresh()->status);
        $employee->refresh();
        $this->assertSame(Status::DISMISSED, $employee->status);
        $this->assertFalse($employee->isActive);
        $this->assertSame('2025-02-01', $employee->getRawOriginal('end_date'));
    }

    private function assertSyncButtonDisabled(string $html, bool $disabled): void
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $button = $document->querySelector('button[wire\\:click="sync"]');
        $this->assertSame($disabled, $button?->hasAttribute('disabled'));
    }

    /** @return array{LegalEntity, Employee} */
    private function fixture(bool $foreign = false, Status $status = Status::APPROVED, bool $canDeactivate = true): array
    {
        $type = LegalEntityType::firstOrCreate(['name' => 'PRIMARY_CARE']);
        $legalEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id, 'is_active' => true]);
        $targetEntity = $foreign
            ? LegalEntity::create(['uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id])
            : $legalEntity;
        $this->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);
        Permission::findOrCreate('employee:read', 'web');
        Permission::findOrCreate('employee:deactivate', 'web');
        $user = User::forceCreate(['email' => Str::uuid().'@example.test', 'password' => bcrypt('test')]);
        $user->givePermissionToParent($canDeactivate ? ['employee:read', 'employee:deactivate'] : ['employee:read']);
        session(['single_role_login' => true]);
        $this->actingAs($user);
        $party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Іван', 'last_name' => 'Тестовий',
            'birth_date' => '1990-01-01', 'gender' => 'MALE',
        ]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'employee_type' => 'DOCTOR', 'position' => 'P8',
            'start_date' => '2024-01-01', 'status' => $status->value, 'is_active' => true,
            'legal_entity_id' => $targetEntity->id, 'party_id' => $party->id,
        ]);

        return [$legalEntity, $employee];
    }
}
