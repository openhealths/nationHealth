<?php

declare(strict_types=1);

namespace Tests;

use App\Enums\User\Role;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\GrantsMedicalEventAbilities;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
    use GrantsMedicalEventAbilities;

    /**
     * User working in the legal entity with the role, in the context the application sets for the legal entity's
     * pages, logged in with the role: the user holds the role's scopes as the eHealth login gives them. Fails when the
     * role is not assigned, so a denied case can't pass only because the role is missing.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Role  $role
     * @return User
     */
    protected function userWithRole(LegalEntity $legalEntity, Role $role): User
    {
        $this->app->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);

        $user = User::factory()->create();
        $user->assignRole($role);
        $user->syncPermissions(config('ehealth.roles.' . $role->value));

        $this->assertTrue($user->hasRole($role->value), "Role $role->value is not assigned");

        return $user;
    }
}
