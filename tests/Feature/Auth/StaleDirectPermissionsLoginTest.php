<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\User\Role;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Role as ModelsRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaleDirectPermissionsLoginTest extends TestCase
{
    use DatabaseTransactions;

    public function test_requested_scopes_exclude_stale_direct_permissions_and_login_replaces_them(): void
    {
        Auth::shouldUse('ehealth');
        $legalEntity = LegalEntity::factory()->ofType(LegalEntity::TYPE_PRIMARY_CARE)->create();
        setPermissionsTeamId($legalEntity->id);

        // Roles and permissions are created here so the test does not depend on what the installed schema contains
        $roleScopes = ['employee:read', 'employee:write'];
        $staleScope = 'employee_request:approve';
        foreach ([...$roleScopes, $staleScope] as $scope) {
            Permission::findOrCreate($scope, 'ehealth')->legalEntityTypes()
                ->syncWithoutDetaching([$legalEntity->legal_entity_type_id]);
        }
        ModelsRole::findOrCreate(Role::DOCTOR->value, 'ehealth')->syncPermissions($roleScopes);

        $user = User::factory()->create();
        $user->assignRole(Role::DOCTOR->value);
        // Direct permissions left over from a previous login, before the scope was removed from the role
        $user->syncPermissions($roleScopes);
        DB::table('model_has_permissions')->insert([
            'permission_id' => Permission::whereName($staleScope)->whereGuardName('ehealth')->value('id'),
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
            'legal_entity_id' => $legalEntity->id,
        ]);
        $user->unsetRelation('permissions');
        $user = $user->fresh();
        $this->assertContains($staleScope, $user->getDirectPermissions()->pluck('name')->all());

        $requested = explode(' ', $user->getScopes());
        $this->assertNotContains($staleScope, $requested);
        $this->assertEqualsCanonicalizing($roleScopes, $requested);

        // What EHealthLoginController does with the scopes granted by the token
        $user->syncPermissions($requested);

        $this->assertEqualsCanonicalizing(
            $roleScopes,
            $user->fresh()->getDirectPermissions()->pluck('name')->all()
        );
    }
}
