<?php

declare(strict_types=1);

namespace Tests\Feature\Declaration;

use App\Auth\EHealth\Services\TokenStorage;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Livewire\Declaration\DeclarationIndex;
use App\Models\Declaration;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class DeclarationSyncTokenScopesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        Bus::fake();
        config([
            'cache.default' => 'array',
            'permission.cache.store' => 'array',
            'pagination.per_page' => 10,
        ]);
        Cache::put(BasicDictionary::KEY, [
            ['name' => 'POSITION', 'values' => [['code' => 'P1', 'description' => 'Лікар']]],
            ['name' => 'DECLARATION_STATUSES', 'values' => [['code' => 'ACTIVE', 'description' => 'Активна']]],
        ]);
        Cache::put(BasicDictionary::KEY . ':fresh', true);
    }

    /**
     * An owner can sync declarations while person:read awaits a new token with the doctor scope.
     *
     * @return void
     */
    public function test_owner_can_sync_without_person_read_and_doctor_role_added_after_login_does_not_grant_it(): void
    {
        Auth::shouldUse('ehealth');
        $legalEntity = LegalEntity::factory()->ofType(LegalEntity::TYPE_PRIMARY_CARE)->create([
            'sync_status' => JobStatus::COMPLETED->value,
            'division_sync_status' => JobStatus::COMPLETED->value,
            'hcs_sync_status' => JobStatus::COMPLETED->value,
            'employee_sync_status' => JobStatus::COMPLETED->value,
        ]);
        $this->instance('legalEntity', $legalEntity);
        setPermissionsTeamId($legalEntity->id);
        $party = Party::factory()->create();
        $user = User::factory()->create(['party_id' => $party->id]);
        $user->assignRole(Role::OWNER);
        $user->syncPermissions(config('ehealth.roles.OWNER'));
        $this->actingAs($user, 'ehealth');
        session()->forget('single_role_login');
        $storage = app(TokenStorage::class);
        $storage->storeScopesFromUserPermissions($user);
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'owner-token']);

        Employee::factory()->create([
            'legal_entity_id' => $legalEntity->id,
            'division_id' => null,
            'party_id' => $party->id,
            'user_id' => $user->id,
        ]);
        $user->assignRole(Role::DOCTOR);
        $user = $user->fresh();
        $this->actingAs($user, 'ehealth');

        $this->assertTrue($user->hasRole(Role::DOCTOR->value, 'ehealth'));
        $nextScopes = explode(' ', $user->getScopes());
        $this->assertContains('person:read', $nextScopes);
        $this->assertFalse($user->hasDirectPermission('person:read'));
        $this->assertNotContains('person:read', $storage->getTokenScopes());
        $this->assertFalse($user->can('person:read'));
        $this->assertTrue($user->can('viewAny', Declaration::class));
        // The synchronization does not need person:read, only the patient data part of it is skipped without the scope.
        $this->assertTrue($user->can('sync', Declaration::class));

        Livewire::test(DeclarationIndex::class, ['legalEntity' => $legalEntity])
            ->assertSee('wire:click="sync"', false);
        Http::assertNothingSent();

        // A new login grants the scopes of both roles; adding a local role alone cannot do this.
        $user->syncPermissions($nextScopes);
        $this->assertTrue($user->hasDirectPermission('person:read'));
        $this->assertFalse($user->can('person:read'));

        $storage->storeScopesFromUserPermissions($user);

        $this->assertContains('person:read', $storage->getTokenScopes());
        $this->assertTrue($user->can('person:read'));
    }
}
