<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\Role as RoleModel;
use App\Models\User;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Access to personal data editing and to a request for another position (TV 3.23).
 */
class EmployeePersonalDataAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected LegalEntity $legalEntity;
    protected Party $party;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = $this->legalEntity();
        $this->instance('legalEntity', $this->legalEntity);
        $this->party = $this->party();
    }

    public static function roles(): array
    {
        return [
            'owner' => [Role::OWNER, true],
            'hr' => [Role::HR, true],
            'admin' => [Role::ADMIN, true],
            'doctor' => [Role::DOCTOR, false],
            'receptionist' => [Role::RECEPTIONIST, false],
        ];
    }

    #[Test]
    #[DataProvider('roles')]
    public function only_the_personnel_roles_edit_personal_data(Role $role, bool $allowed): void
    {
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST);
        $response = Gate::forUser($this->employeeUser($role))->inspect('updatePersonalData', $this->party);

        $this->assertSame($allowed, $response->allowed());
        $this->assertSame($allowed ? null : 404, $response->status());
    }

    #[Test]
    public function a_person_of_another_legal_entity_is_not_found(): void
    {
        Gate::define('employee_request:write', fn (): bool => true);
        $this->employee($this->party, $this->legalEntity(), Role::RECEPTIONIST);
        $gate = Gate::forUser($this->employeeUser(Role::HR));

        $this->assertSame(404, $gate->inspect('updatePersonalData', $this->party)->status());
        $this->assertSame(404, $gate->inspect('addPosition', [EmployeeRequest::class, $this->party])->status());
    }

    #[Test]
    public function a_person_without_an_approved_position_cannot_be_edited(): void
    {
        Gate::define('employee_request:write', fn (): bool => true);
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST, Status::DISMISSED);
        $gate = Gate::forUser($this->employeeUser(Role::HR));
        $response = $gate->inspect('updatePersonalData', $this->party);

        $this->assertTrue($response->denied());
        $this->assertSame(__('employees.policy.not_approved_no_edit'), $response->message());
        $this->assertTrue($gate->allows('addPosition', [EmployeeRequest::class, $this->party]));
    }

    #[Test]
    public function the_current_owner_is_edited_only_with_the_legal_entity(): void
    {
        $this->employee($this->party, $this->legalEntity, Role::OWNER);
        $response = Gate::forUser($this->employeeUser(Role::HR))->inspect('updatePersonalData', $this->party);

        $this->assertSame(__('employees.policy.owner_personal_data'), $response->message());
    }

    #[Test]
    public function a_doctor_cannot_request_another_position(): void
    {
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST);
        $gate = Gate::forUser($this->employeeUser(Role::DOCTOR));

        $this->assertTrue($gate->denies('addPosition', [EmployeeRequest::class, $this->party]));
    }

    public static function loginRoles(): array
    {
        return [
            'doctor login' => [Role::DOCTOR, false],
            'login with a role that is not assigned' => [Role::HR, false],
            'owner login' => [Role::OWNER, true],
            'combined login' => [null, true],
        ];
    }

    #[Test]
    #[DataProvider('loginRoles')]
    public function the_login_role_limits_the_personnel_access_of_a_doctor_and_owner(?Role $loginRole, bool $allowed): void
    {
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST);
        $user = $this->employeeUser(Role::DOCTOR);
        $user->employees()->attach($this->employee($user->party, $this->legalEntity, Role::OWNER, userId: $user->id)->id);
        setPermissionsTeamId($this->legalEntity->id);
        foreach ([Role::DOCTOR, Role::OWNER] as $role) {
            $user->assignRole(RoleModel::findOrCreate($role->value, Auth::getDefaultDriver()));
        }
        $this->assertTrue($user->hasRole([Role::OWNER->value]));
        session()->put('single_role_login', $loginRole?->value);
        $gate = Gate::forUser($user);

        $this->assertSame($allowed, $user->hasElevatedEmployeeRole());
        $this->assertSame($allowed, $gate->allows('addPosition', [EmployeeRequest::class, $this->party]));
        $this->assertSame($allowed, $gate->allows('updatePersonalData', $this->party));
        $this->assertSame($allowed, $gate->allows('viewAnyVerification', Party::class));
        $this->assertSame($allowed, $gate->allows('viewVerification', $this->party));
        $this->assertSame($allowed, $gate->allows('updateVerification', [Party::class, $this->party]));
    }

    #[Test]
    public function both_pages_are_guarded_by_the_policies(): void
    {
        $routes = Route::getRoutes();

        $this->assertContains(
            Authorize::using('addPosition', EmployeeRequest::class, 'party'),
            array_map($this->middlewareName(...), $routes->getByName('employee-request.position-add')->gatherMiddleware())
        );
        $this->assertContains(
            Authorize::using('updatePersonalData', 'party'),
            array_map($this->middlewareName(...), $routes->getByName('party.edit')->gatherMiddleware())
        );
    }

    protected function middlewareName(string $middleware): string
    {
        return Str::startsWith($middleware, 'can:') ? Authorize::class . Str::after($middleware, 'can') : $middleware;
    }

    protected function employeeUser(Role $role): User
    {
        $party = $this->party();
        $user = User::create([
            'email' => Str::uuid() . '@example.test', 'password' => bcrypt('test'), 'party_id' => $party->id,
        ]);
        $user->employees()->attach($this->employee($party, $this->legalEntity, $role, userId: $user->id)->id);

        return $user;
    }

    protected function legalEntity(): LegalEntity
    {
        return LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'status' => 'ACTIVE',
            'legal_entity_type_id' => LegalEntityType::firstOrCreate(['name' => 'PRIMARY_CARE'])->id,
        ]);
    }

    protected function party(): Party
    {
        return Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Олена', 'last_name' => 'Коваль',
            'birth_date' => '1990-01-01', 'gender' => 'FEMALE',
        ]);
    }

    protected function employee(
        Party $party,
        LegalEntity $legalEntity,
        Role $role,
        Status $status = Status::APPROVED,
        ?int $userId = null
    ): Employee {
        return Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => $role, 'position' => 'P1', 'status' => $status, 'start_date' => '2024-01-01',
            'is_active' => $status === Status::APPROVED, 'user_id' => $userId,
        ]);
    }
}
