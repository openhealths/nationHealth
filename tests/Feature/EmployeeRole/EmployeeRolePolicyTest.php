<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Enums\User\Role;
use App\Models\EmployeeRole;
use App\Models\LegalEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Who may view, create, deactivate and synchronize the employee roles of the legal entity.
 *
 * Viewing, creating and deactivating are given only to the owner, the HR specialist and the administrator, although
 * more roles hold the scopes. Synchronizing stores the roles, so it needs the read and the write scope. The expected
 * roles are written out here instead of being read from the configuration, so an accidental change of the role scopes
 * fails this test.
 */
class EmployeeRolePolicyTest extends TestCase
{
    use RefreshInstalledDatabase;

    /**
     * Roles allowed to manage employee roles.
     *
     * @return array
     */
    public static function managingRoles(): array
    {
        return [
            'owner' => [Role::OWNER],
            'hr' => [Role::HR],
            'admin' => [Role::ADMIN],
        ];
    }

    /**
     * Roles that hold the read scope but are not allowed to manage employee roles, each in a legal entity type that
     * holds it. The pharmacy owner holds the write scope as well.
     *
     * @return array
     */
    public static function rolesDeniedToManage(): array
    {
        return [
            'pharmacy owner' => [LegalEntity::TYPE_PHARMACY, Role::PHARMACY_OWNER],
            'doctor' => [LegalEntity::TYPE_PRIMARY_CARE, Role::DOCTOR],
            'specialist' => [LegalEntity::TYPE_OUTPATIENT, Role::SPECIALIST],
            'assistant' => [LegalEntity::TYPE_PRIMARY_CARE, Role::ASSISTANT],
            'laborant' => [LegalEntity::TYPE_PRIMARY_CARE, Role::LABORANT],
            'receptionist' => [LegalEntity::TYPE_PRIMARY_CARE, Role::RECEPTIONIST],
            'med coordinator' => [LegalEntity::TYPE_OUTPATIENT, Role::MED_COORDINATOR],
            'pharmacist' => [LegalEntity::TYPE_PHARMACY, Role::PHARMACIST],
            'reorganization owner' => [LegalEntity::TYPE_PRIMARY_CARE, Role::REORGANIZATION_OWNER],
        ];
    }

    /**
     * The role may view, create and deactivate the employee roles of its legal entity.
     *
     * @param  Role  $role
     * @return void
     */
    #[DataProvider('managingRoles')]
    public function test_role_can_view_create_and_deactivate_employee_roles(Role $role): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $employeeRole = EmployeeRole::factory()->ofLegalEntity($legalEntity)->create();
        $user = $this->userWithRole($legalEntity, $role);

        $this->assertTrue($user->can('viewAny', EmployeeRole::class));
        $this->assertTrue($user->can('view', $employeeRole));
        $this->assertTrue($user->can('create', EmployeeRole::class));
        $this->assertTrue($user->can('deactivate', $employeeRole));
    }

    /**
     * The role holds the read scope, but may not view, create or deactivate the employee roles.
     *
     * @param  string  $legalEntityType
     * @param  Role  $role
     * @return void
     */
    #[DataProvider('rolesDeniedToManage')]
    public function test_role_with_read_scope_cannot_view_create_or_deactivate_employee_roles(string $legalEntityType, Role $role): void
    {
        $legalEntity = LegalEntity::factory()->ofType($legalEntityType)->create();
        $employeeRole = EmployeeRole::factory()->ofLegalEntity($legalEntity)->create();
        $user = $this->userWithRole($legalEntity, $role);
        $this->assertTrue($user->can('employee_role:read'), "Role $role->value doesn't hold the read scope");

        $this->assertFalse($user->can('viewAny', EmployeeRole::class));
        $this->assertFalse($user->can('view', $employeeRole));
        $this->assertFalse($user->can('create', EmployeeRole::class));
        $this->assertFalse($user->can('deactivate', $employeeRole));
    }

    /**
     * A role of another legal entity can't be viewed, deactivated or synchronized.
     *
     * @return void
     */
    public function test_employee_role_of_another_legal_entity_is_not_available(): void
    {
        $employeeRole = EmployeeRole::factory()->create();
        $user = $this->userWithRole(LegalEntity::factory()->create(), Role::OWNER);

        $this->assertFalse($user->can('view', $employeeRole));
        $this->assertFalse($user->can('deactivate', $employeeRole));
        $this->assertFalse($user->can('sync', $employeeRole));
    }

    /**
     * A role deactivated already can't be deactivated again.
     *
     * @return void
     */
    public function test_inactive_employee_role_cannot_be_deactivated(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $employeeRole = EmployeeRole::factory()->ofLegalEntity($legalEntity)->create(['status' => Status::INACTIVE]);
        $user = $this->userWithRole($legalEntity, Role::OWNER);

        $this->assertFalse($user->can('deactivate', $employeeRole));
    }

    /**
     * A suspended legal entity still creates and deactivates employee roles.
     *
     * @return void
     */
    public function test_suspended_legal_entity_can_create_and_deactivate_employee_roles(): void
    {
        $legalEntity = LegalEntity::factory()->create(['status' => 'SUSPENDED']);
        $employeeRole = EmployeeRole::factory()->ofLegalEntity($legalEntity)->create();
        $user = $this->userWithRole($legalEntity, Role::OWNER);

        $this->assertTrue($user->can('create', EmployeeRole::class));
        $this->assertTrue($user->can('deactivate', $employeeRole));
    }

    /**
     * A closed legal entity neither creates nor deactivates employee roles, even for a role that holds the scope.
     *
     * @return void
     */
    public function test_closed_legal_entity_cannot_create_or_deactivate_employee_roles(): void
    {
        $legalEntity = LegalEntity::factory()->create(['status' => 'CLOSED']);
        $employeeRole = EmployeeRole::factory()->ofLegalEntity($legalEntity)->create();
        $user = $this->userWithRole($legalEntity, Role::OWNER);

        $this->assertFalse($user->can('create', EmployeeRole::class));
        $this->assertFalse($user->can('deactivate', $employeeRole));
    }

    /**
     * A role with the read scope only can't synchronize, since synchronizing writes the roles to the database.
     *
     * @return void
     */
    public function test_role_without_write_scope_cannot_sync_employee_roles(): void
    {
        $user = $this->userWithRole(LegalEntity::factory()->create(), Role::DOCTOR);
        $this->assertTrue($user->can('employee_role:read'));
        $this->assertFalse($user->can('employee_role:write'));

        $this->assertFalse($user->can('sync', EmployeeRole::class));
    }
}
