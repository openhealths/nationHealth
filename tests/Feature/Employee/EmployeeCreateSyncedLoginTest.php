<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\Cipher\CipherResponse;
use App\Classes\Cipher\CipherSignatureProvider;
use App\Core\BaseForm;
use App\Auth\EHealth\Services\TokenStorage;
use App\Enums\Status;
use App\Events\EHealthUserLogin;
use App\Events\EhealthUserVerified;
use App\Http\Controllers\Auth\EHealthLoginController;
use App\Listeners\eHealth\EmployeeCreate;
use App\Livewire\Auth\VerifyPersonality;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeCreateSyncedLoginTest extends TestCase
{
    use DatabaseTransactions;

    public static function positions(): iterable
    {
        yield 'remote match takes priority over the local fallback' => ['APPROVED', true, 'match'];
        yield 'approved remote match with another stopped position' => ['APPROVED', true, 'match-with-stopped'];
        yield 'linked approved position with an empty remote list' => ['APPROVED', true, 'empty'];
        yield 'linked approved position missing from a nonempty remote list' => ['APPROVED', true, 'other'];
        yield 'unlinked approved position' => ['APPROVED', false, 'empty'];
        yield 'inactive approved remote position' => ['APPROVED', true, 'match', false];
        yield 'inactive approved local position' => ['APPROVED', true, 'empty', false];
        yield 'inactive unlinked approved local position' => ['APPROVED', false, 'empty', false];
        yield 'linked stopped position with a party on the request' => ['STOPPED', true, 'empty'];
        yield 'locally stopped position in the approved remote list' => ['STOPPED', true, 'match'];
        yield 'remotely stopped position still approved locally' => ['APPROVED', true, 'stopped'];
        yield 'new local position cannot log in' => ['NEW', true, 'empty', false];
        yield 'rejected local position cannot log in' => ['REJECTED', true, 'empty', false];
        yield 'reorganized local position cannot log in as HR' => ['REORGANIZED', true, 'empty', false];
        yield 'deactivated local position cannot log in' => ['AUTODEACTIVATED', true, 'empty', false];
    }

    #[DataProvider('positions')]
    public function test_synced_login_uses_the_invited_position_among_employees_with_the_same_role(
        string $employmentStatus,
        bool $requestHasEmployee,
        string $remoteResult,
        bool $isActive = true
    ): void {
        $legalEntity = LegalEntity::factory()->ofType(LegalEntity::TYPE_OUTPATIENT)->create();
        $legalEntity->forceFill([
            'employee_sync_status' => 'COMPLETED',
            'employee_request_sync_status' => 'COMPLETED',
        ])->save();
        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'second_name' => 'Party',
            'birth_date' => '1990-01-01',
            'tax_id' => '0000000001',
        ]);
        $user = User::factory()->create(['inserted_at' => '2026-02-01 00:00:00']);
        $commonPosition = [
            'legal_entity_id' => $legalEntity->id,
            'party_id' => $party->id,
            'employee_type' => 'HR',
            'is_active' => $isActive,
            'inserted_at' => '2026-01-01 00:00:00',
            'start_date' => '2026-01-01',
        ];
        $otherEmployee = Employee::create($commonPosition + [
            'uuid' => (string) Str::uuid(), 'status' => 'APPROVED', 'position' => 'P1',
        ]);
        $invitedEmployee = Employee::create($commonPosition + [
            'uuid' => (string) Str::uuid(), 'status' => $employmentStatus, 'position' => 'P14',
        ]);
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(),
            'email' => $user->email,
            'legal_entity_id' => $legalEntity->id,
            'employee_id' => $requestHasEmployee ? $invitedEmployee->id : null,
            'party_id' => $party->id,
            'employee_type' => 'HR',
            'status' => 'APPROVED',
            'position' => 'P14',
            'start_date' => '2026-01-01',
        ]);
        $identity = [
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'second_name' => 'Party',
            'tax_id' => '0000000001',
            'birth_date' => '1990-01-01',
        ];
        $request->revision()->create([
            'status' => 'APPLIED',
            'data' => ['party' => $identity],
        ]);
        foreach (activeGuards() as $guard) {
            Role::findOrCreate('HR', $guard);
        }

        $api = Mockery::mock(EmployeeApi::class);
        if ($requestHasEmployee) {
            $remoteEmployee = $remoteResult === 'other' ? $otherEmployee : $invitedEmployee;
            $employees = $remoteResult === 'empty' ? [] : [[
                'uuid' => $remoteEmployee->uuid,
                'employee_type' => 'HR',
                'position' => $remoteEmployee->position,
                'start_date' => '2026-01-01',
                'status' => $remoteResult === 'stopped' ? 'STOPPED' : 'APPROVED',
                'is_active' => $isActive,
                'party' => $identity + ['uuid' => $party->uuid, 'about_myself' => 'Updated by eHealth'],
            ]];
            if ($remoteResult === 'match-with-stopped') {
                $employees[] = array_replace($employees[0], [
                    'uuid' => $otherEmployee->uuid,
                    'position' => $otherEmployee->position,
                    'status' => 'STOPPED',
                ]);
            }
            $response = Mockery::mock(EHealthResponse::class);
            $response->shouldReceive('validate')->once()->andReturn($employees);
            $api->shouldReceive('getMany')->once()->andReturn($response);
        } else {
            $api->shouldNotReceive('getMany');
        }
        $this->instance(EmployeeApi::class, $api);
        $this->actingAs($user, 'ehealth');
        session()->put('single_role_login', 'HR');
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        (new EmployeeCreate())->handle(new EHealthUserLogin($user, $legalEntity, $user->uuid, [], true));

        $this->assertNull($otherEmployee->fresh()->userId);
        $this->assertFalse($otherEmployee->users()->whereKey($user->id)->exists());
        $this->assertSame(
            $remoteResult === 'match-with-stopped' ? Status::STOPPED : Status::APPROVED,
            $otherEmployee->fresh()->status
        );
        setPermissionsTeamId($legalEntity->id);

        if ($employmentStatus !== 'APPROVED' || $remoteResult === 'stopped') {
            $this->assertSame(
                $remoteResult === 'stopped' ? Status::STOPPED : Status::from($employmentStatus),
                $invitedEmployee->fresh()->status
            );
            $this->assertNull($user->fresh()->partyId);
            $this->assertNull($request->fresh()->userId);
            $this->assertNull($invitedEmployee->fresh()->userId);
            $this->assertEmpty($user->fresh()->roles);

            $this->verifyIdentityWithKep($legalEntity);
            $this->assertSame(__('auth.login.error.no_active_positions'), session('error'));
            $this->assertNull($user->fresh()->partyId);
            $this->assertNull($invitedEmployee->fresh()->userId);

            return;
        }

        $this->assertSame($party->id, $user->fresh()->partyId);
        $this->assertSame($isActive, (bool) $invitedEmployee->fresh()->isActive);
        $this->assertSame($user->id, $invitedEmployee->fresh()->userId);
        $this->assertSame([$invitedEmployee->id], $user->employees()->allRelatedIds()->all());
        $this->assertSame($invitedEmployee->id, $request->fresh()->employeeId);
        $this->assertSame(
            in_array($remoteResult, ['match', 'match-with-stopped'], true) ? 'Updated by eHealth' : null,
            $party->fresh()->aboutMyself
        );
        $this->assertEqualsCanonicalizing(activeGuards(), $user->fresh()->roles->pluck('guard_name')->all());
        $this->assertSame(['HR'], $user->fresh()->getRoleNames()->unique()->values()->all());
    }

    public static function existingPositions(): iterable
    {
        yield 'party without positions or requests' => ['missing', false];
        yield 'approved position without an account link' => ['unlinked', false];
        yield 'request without identity' => ['invalid-identity', false];
        yield 'two matching approved requests' => ['ambiguous', false];
        yield 'locally stopped position' => ['stopped', false];
        yield 'remotely stopped position still approved locally' => ['remote-stopped', false];
        yield 'inactive approved position' => ['inactive', true];
        yield 'position with another role' => ['wrong-role', false];
        yield 'position in another legal entity' => ['wrong-entity', false];
        yield 'position belonging to another party' => ['wrong-party', false];
        yield 'approved position linked directly to the user' => ['direct', true];
        yield 'approved shared position with a different invitation email' => ['pivot', true];
    }

    #[DataProvider('existingPositions')]
    public function test_existing_party_requires_an_approved_position_for_the_selected_role(
        string $scenario,
        bool $allowed
    ): void {
        $legalEntity = LegalEntity::factory()->ofType(LegalEntity::TYPE_OUTPATIENT)->synced()->create();
        $legalEntity->forceFill([
            'employee_sync_status' => 'COMPLETED',
            'employee_request_sync_status' => 'COMPLETED',
        ])->save();
        $identity = [
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'second_name' => 'Party',
            'tax_id' => '0000000002',
            'birth_date' => '1990-01-01',
        ];
        $party = Party::create($identity);
        $user = User::factory()->create([
            'party_id' => $party->id,
            'inserted_at' => '2026-01-01 00:00:00',
        ]);
        setPermissionsTeamId($legalEntity->id);
        Auth::shouldUse('ehealth');
        $permission = Permission::findOrCreate('employee:read', 'ehealth');
        $role = Role::findOrCreate('HR', 'ehealth');
        $role->givePermissionTo($permission);
        $user->assignRole($role);

        $employee = null;
        if ($scenario !== 'missing') {
            $employee = Employee::create([
                'uuid' => (string) Str::uuid(),
                'legal_entity_id' => $scenario === 'wrong-entity' ? LegalEntity::factory()->create()->id : $legalEntity->id,
                'party_id' => $scenario === 'wrong-party'
                    ? Party::create(array_replace($identity, ['uuid' => (string) Str::uuid()]))->id
                    : $party->id,
                'user_id' => in_array($scenario, ['unlinked', 'invalid-identity', 'ambiguous', 'pivot'], true) ? null : $user->id,
                'employee_type' => $scenario === 'wrong-role' ? 'ADMIN' : 'HR',
                'status' => $scenario === 'stopped' ? Status::STOPPED : Status::APPROVED,
                'is_active' => $scenario !== 'inactive',
                'position' => 'P14',
                'start_date' => '2026-01-01',
                'inserted_at' => '2026-01-02 00:00:00',
            ]);

            if (!in_array($scenario, ['unlinked', 'invalid-identity', 'ambiguous', 'direct'], true)) {
                $employee->users()->attach($user->id);
            }
        }

        if ($scenario === 'pivot') {
            $otherUser = User::factory()->create(['party_id' => $party->id]);
            $employee->update(['user_id' => $otherUser->id]);
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(),
                'email' => $otherUser->email,
                'legal_entity_id' => $legalEntity->id,
                'employee_id' => $employee->id,
                'party_id' => $party->id,
                'employee_type' => 'HR',
                'status' => 'APPROVED',
                'position' => 'P14',
                'start_date' => '2026-01-01',
            ]);
            $request->revision()->create(['status' => 'APPLIED', 'data' => ['party' => $identity]]);
        }

        if (in_array($scenario, ['invalid-identity', 'ambiguous', 'remote-stopped'], true)) {
            $employees = [$employee];
            if ($scenario === 'ambiguous') {
                $secondEmployee = $employee->replicate(['uuid']);
                $secondEmployee->uuid = (string) Str::uuid();
                $secondEmployee->position = 'P15';
                $secondEmployee->save();
                $employees[] = $secondEmployee;
            }

            foreach ($employees as $candidate) {
                $request = EmployeeRequest::create([
                    'uuid' => (string) Str::uuid(),
                    'email' => $user->email,
                    'legal_entity_id' => $legalEntity->id,
                    'employee_id' => $candidate->id,
                    'party_id' => $party->id,
                    'employee_type' => 'HR',
                    'status' => 'APPROVED',
                    'position' => $candidate->position,
                    'start_date' => '2026-01-01',
                ]);
                $request->revision()->create([
                    'status' => 'APPLIED',
                    'data' => ['party' => $scenario === 'invalid-identity' ? [] : $identity],
                ]);
            }
        }

        $api = Mockery::mock(EmployeeApi::class);
        if (in_array($scenario, ['ambiguous', 'remote-stopped'], true)) {
            $employees = $scenario === 'remote-stopped'
                ? [['uuid' => $employee->uuid, 'status' => Status::STOPPED->value]]
                : [];
            $response = Mockery::mock(EHealthResponse::class);
            $response->shouldReceive('validate')->once()->andReturn($employees);
            $api->shouldReceive('getMany')->once()->andReturn($response);
        } else {
            $api->shouldNotReceive('getMany');
        }
        $this->instance(EmployeeApi::class, $api);
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, EmployeeCreate::class);
        config(['ehealth.api.callback_prod' => true, 'ehealth.api.domain' => 'https://ehealth.example.test']);
        Http::preventStrayRequests();
        Http::fake([
            'https://ehealth.example.test/oauth/tokens' => Http::response(['data' => [
                'value' => 'test-access-token',
                'user_id' => $user->uuid,
                'expires_at' => now()->addHour()->timestamp,
                'details' => [
                    'client_id' => $legalEntity->uuid,
                    'refresh_token' => 'test-refresh-token',
                    'scope' => 'employee:read',
                ],
            ]]),
            'https://ehealth.example.test/auth/logout' => Http::response([], 200),
        ]);
        session()->put('selected_legal_entity_uuid_for_ehealth', $legalEntity->uuid);
        session()->put('single_role_login', 'HR');
        session()->put('logined_guard', 'ehealth');
        session()->put('mis_2fa', ['user_id' => $user->id, 'verified_at' => now()->toIso8601String()]);

        $response = new EHealthLoginController()(Request::create('/ehealth/oauth', 'GET', ['code' => 'test-code']));

        $this->assertSame($party->id, $user->fresh()->partyId);
        if ($allowed) {
            $this->assertSame(route('dashboard', [$legalEntity]), $response->getTargetUrl());
            $this->assertAuthenticatedAs($user, 'ehealth');

            return;
        }

        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(__('auth.login.error.no_active_position_for_role', ['role' => 'HR']), session('error'));
        $this->assertGuest('ehealth');
        $this->assertGuest('web');
        $this->assertFalse(app(TokenStorage::class)->hasBearerToken());
        $this->assertNull($user->fresh()->sessionId);
        if ($scenario === 'remote-stopped') {
            $this->assertSame(Status::STOPPED, $employee->fresh()->status);
        }
    }

    public static function verificationPositions(): iterable
    {
        yield 'unlinked HR ignores inactive flag' => ['HR', false, false, true];
        yield 'already linked HR ignores inactive flag' => ['HR', false, true, true];
        yield 'OWNER still requires active flag' => ['OWNER', false, false, false];
        yield 'PHARMACY_OWNER still requires active flag' => ['PHARMACY_OWNER', false, false, false];
        yield 'active OWNER may verify' => ['OWNER', true, false, true];
        yield 'active PHARMACY_OWNER may verify' => ['PHARMACY_OWNER', true, false, true];
    }

    #[DataProvider('verificationPositions')]
    public function test_kep_verification_requires_activity_only_for_owner_positions(
        string $employeeType,
        bool $isActive,
        bool $alreadyLinked,
        bool $allowed
    ): void {
        $legalEntity = LegalEntity::factory()->ofType(LegalEntity::TYPE_OUTPATIENT)->create();
        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'second_name' => 'Party',
            'tax_id' => '0000000001',
            'birth_date' => '1990-01-01',
        ]);
        $user = User::factory()->create(['party_id' => $alreadyLinked ? $party->id : null]);
        $position = [
            'legal_entity_id' => $legalEntity->id,
            'party_id' => $party->id,
            'employee_type' => $employeeType,
            'position' => 'P14',
            'start_date' => '2026-01-01',
            'status' => 'APPROVED',
        ];
        $employee = Employee::create($position + [
            'uuid' => (string) Str::uuid(),
            'user_id' => $alreadyLinked ? $user->id : null,
            'is_active' => $isActive,
        ]);
        EmployeeRequest::create($position + ['uuid' => (string) Str::uuid(), 'email' => $user->email]);
        Event::fake([EhealthUserVerified::class]);
        $this->actingAs($user, 'ehealth');

        $this->verifyIdentityWithKep($legalEntity);

        $this->assertSame($isActive, (bool) $employee->fresh()->isActive);
        if (!$allowed) {
            $this->assertNull($user->fresh()->partyId);
            $this->assertNull($employee->fresh()->userId);
            $this->assertSame(__('auth.login.error.no_active_positions'), session('error'));
            Event::assertNotDispatched(EhealthUserVerified::class);

            return;
        }

        $this->assertSame($party->id, $user->fresh()->partyId);
        $this->assertSame($user->id, $employee->fresh()->userId);
        Event::assertDispatched(EhealthUserVerified::class);
        if (!$isActive) {
            $this->assertFalse(Employee::forUserInLegalEntity($user->fresh(), $legalEntity)->whereKey($employee->id)->exists());
        }
    }

    protected function verifyIdentityWithKep(LegalEntity $legalEntity): void
    {
        $response = Mockery::mock(CipherResponse::class);
        $response->shouldReceive('getOwnerFullName')->once()->andReturn('Employee Test Party');
        $response->shouldReceive('getTaxId')->once()->andReturn('0000000001');
        $provider = Mockery::mock(CipherSignatureProvider::class);
        $provider->shouldReceive('getPersonalData')->once()->with('test-ca', 'test-key', 'test-password')->andReturn($response);
        $this->instance(CipherSignatureProvider::class, $provider);
        session()->put('selected_legal_entity_uuid', $legalEntity->uuid);

        $component = new VerifyPersonality();
        $component->form = new BaseForm($component, 'form');
        $component->form->knedp = 'test-ca';
        $component->login('test-key', 'test-password');
    }
}
