<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RequestStatus;
use App\Enums\Status;
use App\Events\EHealthUserLogin;
use App\Http\Controllers\Auth\EHealthLoginController;
use App\Listeners\eHealth\EmployeeCreate;
use App\Livewire\Employee\EmployeePositionAdd;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PartyRepository;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class EmployeeRequestApprovedLoginTest extends TestCase
{
    use DatabaseTransactions;

    public static function scenarios(): iterable
    {
        foreach (['existing-user', 'new-user-same-party', 'new-user-new-party'] as $scenario) {
            foreach (['single', 'batch'] as $syncMode) {
                foreach ([true, false] as $isActive) {
                    yield "$scenario / $syncMode / " . ($isActive ? 'active' : 'inactive') => [$scenario, $syncMode, $isActive];
                }
            }
        }
    }

    #[DataProvider('scenarios')]
    public function test_confirmed_invitation_login(string $scenario, string $syncMode, bool $isActive): void
    {
        $this->assertSame('testing', DB::connection()->getDatabaseName());
        Mail::fake();
        Http::preventStrayRequests();
        config(['ehealth.api.callback_prod' => true, 'ehealth.api.domain' => 'https://ehealth.example.test']);
        $entity = LegalEntity::factory()->ofType(LegalEntity::TYPE_OUTPATIENT)->synced()->create();
        $entity->forceFill(['employee_sync_status' => 'COMPLETED', 'employee_request_sync_status' => 'COMPLETED'])->save();
        $this->app->instance('legalEntity', $entity);
        Auth::shouldUse('ehealth');
        setPermissionsTeamId($entity->id);
        foreach (activeGuards() as $guard) {
            foreach (['HR', 'ADMIN'] as $role) {
                Role::findOrCreate($role, $guard);
            }
        }
        Role::findOrCreate('HR', 'ehealth')->givePermissionTo(Permission::findOrCreate('employee:read', 'ehealth'));

        $identity = ['first_name' => 'New', 'last_name' => 'Employee', 'second_name' => 'Test',
            'birth_date' => '1990-01-01', 'tax_id' => '9000000001', 'gender' => 'MALE', 'no_tax_id' => false];
        $party = $scenario === 'new-user-new-party' ? null : Party::create(['uuid' => (string) Str::uuid()] + $identity);
        $oldUser = $party ? User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2026-01-01 00:00:00']) : null;
        $oldEmployee = $oldUser ? Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'legal_entity_uuid' => $entity->uuid,
            'party_id' => $party->id, 'user_id' => $oldUser->id, 'employee_type' => 'ADMIN', 'position' => 'P1',
            'start_date' => '2026-01-01', 'inserted_at' => '2026-01-02 00:00:00', 'status' => 'APPROVED', 'is_active' => true,
        ]) : null;
        if ($oldEmployee) {
            $oldEmployee->users()->attach($oldUser->id);
            $oldUser->assignRole('ADMIN');
        }
        $email = $scenario === 'existing-user' ? $oldUser->email : 'new-' . Str::random(10) . '@example.test';
        $employeeCount = Employee::count();
        $request = Repository::employee()->createEmployeeRequestDraft([
            'email' => $email, 'party_id' => $party?->id, 'employee_type' => 'HR',
            'position' => 'P14', 'start_date' => '2026-03-01',
        ], $entity);
        $request->revision()->create(['status' => 'PENDING', 'data' => [
            'employee_request_data' => ['employee_type' => 'HR', 'position' => 'P14', 'start_date' => '2026-03-01'],
            'party' => $identity + ['email' => $email], 'documents' => [], 'phones' => [],
        ]]);
        $component = new EmployeePositionAdd();
        (new ReflectionMethod($component, 'updateLocalRecords'))->invoke($component, $request, [
            'id' => (string) Str::uuid(), 'ehealth_response' => ['data' => ['inserted_at' => '2026-03-01T00:00:00Z']],
        ], $entity);
        (new ReflectionMethod($component, 'createLocalUserForEmployeeRequest'))->invoke($component, $request);
        $user = User::findOrFail($request->fresh()->userId);
        $this->assertSame($employeeCount, Employee::count(), 'Signing a request must not create an employee before acceptance.');
        $this->assertSame('NEW', $request->fresh()->status->value);
        $this->assertSame('SENT', $request->fresh()->revision->status->value);
        if ($scenario === 'existing-user') {
            $this->assertSame($oldUser->id, $user->id);
        } else {
            $this->assertNull($user->uuid);
            $this->assertNull($user->partyId);
        }

        $remoteEmployee = [
            'uuid' => (string) Str::uuid(), 'employee_type' => 'HR', 'position' => 'P14',
            'start_date' => '2026-03-01', 'status' => 'APPROVED', 'is_active' => $isActive,
            'party' => ['uuid' => $party?->uuid ?? (string) Str::uuid()] + $identity,
        ];
        $employeeResponse = Mockery::mock(EHealthResponse::class);
        $employeeResponse->shouldReceive('validate')->once()->andReturn([$remoteEmployee]);
        $employeeApi = Mockery::mock(EmployeeApi::class);
        $employeeApi->shouldReceive('getMany')->once()->andReturn($employeeResponse);
        $this->instance(EmployeeApi::class, $employeeApi);

        session()->put(config('ehealth.api.oauth.bearer_token'), 'manager-test-token');
        $approvedRequest = [
            'uuid' => $request->uuid, 'status' => 'APPROVED', 'updated_at' => '2026-03-02T00:00:00Z',
        ];
        if ($syncMode === 'batch') {
            app(EmployeeRequestProcessor::class)->processBatch([$approvedRequest], $entity);
        } else {
            $requestResponse = Mockery::mock(EHealthResponse::class);
            $requestResponse->shouldReceive('validate')->once()->andReturn($approvedRequest);
            $requestApi = Mockery::mock(EmployeeRequestApi::class)->makePartial();
            $requestApi->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($requestResponse);
            $this->instance(EmployeeRequestApi::class, $requestApi);
            $outcome = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request->fresh(), $entity);
            $this->assertSame('approved', $outcome['outcome']);
        }
        $employee = Employee::whereUuid($remoteEmployee['uuid'])->firstOrFail();
        $this->assertSame(Status::APPROVED, $employee->status);
        $this->assertSame('APPROVED', $request->fresh()->status->value);
        $this->assertSame($isActive, (bool) $employee->isActive);

        $user->refresh();
        $remoteUserUuid = $user->uuid ?? (string) Str::uuid();
        $oauthUser = ['id' => $remoteUserUuid, 'email' => $email, 'is_blocked' => false,
            'inserted_at' => '2026-02-01T00:00:00Z', 'updated_at' => '2026-02-01T00:00:00Z'];
        Http::fake([
            'https://ehealth.example.test/oauth/tokens' => Http::response(['data' => [
                'value' => 'test-access-token', 'user_id' => $remoteUserUuid, 'expires_at' => now()->addHour()->timestamp,
                'details' => ['client_id' => $entity->uuid, 'refresh_token' => 'test-refresh-token', 'scope' => 'employee:read'],
            ]]),
            'https://ehealth.example.test/oauth/user' => Http::response(['data' => $oauthUser]),
            'https://ehealth.example.test/auth/logout' => Http::response([], 200),
        ]);
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, EmployeeCreate::class);
        $partyRepo = Mockery::mock(PartyRepository::class)->makePartial();
        $partyRepo->shouldReceive('syncUserEmployeesAndRoles')->once()->passthru();
        $this->instance(PartyRepository::class, $partyRepo);
        session()->put('selected_legal_entity_uuid_for_ehealth', $entity->uuid);
        session()->put('single_role_login', 'HR');
        session()->put('logined_guard', 'ehealth');
        session()->put('mis_2fa', ['user_id' => $user->id, 'verified_at' => now()->toIso8601String()]);
        $response = (new EHealthLoginController())(Request::create('/ehealth/oauth', 'GET', ['code' => 'test-code']));
        $employee = Employee::whereUuid($remoteEmployee['uuid'])->firstOrFail();
        $this->assertSame($employee->partyId, $user->fresh()->partyId);
        $this->assertSame($user->id, $employee->userId);
        $this->assertTrue($employee->users()->whereKey($user->id)->exists());
        if ($party) {
            $this->assertSame($party->id, $employee->partyId);
        }
        $this->assertSame($isActive, (bool) $employee->isActive);
        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertAuthenticatedAs($user->fresh(), 'ehealth');
        $this->assertTrue($user->fresh()->hasRole('HR'));
        if ($oldUser && $scenario === 'existing-user') {
            $this->assertTrue($user->fresh()->hasRole('ADMIN'));
            $this->assertTrue($oldEmployee->fresh()->users()->whereKey($oldUser->id)->exists());
        }
    }

    public static function existingActivity(): iterable
    {
        yield 'activate from eHealth data' => [false, true, true];
        yield 'deactivate from eHealth data' => [true, false, false];
        yield 'keep active when the flag is absent' => [true, null, true];
        yield 'keep inactive when the flag is absent' => [false, null, false];
    }

    #[DataProvider('existingActivity')]
    public function test_approved_edit_updates_activity_only_when_ehealth_provides_it(
        bool $initialActivity,
        ?bool $remoteActivity,
        bool $expectedActivity,
    ): void {
        $entity = LegalEntity::factory()->ofType(LegalEntity::TYPE_OUTPATIENT)->create();
        $identity = [
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Existing',
            'last_name' => 'Employee',
            'birth_date' => '1990-01-01',
            'tax_id' => '9000000002',
        ];
        $party = Party::create($identity);
        $position = ['employee_type' => 'HR', 'position' => 'P14', 'start_date' => '2026-03-01'];
        $employee = Employee::create($position + [
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $entity->id,
            'party_id' => $party->id,
            'status' => Status::APPROVED,
            'is_active' => $initialActivity,
        ]);
        $request = Repository::employee()->createEmployeeRequestDraft($position + [
            'uuid' => (string) Str::uuid(), 'party_id' => $party->id,
        ], $entity, $employee);
        $request->revision()->create(['status' => 'SENT', 'data' => [
            'employee_request_data' => $position,
            'party' => $identity,
        ]]);

        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldNotReceive('getMany');
        $this->instance(EmployeeApi::class, $api);
        $payload = ['employee_id' => $employee->uuid, 'status' => 'APPROVED'];
        if ($remoteActivity !== null) {
            $payload['is_active'] = $remoteActivity;
        }

        app(EmployeeRequestProcessor::class)->applyApprovedRequest($request, $payload);

        $this->assertSame($expectedActivity, (bool) $employee->fresh()->isActive);
        $this->assertSame(Status::APPROVED, $employee->fresh()->status);
        $this->assertSame(RequestStatus::APPROVED, $request->fresh()->status);
    }
}
