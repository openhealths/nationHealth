<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UserScopesFilterTest extends TestCase
{
    #[Test]
    public function get_scopes_returns_unique_permission_names(): void
    {
        config(['permission.teams' => false]);

        $user = new User();
        $roles = (new Role())->newCollection([
            $this->roleWithPermissions('web', ['party_verification:details', 'party_verification:write', 'employee:deactivate']),
            $this->roleWithPermissions('ehealth', ['employee:deactivate']),
        ]);
        $user->setRelation('roles', $roles);

        $scopes = $user->getScopes();

        $this->assertSame(
            'party_verification:details party_verification:write employee:deactivate',
            $scopes
        );
    }

    #[Test]
    public function get_scopes_excludes_stale_direct_permissions(): void
    {
        config(['permission.teams' => false]);

        $user = new User();
        $user->setRelation('roles', (new Role())->newCollection([$this->roleWithPermissions('ehealth', ['employee:read'])]));
        $user->setRelation('permissions', (new Permission())->newCollection([
            new Permission(['name' => 'employee_request:approve', 'guard_name' => 'ehealth']),
        ]));

        $this->assertSame('employee:read', $user->getScopes());
    }

    #[Test]
    public function get_scopes_excludes_permissions_that_belong_to_a_different_guard_than_the_role(): void
    {
        config(['permission.teams' => false]);

        $role = $this->roleWithPermissions('ehealth', ['employee:read']);
        $role->permissions->push(new Permission(['name' => 'employee_request:approve', 'guard_name' => 'web']));
        $user = new User();
        $user->setRelation('roles', (new Role())->newCollection([$role]));

        $this->assertSame('employee:read', $user->getScopes());
    }

    protected function roleWithPermissions(string $guard, array $scopes): Role
    {
        $role = new Role(['guard_name' => $guard]);
        $role->setRelation('permissions', (new Permission())->newCollection(array_map(
            fn (string $scope) => new Permission(['name' => $scope, 'guard_name' => $guard]),
            $scopes
        )));

        return $role;
    }
}
