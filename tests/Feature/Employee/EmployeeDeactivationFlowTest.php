<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Status;
use App\Enums\User\LogoutReason;
use App\Enums\User\Role;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Livewire\Actions\Logout;
use App\Livewire\Employee\EmployeeIndex;
use App\Livewire\Employee\EmployeeShow;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role as ModelsRole;
use App\Models\User;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

/**
 * Deactivation shared by the employee list and the employee card (TV 3.23.4).
 */
class EmployeeDeactivationFlowTest extends TestCase
{
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockBasicDictionaries();
    }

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

    #[Test]
    public function card_shows_translated_error_and_keeps_status_when_ehealth_rejects_deactivation(): void
    {
        [$legalEntity, $sessionUser, $employee] = $this->scenario(sameParty: false);
        $this->mockDeactivateFailure(409, 'Employee is already dismissed');
        $this->mockLogout(null);

        $this->card($sessionUser, $legalEntity, $employee)
            ->call('showModalDeactivate', $employee->id)
            ->call('deactivate')
            ->assertOk()
            ->assertSet('showDeactivateModal', false)
            ->assertNoRedirect()
            ->assertSee(Str::before(__('employees.requestError'), ':error'));

        $this->assertSame(Status::APPROVED, $employee->fresh()->status);
    }

    /**
     * @return void
     */
    #[Test]
    public function card_logs_out_when_ehealth_rejects_the_revoked_token(): void
    {
        [$legalEntity, $sessionUser, $employee] = $this->scenario(sameParty: false);
        $this->mockDeactivateFailure(401, 'Invalid access token');
        $this->mockLogout(LogoutReason::INVALID_ACCESS_TOKEN);

        $this->card($sessionUser, $legalEntity, $employee)
            ->call('showModalDeactivate', $employee->id)
            ->call('deactivate')
            ->assertSet('showDeactivateModal', false);

        $this->assertSame(Status::APPROVED, $employee->fresh()->status);
    }

    #[Test]
    public function card_revokes_role_of_another_party_and_returns_to_the_list(): void
    {
        [$legalEntity, $sessionUser, $employee, $employeeUser] = $this->scenario(sameParty: false);
        $this->assignRole($employeeUser, $legalEntity, Role::RECEPTIONIST->value);
        DB::table('employee_users')->insert(['employee_id' => $employee->id, 'user_id' => $employeeUser->id]);
        $this->mockDeactivateSuccess($employee);
        $this->mockLogout(null);

        $this->card($sessionUser, $legalEntity, $employee)
            ->call('showModalDeactivate', $employee->id)
            ->call('deactivate')
            ->assertRedirect(route('employee.index', [$legalEntity]));

        setPermissionsTeamId($legalEntity->id);
        $this->assertSame(Status::STOPPED, $employee->fresh()->status);
        $this->assertFalse($employeeUser->fresh()->hasRole(Role::RECEPTIONIST->value));
        $this->assertSame(0, DB::table('employee_users')->where('employee_id', $employee->id)->count());
        $this->assertSame(__('employees.dismissalSuccess'), session('success'));
    }

    /**
     * @return void
     */
    #[Test]
    public function card_logs_out_after_deactivating_a_position_of_the_session_party(): void
    {
        [$legalEntity, $sessionUser, $employee] = $this->scenario(sameParty: true);
        $this->mockDeactivateSuccess($employee);
        $this->mockLogout(LogoutReason::EMPLOYEE_DISMISSED);

        $this->card($sessionUser, $legalEntity, $employee)
            ->call('showModalDeactivate', $employee->id)
            ->call('deactivate')
            ->assertSet('showDeactivateModal', false);

        $this->assertSame(Status::STOPPED, $employee->fresh()->status);
    }

    #[Test]
    public function list_keeps_direct_scopes_granted_by_the_remaining_roles(): void
    {
        [$legalEntity, $sessionUser, $employee, $employeeUser] = $this->scenario(sameParty: false);
        setPermissionsTeamId($legalEntity->id);

        foreach (['web', 'ehealth'] as $guard) {
            Permission::findOrCreate('employee:read', $guard);
            Permission::findOrCreate('receptionist:write', $guard);
            ModelsRole::findOrCreate(Role::HR->value, $guard)->givePermissionTo('employee:read');
            ModelsRole::findOrCreate(Role::RECEPTIONIST->value, $guard)->givePermissionTo('receptionist:write');
        }

        $this->assignRole($employeeUser, $legalEntity, Role::HR->value);
        $this->assignRole($employeeUser, $legalEntity, Role::RECEPTIONIST->value);
        $this->giveDirectPermissions($employeeUser, $legalEntity, ['employee:read', 'receptionist:write']);
        DB::table('employee_users')->insert(['employee_id' => $employee->id, 'user_id' => $employeeUser->id]);
        $this->mockDeactivateSuccess($employee);
        $this->mockLogout(null);

        Livewire::actingAs($sessionUser, 'ehealth')
            ->test(EmployeeIndex::class, ['legalEntity' => $legalEntity])
            ->call('showModalDeactivate', $employee->id)
            ->call('deactivate')
            ->assertSee(__('employees.dismissalSuccess'));

        setPermissionsTeamId($legalEntity->id);
        $directPermissions = $employeeUser->fresh()->getDirectPermissions()->pluck('name')->all();
        $this->assertContains('employee:read', $directPermissions);
        $this->assertNotContains('receptionist:write', $directPermissions);
    }

    #[Test]
    public function list_dialog_uses_the_date_input_format_and_rejects_a_future_end_date_without_ehealth_call(): void
    {
        [$legalEntity, $sessionUser, $employee] = $this->scenario(sameParty: false);
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldNotReceive('deactivate');
        $this->instance(EmployeeApi::class, $api);

        Livewire::actingAs($sessionUser, 'ehealth')
            ->test(EmployeeIndex::class, ['legalEntity' => $legalEntity])
            ->call('showModalDeactivate', $employee->id)
            ->assertSet('deactivation.endDate', now('Europe/Kyiv')->format(config('app.date_format')))
            ->assertSet('deactivation.startDate', '2020-01-01')
            ->set('deactivation.endDate', now('Europe/Kyiv')->addDay()->format(config('app.date_format')))
            ->call('deactivate')
            ->assertHasErrors(['deactivation.endDate'])
            ->assertSet('showDeactivateModal', true)
            ->assertSee(__('employees.deactivation_end_date_in_future'));

        $this->assertSame(Status::APPROVED, $employee->fresh()->status);
    }

    #[Test]
    public function owner_position_cannot_be_deactivated(): void
    {
        [, $sessionUser, $employee] = $this->scenario(sameParty: false);
        $employee->update(['employee_type' => Role::OWNER->value]);

        $this->actingAs($sessionUser, 'ehealth');

        $this->assertTrue(Gate::denies('deactivate', $employee->fresh()));
        $this->assertSame(
            __('employees.policy.deactivate_owner_denied'),
            Gate::inspect('deactivate', $employee->fresh())->message()
        );
    }

    /**
     * @return \Livewire\Features\SupportTesting\Testable
     */
    private function card(User $sessionUser, LegalEntity $legalEntity, Employee $employee)
    {
        return Livewire::actingAs($sessionUser, 'ehealth')
            ->test(EmployeeShow::class, ['legalEntity' => $legalEntity, 'employee' => $employee]);
    }

    /**
     * Legal entity, session ADMIN user, APPROVED RECEPTIONIST employee and the employee's own user.
     *
     * @return array{0: LegalEntity, 1: User, 2: Employee, 3: User}
     */
    private function scenario(bool $sameParty): array
    {
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $legalEntity);

        $sessionParty = $this->party('Session');
        $employeeParty = $sameParty ? $sessionParty : $this->party('Other');
        $sessionUser = $this->user($sessionParty);
        $employeeUser = $sameParty ? $sessionUser : $this->user($employeeParty);

        $this->assignRole($sessionUser, $legalEntity, Role::ADMIN->value);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_type' => Role::RECEPTIONIST->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'P10',
            'start_date' => '2020-01-01',
            'user_id' => $employeeUser->id,
            'party_id' => $employeeParty->id,
        ]);

        Auth::shouldUse('ehealth');

        return [$legalEntity, $sessionUser, $employee, $employeeUser];
    }

    private function party(string $firstName): Party
    {
        return Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => $firstName,
            'last_name' => 'Петренко',
            'tax_id' => (string) random_int(1000000000, 9999999999),
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
        ]);
    }

    private function user(Party $party): User
    {
        return User::forceCreate([
            'email' => 'deactivation-flow-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'party_id' => $party->id,
            'uuid' => (string) Str::uuid(),
            'email_verified_at' => now(),
        ]);
    }

    private function assignRole(User $user, LegalEntity $legalEntity, string $roleName): void
    {
        setPermissionsTeamId($legalEntity->id);

        foreach (activeGuards() as $guard) {
            ModelsRole::findOrCreate($roleName, $guard);
            $user->assignRole(ModelsRole::findByName($roleName, $guard));
        }

        $user->unsetRelation('roles');
    }

    /**
     * @param  list<string>  $names
     */
    private function giveDirectPermissions(User $user, LegalEntity $legalEntity, array $names): void
    {
        foreach ($names as $name) {
            DB::table('model_has_permissions')->insert([
                'permission_id' => Permission::findByName($name, 'ehealth')->id,
                'model_type' => User::class,
                'model_id' => $user->id,
                'legal_entity_id' => $legalEntity->id,
            ]);
        }
    }

    private function mockDeactivateSuccess(Employee $employee): void
    {
        $api = Mockery::mock(EmployeeApi::class);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(['employee' => new EmployeeDetails([
            'uuid' => $employee->uuid, 'status' => Status::STOPPED->value, 'position' => $employee->position,
            'employee_type' => $employee->employeeType, 'start_date' => toIsoDate($employee->startDate),
            'end_date' => now()->toDateString(), 'is_active' => true,
        ])]);
        $api->shouldReceive('deactivate')->once()->andReturn($response);
        $this->instance(EmployeeApi::class, $api);
    }

    private function mockDeactivateFailure(int $status, string $message): void
    {
        $response = new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['type' => 'request_conflict', 'message' => $message],
        ])));

        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('deactivate')->once()->andThrow(new EHealthResponseException($response));
        $this->instance(EmployeeApi::class, $api);
    }

    /**
     * @param  LogoutReason|null  $reason
     * @return void
     */
    protected function mockLogout(?LogoutReason $reason): void
    {
        $logout = Mockery::mock(Logout::class);

        if ($reason === null) {
            $logout->shouldNotReceive('__invoke');
        } else {
            $logout->shouldReceive('__invoke')->once()->with(true, $reason)->andReturn(redirect()->route('mis.login'));
        }

        $this->instance(Logout::class, $logout);
    }
}
