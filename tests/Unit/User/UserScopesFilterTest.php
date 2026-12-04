<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use App\Models\User;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UserScopesFilterTest extends TestCase
{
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
        $user->shouldReceive('getPermissionsViaRoles')->andReturn(collect([
            (object) ['name' => 'party_verification:details', 'guard_name' => 'ehealth'],
            (object) ['name' => 'party_verification:write', 'guard_name' => 'ehealth'],
            (object) ['name' => 'employee:deactivate', 'guard_name' => 'ehealth'],
        ]));

        $scopes = $user->getScopes();

        $this->assertSame(
            'party_verification:details party_verification:write employee:deactivate',
            $scopes
        );
    }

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
        $user->shouldReceive('getPermissionsViaRoles')->andReturn(collect([
            (object) ['name' => 'employee:read', 'guard_name' => 'ehealth'],
        ]));

        $this->assertSame('employee:read', $user->getScopes());
    }

    #[Test]
    public function get_scopes_excludes_permissions_from_excluded_guards(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getAllPermissions')->andReturn(collect([
            (object) ['name' => 'employee:read'],
            (object) ['name' => 'employee_request:approve'],
        ]));
        $user->shouldReceive('getPermissionsViaRoles')->andReturn(collect([
            (object) ['name' => 'employee:read', 'guard_name' => 'ehealth'],
            (object) ['name' => 'employee_request:approve', 'guard_name' => 'api'],
        ]));

        $this->assertSame('employee:read', $user->getScopes());
    }

    #[Test]
    public function get_scopes_keeps_the_legal_entity_type_filter(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getAllPermissions')->andReturn(collect([
            (object) ['name' => 'employee:read'],
        ]));
        $user->shouldReceive('getPermissionsViaRoles')->andReturn(collect([
            (object) ['name' => 'employee:read', 'guard_name' => 'ehealth'],
            (object) ['name' => 'employee_request:approve', 'guard_name' => 'ehealth'],
        ]));

        $this->assertSame('employee:read', $user->getScopes());
    }
}
