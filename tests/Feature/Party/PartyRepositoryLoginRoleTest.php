<?php

declare(strict_types=1);

namespace Tests\Feature\Party;

use App\Enums\Status;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role as ModelsRole;
use App\Models\User;
use App\Repositories\PartyRepository;
use App\Repositories\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PartyRepositoryLoginRoleTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('ownerLoginScenarios')]
    public function test_owner_login_uses_the_owner_employee(string $entityStatus, string $employeeStatus, string $loginRole): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture($entityStatus, $employeeStatus, Role::OWNER->value);
        session()->put('single_role_login', $loginRole);

        new PartyRepository()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($user->fresh()->hasRole($loginRole, $guard));
        }
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    public static function ownerLoginScenarios(): array
    {
        return [
            'local status not synchronized yet' => [Status::ACTIVE->value, Status::APPROVED->value, Role::REORGANIZATION_OWNER->value],
            'reorganized entity and employee' => [Status::REORGANIZED->value, Status::REORGANIZED->value, Role::REORGANIZATION_OWNER->value],
            'reorganized entity with approved owner' => [Status::REORGANIZED->value, Status::APPROVED->value, Role::REORGANIZATION_OWNER->value],
            'ordinary owner login' => [Status::ACTIVE->value, Status::APPROVED->value, Role::OWNER->value],
        ];
    }

    /**
     * Verify that party sync revokes owner roles when the only position becomes inactive.
     *
     * @return void
     */
    public function test_party_sync_revokes_owner_roles_when_the_only_position_is_inactive(): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::OWNER->value);
        session()->put('single_role_login', Role::OWNER->value);

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole(Role::OWNER->value, $guard));
            $this->assertTrue($user->fresh()->hasRole(Role::REORGANIZATION_OWNER->value, $guard));
        }

        $employee->update(['is_active' => false]);
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        foreach (activeGuards() as $guard) {
            $this->assertFalse($user->fresh()->hasRole(Role::OWNER->value, $guard));
            $this->assertFalse($user->fresh()->hasRole(Role::REORGANIZATION_OWNER->value, $guard));
        }
    }

    /**
     * Verify that ending an HR position only withdraws access it alone supported in this legal entity.
     *
     * @param  array<string, mixed>  $changes
     * @param  string|null  $remainingType
     * @return void
     */
    #[TestWith([['is_active' => false], null], 'last HR becomes inactive')]
    #[TestWith([['is_active' => false], 'DOCTOR'], 'doctor retains shared permissions')]
    #[TestWith([['is_active' => false], 'HR'], 'another HR remains active')]
    #[TestWith([['status' => 'DISMISSED', 'is_active' => false], null], 'dismissed HR')]
    #[TestWith([['status' => 'DISMISSED'], null], 'dismissed HR with active flag still set')]
    public function test_party_sync_reconciles_staff_access_after_hr_position_ends(array $changes, ?string $remainingType): void
    {
        [$legalEntity, $party, $user, $hr] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::HR->value);
        session()->forget('single_role_login');
        $permissions = [
            'HR' => ['employee:read', 'employee:write'],
            'DOCTOR' => ['employee:read', 'encounter:write'],
        ];
        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            foreach ($permissions as $type => $names) {
                foreach ($names as $name) {
                    $permission = Permission::findOrCreate($name, $guard);
                    $permission->legalEntityTypes()->syncWithoutDetaching([$legalEntity->legalEntityTypeId]);
                }
                ModelsRole::findByName($type, $guard)->syncPermissions($names);
            }
        }
        Auth::shouldUse('ehealth');

        $remaining = null;
        if ($remainingType !== null) {
            $remaining = $hr->replicate();
            $remaining->uuid = (string) Str::uuid();
            $remaining->position = 'P2';
            $remaining->employeeType = $remainingType;
            $remaining->save();
        }

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            $account = $user->fresh();
            $this->assertTrue($account->hasRole('HR', $guard));
            $account->givePermissionTo($account->getPermissionsViaRoles()->where('guard_name', $guard)->pluck('name')->all());
            $this->assertTrue($account->hasDirectPermission(Permission::findByName('employee:write', $guard)));
        }
        Auth::shouldUse('ehealth');
        $this->assertContains('employee:write', explode(' ', $user->fresh()->getScopes()));

        $hr->update($changes);
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $account = $user->fresh();
        $this->assertSame($remaining ? [$remaining->id] : [], $account->employees()->get()->modelKeys());
        $expected = $permissions[$remainingType] ?? [];
        foreach (activeGuards() as $guard) {
            $this->assertSame((array) $remainingType, $account->roles->where('guard_name', $guard)->pluck('name')->all());
            $this->assertEqualsCanonicalizing($expected, $account->getDirectPermissions()->where('guard_name', $guard)->pluck('name')->all());
            $this->assertEqualsCanonicalizing($expected, $account->getPermissionsViaRoles()->where('guard_name', $guard)->pluck('name')->all());
        }
        $this->assertEqualsCanonicalizing($expected, array_filter(explode(' ', $account->getScopes())));
    }

    /**
     * An active HR position supports the role only in its own legal entity.
     *
     * @return void
     */
    public function test_party_sync_revokes_hr_only_in_the_legal_entity_where_the_position_ended(): void
    {
        [$legalEntity, $party, $user, $hr] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::HR->value);
        $otherLegalEntity = $legalEntity->replicate();
        $otherLegalEntity->uuid = (string) Str::uuid();
        $otherLegalEntity->save();
        $otherHr = $hr->replicate();
        $otherHr->uuid = (string) Str::uuid();
        $otherHr->legalEntityId = $otherLegalEntity->id;
        $otherHr->legalEntityUuid = $otherLegalEntity->uuid;
        $otherHr->save();

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        Repository::party()->syncUserEmployeesAndRoles($party, $otherLegalEntity);
        setPermissionsTeamId($otherLegalEntity->id);
        $hr->update(['is_active' => false]);
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertSame($otherLegalEntity->id, getPermissionsTeamId());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherHr->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $hr->id, 'user_id' => $user->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole('HR', $guard));
        }
        setPermissionsTeamId($legalEntity->id);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($user->fresh()->hasRole('HR', $guard));
        }
    }

    public function test_a_missing_employee_for_the_selected_role_does_not_grant_that_role(): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::DOCTOR->value);
        session()->put('single_role_login', Role::HR->value);

        new PartyRepository()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertFalse($user->fresh()->hasRole(Role::HR->value, $guard));
            $this->assertTrue($user->fresh()->hasRole(Role::DOCTOR->value, $guard));
        }
    }

    public function test_role_sync_does_not_assign_roles_for_excluded_guards(): void
    {
        [$legalEntity, $party, $user] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::HR->value);
        config(['auth.scope_sync_excluded_guards' => ['api', 'sanctum']]);
        config(['auth.guards.sanctum' => ['driver' => 'session', 'provider' => 'users']]);
        foreach (['api', 'sanctum'] as $guard) {
            ModelsRole::findOrCreate(Role::HR->value, $guard);
        }
        session()->forget('single_role_login');

        new PartyRepository()->syncUserEmployeesAndRoles($party, $legalEntity);

        $roles = $user->fresh()->roles;
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertSame([Role::HR->value], $roles->where('guard_name', $guard)->pluck('name')->all());
        }
        $this->assertEmpty($roles->whereIn('guard_name', ['api', 'sanctum']));
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    public function test_single_role_login_prefers_the_employee_already_linked_to_the_user(): void
    {
        [$legalEntity, $party, $user, $otherEmployee] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::HR->value);
        $otherUser = User::forceCreate([
            'uuid' => (string) Str::uuid(),
            'email' => Str::uuid().'@example.test',
            'password' => 'unused',
            'party_id' => $party->id,
            'inserted_at' => '2024-12-01 00:00:00',
        ]);
        $otherEmployee->update(['user_id' => $otherUser->id, 'inserted_at' => '2024-12-02 00:00:00']);
        $otherEmployee->users()->sync([$otherUser->id]);
        // Both positions predate this user's registration, so the login must preserve their own linked position.
        $linkedEmployee = $otherEmployee->replicate();
        $linkedEmployee->uuid = (string) Str::uuid();
        $linkedEmployee->userId = $user->id;
        $linkedEmployee->save();
        $linkedEmployee->users()->attach($user->id);
        session()->put('single_role_login', Role::HR->value);

        new PartyRepository()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertDatabaseHas('employee_users', ['employee_id' => $linkedEmployee->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $otherEmployee->id, 'user_id' => $user->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole(Role::HR->value, $guard));
        }
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    public function test_background_sync_preserves_a_direct_position_older_than_the_account_and_limits_inheritance(): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::ASSISTANT->value);
        $employee->update(['inserted_at' => '2024-12-01 00:00:00']);
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'email' => $user->email, 'employee_type' => Role::ASSISTANT->value,
            'position' => $employee->position, 'status' => 'APPROVED', 'sync_status' => JobStatus::COMPLETED->value,
            'applied_at' => '2024-12-01 00:00:00',
        ]);
        $otherUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-01-01 00:00:00']);
        $otherPositions = [];
        foreach ([
            Role::DOCTOR->value => '2024-12-01 00:00:00',
            Role::HR->value => '2025-02-01 00:00:00',
            Role::OWNER->value => '2025-02-01 00:00:00',
        ] as $type => $insertedAt) {
            $position = $employee->replicate();
            $position->uuid = (string) Str::uuid();
            $position->userId = $otherUser->id;
            $position->employeeType = $type;
            $position->insertedAt = $insertedAt;
            $position->save();
            $position->users()->attach($otherUser->id);
            $otherPositions[$type] = $position;
        }
        foreach (activeGuards() as $guard) {
            ModelsRole::findOrCreate(Role::ASSISTANT->value, $guard);
        }
        session()->put('single_role_login', Role::ASSISTANT->value);
        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);

        session()->forget('single_role_login');
        Auth::guard('ehealth')->forgetUser();
        foreach (activeGuards() as $guard) {
            $user->removeRole(ModelsRole::findByName(Role::ASSISTANT->value, $guard));
        }

        Repository::employee()->syncEmployeeAccounts([$employee->id], $legalEntity);

        $this->assertSame($user->id, $employee->fresh()->userId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherPositions[Role::HR->value]->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $otherPositions[Role::DOCTOR->value]->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $otherPositions[Role::OWNER->value]->id, 'user_id' => $user->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($user->fresh()->hasRole(Role::ASSISTANT->value, $guard));
            $this->assertTrue($user->fresh()->hasRole(Role::HR->value, $guard));
            $this->assertFalse($user->fresh()->hasRole(Role::DOCTOR->value, $guard));
            $this->assertFalse($user->fresh()->hasRole(Role::OWNER->value, $guard));
            $this->assertFalse($user->fresh()->hasRole(Role::REORGANIZATION_OWNER->value, $guard));
        }
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherPositions[Role::OWNER->value]->id, 'user_id' => $otherUser->id]);
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    #[DataProvider('historicalPositionDates')]
    public function test_sync_recalculates_existing_shared_links_from_the_creation_approval_after_an_email_edit(
        ?string $storedDate,
        ?string $creationDate,
        bool $earlierAccountInherits,
    ): void {
        [$legalEntity, $party, $direct, $doctor] = $this->createFixture(
            Status::ACTIVE->value, Status::APPROVED->value, Role::DOCTOR->value,
        );
        session()->forget('single_role_login');
        Auth::guard('ehealth')->forgetUser();
        $earlier = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00']);
        $later = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2024-06-01 00:00:00']);
        $doctor->update(['user_id' => $earlier->id, 'inserted_at' => $storedDate, 'start_date' => '2022-01-01']);
        $doctor->users()->sync([$earlier->id, $later->id]);

        // The later account has its own position as well as a historical shared DOCTOR link.
        $hr = $doctor->replicate();
        $hr->uuid = (string) Str::uuid();
        $hr->employeeType = Role::HR->value;
        $hr->userId = $later->id;
        $hr->insertedAt = '2024-07-01 00:00:00';
        $hr->save();

        $approval = [
            'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id, 'employee_id' => $doctor->id,
            'employee_type' => Role::DOCTOR->value, 'position' => $doctor->position, 'start_date' => '2022-01-01',
            'status' => 'APPROVED', 'sync_status' => JobStatus::COMPLETED->value,
        ];
        if ($creationDate !== null) {
            EmployeeRequest::create($approval + [
                'uuid' => (string) Str::uuid(), 'email' => $earlier->email,
                'inserted_at' => '2022-12-01 00:00:00', 'applied_at' => $creationDate,
            ]);
        }
        // An edit can repeat the original start date. Its approval must not date the position.
        $edit = EmployeeRequest::create($approval + [
            'uuid' => (string) Str::uuid(), 'email' => $direct->email, 'applied_at' => '2025-02-01 00:00:00',
        ]);
        $edit->revision()->create(['status' => 'APPLIED', 'data' => ['employee_uuid' => $doctor->uuid]]);

        Repository::employee()->syncEmployeeAccounts([], $legalEntity);

        $doctor->refresh();
        $this->assertSame($creationDate, $doctor->getRawOriginal('inserted_at'));
        $this->assertSame($direct->id, $doctor->userId);
        $this->assertEqualsCanonicalizing(
            $earlierAccountInherits ? [$direct->id, $earlier->id] : [$direct->id],
            $doctor->users()->get()->modelKeys(),
        );
        $this->assertDatabaseHas('employee_users', ['employee_id' => $hr->id, 'user_id' => $later->id]);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($direct->fresh()->hasRole('DOCTOR', $guard));
            $this->assertSame($earlierAccountInherits, $earlier->fresh()->hasRole('DOCTOR', $guard));
            $this->assertFalse($later->fresh()->hasRole('DOCTOR', $guard));
            $this->assertTrue($later->fresh()->hasRole('HR', $guard));
        }
    }

    public static function historicalPositionDates(): array
    {
        return [
            'replace a later import date' => ['2025-02-01 00:00:00', '2024-01-01 00:00:00', true],
            'recover a missing date' => [null, '2024-01-01 00:00:00', true],
            'account and position created at the same second' => [null, '2023-01-01 00:00:00', true],
            'position created one second before the account' => [null, '2022-12-31 23:59:59', false],
            'only the edit is available' => [null, null, false],
        ];
    }

    public function test_party_sync_removes_obsolete_links_in_the_facility_and_preserves_other_users_and_facilities(): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::HR->value);
        session()->forget('single_role_login');
        $otherParty = Party::create(['first_name' => 'Other', 'last_name' => 'Party']);
        $otherUser = User::factory()->create(['party_id' => $otherParty->id]);
        $otherEmployee = $employee->replicate();
        $otherEmployee->uuid = (string) Str::uuid();
        $otherEmployee->partyId = $otherParty->id;
        $otherEmployee->userId = $otherUser->id;
        $otherEmployee->save();
        $otherEmployee->users()->attach([$user->id, $otherUser->id]);

        $otherLegalEntity = $legalEntity->replicate();
        $otherLegalEntity->uuid = (string) Str::uuid();
        $otherLegalEntity->save();
        $employeeElsewhere = $employee->replicate();
        $employeeElsewhere->uuid = (string) Str::uuid();
        $employeeElsewhere->legalEntityId = $otherLegalEntity->id;
        $employeeElsewhere->legalEntityUuid = $otherLegalEntity->uuid;
        $employeeElsewhere->save();
        $employeeElsewhere->users()->attach($user->id);

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $otherEmployee->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherEmployee->id, 'user_id' => $otherUser->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employeeElsewhere->id, 'user_id' => $user->id]);
    }

    public function test_single_role_sync_preserves_an_existing_employee_link_to_a_user_without_party(): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(Status::ACTIVE->value, Status::APPROVED->value, Role::HR->value);
        $previousUser = User::factory()->create(['party_id' => null]);
        $employee->users()->attach($previousUser->id);
        session()->put('single_role_login', Role::HR->value);

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $previousUser->id]);
    }

    /**
     * Keep legacy ID-based OWNER selection while allowing reorganization context through the legal entity model.
     *
     * @return void
     */
    public function test_active_owner_selection_includes_reorganized_positions_only_with_explicit_legal_entity_context(): void
    {
        [$legalEntity, , , $approved] = $this->createFixture(
            Status::REORGANIZED->value,
            Status::APPROVED->value,
            Role::OWNER->value,
        );
        $reorganized = $approved->replicate();
        $reorganized->uuid = (string) Str::uuid();
        $reorganized->status = Status::REORGANIZED;
        $reorganized->insertedAt = '2025-03-01 00:00:00';
        $reorganized->save();
        foreach ([['is_active' => false], ['user_id' => null]] as $attributes) {
            $excluded = $reorganized->replicate();
            $excluded->fill($attributes + ['uuid' => (string) Str::uuid(), 'status' => Status::APPROVED->value]);
            $excluded->save();
        }

        $this->assertSame([$approved->id], Employee::activeOwners($legalEntity->id)->pluck('id')->all());
        $this->assertSame([$reorganized->id, $approved->id], Employee::activeOwners($legalEntity)->pluck('id')->all());
    }

    /**
     * Syncing one party keeps existing direct links to active staff positions under another party.
     *
     * @param  Status  $status
     * @return void
     */
    #[TestWith([Status::STOPPED], 'former party account')]
    #[TestWith([Status::APPROVED], 'current party account')]
    public function test_party_sync_preserves_only_existing_active_direct_staff_links_to_another_party(Status $status): void
    {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(
            Status::ACTIVE->value,
            $status->value,
            Role::HR->value,
        );
        $otherParty = Party::create(['first_name' => 'Other', 'last_name' => 'Party']);
        $active = $employee->replicate();
        $active->uuid = (string) Str::uuid();
        $active->partyId = $otherParty->id;
        $active->status = Status::APPROVED;
        $active->save();
        $active->users()->attach($user->id);

        $stopped = $active->replicate();
        $stopped->uuid = (string) Str::uuid();
        $stopped->status = Status::STOPPED;
        $stopped->save();
        $stopped->users()->attach($user->id);

        $unlinked = $active->replicate();
        $unlinked->uuid = (string) Str::uuid();
        $unlinked->save();

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertSame($status === Status::APPROVED, $employee->users()->whereKey($user->id)->exists());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $active->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $stopped->id, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $unlinked->id, 'user_id' => $user->id]);
    }

    /**
     * Preserve OWNER roles and links only when another party's position directly supports access in this legal entity.
     * Links in other legal entities remain untouched.
     *
     * @param  bool  $hasActivePartyPosition
     * @param  string  $scenario
     * @param  bool  $keepAccess
     * @return void
     */
    #[DataProvider('ownerPositionsInAnotherParty')]
    public function test_party_sync_checks_owner_positions_across_the_legal_entity(
        bool $hasActivePartyPosition,
        string $scenario,
        bool $keepAccess,
    ): void {
        [$legalEntity, $party, $user, $employee] = $this->createFixture(
            Status::ACTIVE->value,
            $hasActivePartyPosition ? Status::APPROVED->value : Status::STOPPED->value,
            Role::HR->value,
        );
        session()->forget('single_role_login');
        $otherParty = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Other', 'last_name' => 'Owner']);
        $owner = $employee->replicate();
        $owner->uuid = (string) Str::uuid();
        $owner->partyId = $otherParty->id;
        $owner->employeeType = Role::OWNER->value;
        $owner->status = Status::APPROVED;

        if ($scenario === 'inactive') {
            $owner->isActive = false;
        } elseif ($scenario === 'stopped') {
            $owner->status = Status::STOPPED;
        } elseif ($scenario === 'other legal entity') {
            $otherLegalEntity = $legalEntity->replicate();
            $otherLegalEntity->uuid = (string) Str::uuid();
            $otherLegalEntity->save();
            $owner->legalEntityId = $otherLegalEntity->id;
            $owner->legalEntityUuid = $otherLegalEntity->uuid;
        } elseif ($scenario === 'other account') {
            $owner->userId = User::factory()->create(['party_id' => $otherParty->id])->id;
        } elseif ($scenario === 'pivot only') {
            $owner->userId = null;
        } elseif ($scenario === 'reorganized legal entity') {
            $legalEntity->update(['status' => Status::REORGANIZED->value]);
            $owner->status = Status::REORGANIZED;
        } elseif ($scenario === 'reorganized position in active legal entity') {
            $owner->status = Status::REORGANIZED;
        }
        $owner->save();
        $owner->users()->attach($user->id);

        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            $user->assignRole(ModelsRole::findOrCreate(Role::OWNER->value, $guard));
            $user->assignRole(ModelsRole::findOrCreate(Role::REORGANIZATION_OWNER->value, $guard));
            $this->assertTrue($user->fresh()->hasRole(Role::OWNER->value, $guard));
            $this->assertTrue($user->fresh()->hasRole(Role::REORGANIZATION_OWNER->value, $guard));
        }
        Auth::shouldUse('ehealth');
        $this->assertSame($hasActivePartyPosition, User::allRelated($party->id, $legalEntity->id)->whereKey($user->id)->exists());

        Repository::party()->syncUserEmployeesAndRoles($party, $legalEntity);

        $this->assertSame($hasActivePartyPosition, $employee->users()->whereKey($user->id)->exists());
        $this->assertSame($keepAccess || $scenario === 'other legal entity', $owner->users()->whereKey($user->id)->exists());
        foreach (activeGuards() as $guard) {
            $account = $user->fresh();
            $this->assertSame($keepAccess, $account->hasRole(Role::OWNER->value, $guard));
            $this->assertSame($keepAccess, $account->hasRole(Role::REORGANIZATION_OWNER->value, $guard));
        }
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    /**
     * @return array<string, array{bool, string, bool}>
     */
    public static function ownerPositionsInAnotherParty(): array
    {
        $scenarios = [];
        foreach (['former party account' => false, 'current party account' => true] as $account => $hasActivePartyPosition) {
            foreach ([
                'active' => true,
                'inactive' => false,
                'stopped' => false,
                'other legal entity' => false,
                'other account' => false,
                'pivot only' => false,
                'reorganized legal entity' => true,
                'reorganized position in active legal entity' => false,
            ] as $scenario => $keepAccess) {
                $scenarios[$account.', '.$scenario] = [$hasActivePartyPosition, $scenario, $keepAccess];
            }
        }

        return $scenarios;
    }

    protected function createFixture(string $entityStatus, string $employeeStatus, string $employeeType): array
    {
        $typeId = DB::table('legal_entity_types')->where('name', LegalEntity::TYPE_PRIMARY_CARE)->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => LegalEntity::TYPE_PRIMARY_CARE]);
        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'legal_entity_type_id' => $typeId,
            'status' => $entityStatus,
            'sync_status' => 'COMPLETED',
            'is_active' => true,
        ]);
        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Test',
            'last_name' => 'Owner',
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
        ]);
        $user = User::forceCreate([
            'uuid' => (string) Str::uuid(),
            'email' => 'login-role-'.Str::random(12).'@example.com',
            'password' => bcrypt('password'),
            'party_id' => $party->id,
            'inserted_at' => '2025-01-01 00:00:00',
            'email_verified_at' => now(),
        ]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $legalEntity->id,
            'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $party->id,
            'user_id' => $user->id,
            'employee_type' => $employeeType,
            'status' => $employeeStatus,
            'is_active' => true,
            'inserted_at' => '2025-02-01 00:00:00',
            'start_date' => '2025-02-01',
            'position' => 'P1',
        ]);
        $employee->users()->attach($user->id);
        setPermissionsTeamId($legalEntity->id);
        foreach (['web', 'ehealth'] as $guard) {
            foreach ([Role::OWNER, Role::REORGANIZATION_OWNER, Role::DOCTOR, Role::HR] as $role) {
                ModelsRole::findOrCreate($role->value, $guard);
            }
        }
        $this->actingAs($user, 'ehealth');

        return [$legalEntity, $party, $user, $employee];
    }
}
