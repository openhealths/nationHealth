<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UserScopesFilterTest extends TestCase
{
    /**
     * Return each effective permission name only once.
     *
     * @return void
     */
    #[Test]
    public function get_scopes_returns_unique_permission_names(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getAllPermissions')->andReturn(collect([
            (object) ['name' => 'party_verification:details'],
            (object) ['name' => 'party_verification:write'],
            (object) ['name' => 'employee:deactivate'],
            (object) ['name' => 'employee:deactivate'],
        ]));
        $this->setRolePermissions($user, [
            'ehealth' => [
                ['name' => 'party_verification:details', 'guard_name' => 'ehealth'],
                ['name' => 'party_verification:write', 'guard_name' => 'ehealth'],
                ['name' => 'employee:deactivate', 'guard_name' => 'ehealth'],
            ],
        ]);

        $scopes = $user->getScopes();

        $this->assertSame(
            'party_verification:details party_verification:write employee:deactivate',
            $scopes
        );
    }

    /**
     * Exclude direct permissions that are no longer supported by an assigned role.
     *
     * @return void
     */
    #[Test]
    public function get_scopes_excludes_stale_direct_permissions(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getAllPermissions')->andReturn(collect([
            (object) ['name' => 'employee:read'],
            (object) ['name' => 'declaration_request:approve'],
            (object) ['name' => 'employee_request:approve'],
            (object) ['name' => 'employee_request:reject'],
        ]));
        $this->setRolePermissions($user, [
            'ehealth' => [['name' => 'employee:read', 'guard_name' => 'ehealth']],
        ]);

        $this->assertSame('employee:read', $user->getScopes());
    }

    /**
     * Exclude scopes when either the assigned role or its permission uses an excluded guard.
     *
     * @param  string  $roleGuard
     * @param  string  $permissionGuard
     * @return void
     */
    #[Test]
    #[TestWith(['api', 'api'], 'excluded role and permission')]
    #[TestWith(['api', 'ehealth'], 'excluded role with an active permission')]
    #[TestWith(['ehealth', 'api'], 'active role with an excluded permission')]
    public function get_scopes_excludes_permissions_from_excluded_guards(string $roleGuard, string $permissionGuard): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getAllPermissions')->andReturn(collect([
            (object) ['name' => 'employee:read'],
            (object) ['name' => 'employee_request:approve'],
        ]));
        $permissionsByRoleGuard = ['ehealth' => [['name' => 'employee:read', 'guard_name' => 'ehealth']]];
        $permissionsByRoleGuard[$roleGuard][] = ['name' => 'employee_request:approve', 'guard_name' => $permissionGuard];
        $this->setRolePermissions($user, $permissionsByRoleGuard);

        $this->assertSame('employee:read', $user->getScopes());
    }

    /**
     * Keep only permissions that are available for the legal entity type.
     *
     * @return void
     */
    #[Test]
    public function get_scopes_keeps_the_legal_entity_type_filter(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getAllPermissions')->andReturn(collect([
            (object) ['name' => 'employee:read'],
        ]));
        $this->setRolePermissions($user, [
            'ehealth' => [
                ['name' => 'employee:read', 'guard_name' => 'ehealth'],
                ['name' => 'employee_request:approve', 'guard_name' => 'ehealth'],
            ],
        ]);

        $this->assertSame('employee:read', $user->getScopes());
    }

    /**
     * Create one role per guard while keeping each permission's own guard.
     *
     * @param  User  $user
     * @param  array<string, list<array{name: string, guard_name: string}>>  $permissionsByRoleGuard
     * @return void
     */
    protected function setRolePermissions(User $user, array $permissionsByRoleGuard): void
    {
        $roles = new Collection();
        foreach ($permissionsByRoleGuard as $guard => $permissions) {
            $role = new Role(['guard_name' => $guard]);
            $role->setRelation('permissions', new Collection(array_map(
                fn (array $permission): Permission => new Permission($permission),
                $permissions,
            )));
            $roles->push($role);
        }
        $user->setRelation('roles', $roles);
    }
}
