<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use App\Repositories\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class EmployeeOwnerTransferTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('transferScenarios')]
    public function test_owner_access_transfers_only_when_the_new_account_exists(bool $hasPivot, bool $newUserExists, bool $batchSync): void
    {
        [$legalEntity, $oldUser, $newUser, $employee] = $this->createFixture($hasPivot, $newUserExists);

        $sync = function () use ($batchSync, $legalEntity, $employee): void {
            if ($batchSync) {
                Repository::employee()->syncEmployeeAccounts([], $legalEntity);
            } else {
                Repository::employee()->linkEmployeeRequest($employee);
            }
        };

        $sync();
        if (!$newUser) {
            $this->assertSame($oldUser->id, $employee->fresh()->userId);
            foreach (activeGuards() as $guard) {
                $this->assertTrue($oldUser->fresh()->hasAllRoles(['OWNER', 'REORGANIZATION_OWNER', 'HR'], $guard));
            }

            $newUser = User::factory()->create([
                'email' => EmployeeRequest::whereEmployeeId($employee->id)->value('email'),
                'party_id' => $employee->partyId,
                'inserted_at' => '2024-08-01 00:00:00',
            ]);
            $sync();
        }

        $this->assertSame($newUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $formerOwner = $oldUser->fresh();
            $this->assertFalse($formerOwner->hasRole('OWNER', $guard));
            $this->assertFalse($formerOwner->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($formerOwner->hasRole('HR', $guard));
            $this->assertFalse($formerOwner->hasDirectPermission(Permission::findByName('connection:write', $guard)));
            $this->assertTrue($formerOwner->hasDirectPermission(Permission::findByName('employee:read', $guard)));
            if ($batchSync) {
                $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
                $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            }
        }
        $this->assertNotContains('connection:write', explode(' ', $oldUser->fresh()->getScopes()));
        $this->assertContains('employee:read', explode(' ', $oldUser->fresh()->getScopes()));
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    public static function transferScenarios(): array
    {
        return [
            'direct link, existing account, batch sync' => [false, true, true],
            'direct link, missing account, batch sync' => [false, false, true],
            'pivot, existing account, batch sync' => [true, true, true],
            'pivot, missing account, batch sync' => [true, false, true],
            'direct link, existing account, detail sync' => [false, true, false],
            'direct link, missing account, detail sync' => [false, false, false],
            'pivot, existing account, detail sync' => [true, true, false],
            'pivot, missing account, detail sync' => [true, false, false],
        ];
    }

    /**
     * A rejected invitation must end the grace period even after the stopped position was synchronized.
     *
     * @return void
     */
    public function test_rejected_invitation_reopens_account_checks_for_a_stopped_owner(): void
    {
        [$legalEntity, $owner, , $employee] = $this->createFixture(true, false);
        $employee->update(['status' => 'STOPPED', 'is_active' => true]);
        EmployeeRequest::whereEmployeeId($employee->id)->update(['email' => $owner->email]);
        $invitation = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'email' => $owner->email, 'employee_type' => 'OWNER', 'status' => 'NEW',
        ]);

        $repository = Repository::employee();
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertTrue($owner->fresh()->hasRole('OWNER', 'ehealth'));
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));

        $invitation->update(['status' => 'REJECTED']);
        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertFalse($owner->fresh()->hasRole('OWNER', 'ehealth'));
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
    }

    /**
     * Suspend a transfer until registration and isolate each legal entity even for the same party and email.
     *
     * @return void
     */
    public function test_registration_resumes_only_the_selected_legal_entity_account_sync(): void
    {
        [$legalEntity, $oldUser, , $employee] = $this->createFixture(true, false);
        $other = $legalEntity->replicate();
        $other->uuid = (string) Str::uuid();
        $other->save();
        $position = $employee->replicate();
        $position->uuid = (string) Str::uuid();
        $position->legalEntityId = $other->id;
        $position->legalEntityUuid = $other->uuid;
        $position->save();
        $request = EmployeeRequest::whereEmployeeId($employee->id)->sole();
        $second = $request->replicate();
        $second->uuid = (string) Str::uuid();
        $second->legalEntityId = $other->id;
        $second->employeeId = $position->id;
        $second->save();

        $repository = Repository::employee();
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertSame(JobStatus::SUSPENDED->value, $request->fresh()->accountSyncStatus);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
        $this->assertNull($second->fresh()->accountSyncStatus);
        $repository->syncEmployeeAccounts([], $other);
        $this->assertFalse($repository->isAccountSyncNeeded($other));

        $newUser = User::factory()->create([
            'email' => $request->email, 'party_id' => $employee->partyId, 'inserted_at' => '2024-08-01 00:00:00',
        ]);
        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $this->assertTrue($repository->isAccountSyncNeeded($other));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertSame($newUser->id, $employee->fresh()->userId);
        $this->assertSame($oldUser->id, $position->fresh()->userId);
        $this->assertSame(JobStatus::COMPLETED->value, $request->fresh()->accountSyncStatus);
        $this->assertSame(JobStatus::SUSPENDED->value, $second->fresh()->accountSyncStatus);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
        $this->assertTrue($repository->isAccountSyncNeeded($other));
    }

    /**
     * Registration cannot complete a suspended transfer while a later request still needs details.
     * Once details arrive, only the account from the applicable request may take over.
     *
     * @param  string  $resolution
     * @return void
     * @throws \Throwable
     */
    #[TestWith(['outdated'])]
    #[TestWith(['unlinked'])]
    #[TestWith(['different employee UUID'])]
    #[TestWith(['earlier decision'])]
    #[TestWith(['later decision'])]
    public function test_suspended_owner_transfer_waits_for_the_current_decision(string $resolution): void
    {
        [$legalEntity, $owner, , $employee] = $this->createFixture(true, false);
        $repository = Repository::employee();
        $repository->syncEmployeeAccounts([], $legalEntity);
        $older = EmployeeRequest::whereEmployeeId($employee->id)->sole();
        $this->assertSame(JobStatus::SUSPENDED->value, $older->accountSyncStatus);

        $newer = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'employee_id' => $employee->id,
            'email' => Str::uuid().'@example.test', 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => 'APPROVED', 'sync_status' => JobStatus::PARTIAL->value,
        ]);
        $revision = $newer->revision()->create([
            'status' => RevisionStatus::APPLIED, 'data' => ['employee_uuid' => $employee->uuid],
        ]);
        $first = User::factory()->create([
            'email' => $older->email, 'party_id' => $employee->partyId, 'inserted_at' => '2024-08-01',
        ]);
        $second = User::factory()->create([
            'email' => $newer->email, 'party_id' => $employee->partyId, 'inserted_at' => '2024-08-02',
        ]);

        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $repository->syncEmployeeAccounts([], $legalEntity);
            $this->assertCount(1, DB::getQueryLog(), 'A blocked transfer must stop at the party selection.');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // A details job can supply the position explicitly even while automatic recovery is blocked.
        $repository->syncEmployeeAccounts([$employee->id], $legalEntity);
        $this->assertSame(JobStatus::SUSPENDED->value, $older->fresh()->accountSyncStatus);
        $this->assertNull($newer->fresh()->accountSyncStatus);
        $this->assertSame($owner->id, $employee->fresh()->userId);
        $this->assertTrue($owner->fresh()->hasRole('OWNER', 'ehealth'));
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));

        match ($resolution) {
            'outdated' => $revision->update(['status' => RevisionStatus::OUTDATED]),
            'unlinked' => $newer->update(['employee_id' => null]),
            'different employee UUID' => $revision->update(['data' => ['employee_uuid' => (string) Str::uuid()]]),
            'earlier decision' => $newer->update(['applied_at' => '2024-06-01', 'sync_status' => JobStatus::COMPLETED->value]),
            'later decision' => $newer->update(['applied_at' => '2024-09-01', 'sync_status' => JobStatus::COMPLETED->value]),
        };

        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $expected = $resolution === 'later decision' ? $second : $first;
        $this->assertSame($expected->id, $employee->fresh()->userId);
        $this->assertSame(JobStatus::COMPLETED->value, $older->fresh()->accountSyncStatus);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
        foreach (activeGuards() as $guard) {
            $this->assertTrue($expected->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($owner->fresh()->hasRole('OWNER', $guard));
        }
    }

    /**
     * An email match cannot override a conflicting party or an explicit account on the request.
     *
     * @param  bool  $differentParty
     * @return void
     */
    #[TestWith([true], 'account belongs to another party')]
    #[TestWith([false], 'request identifies another account')]
    public function test_batch_sync_preserves_owner_access_on_account_conflict(bool $differentParty): void
    {
        [$legalEntity, $oldUser, $newUser, $employee] = $this->createFixture(false, true);

        if ($differentParty) {
            $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Another', 'last_name' => 'Person']);
            $newUser->party()->associate($party);
            $newUser->save();
        } else {
            EmployeeRequest::whereEmployeeId($employee->id)->update(['user_id' => $oldUser->id]);
        }

        Repository::employee()->syncEmployeeAccounts([], $legalEntity);

        $this->assertSame($oldUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($newUser->fresh()->hasRole('OWNER', $guard));
        }
    }

    public function test_unlinked_partial_approval_cannot_preserve_roles_after_owner_email_transfer(): void
    {
        [$entity, $old, $new, $owner] = $this->createFixture(false, true);
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'party_id' => $old->partyId,
            'email' => $old->email, 'employee_type' => 'OWNER', 'status' => 'APPROVED', 'sync_status' => 'PARTIAL',
            'applied_at' => now()->subMonth(),
        ]);

        Repository::employee()->linkEmployeeRequest($owner);

        $this->assertSame($new->id, $owner->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $former = $old->fresh();
            $this->assertFalse($former->hasRole('OWNER', $guard));
            $this->assertFalse($former->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($former->hasRole('HR', $guard));
        }
    }

    public function test_transfer_revokes_owner_access_after_the_position_type_has_changed(): void
    {
        [, $oldUser, $newUser, $employee] = $this->createFixture(false, true);
        $employee->update(['employee_type' => 'HR']);
        EmployeeRequest::whereEmployeeId($employee->id)->update(['employee_type' => 'HR']);

        Repository::employee()->linkEmployeeRequest($employee);

        $this->assertSame($newUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $formerOwner = $oldUser->fresh();
            $this->assertFalse($formerOwner->hasRole('OWNER', $guard));
            $this->assertFalse($formerOwner->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertFalse($formerOwner->hasDirectPermission(Permission::findByName('connection:write', $guard)));
            $this->assertTrue($formerOwner->hasRole('HR', $guard));
        }
    }

    /**
     * Preserve the login roles reserved for a submitted OWNER invitation during an HR account transfer.
     *
     * @return void
     */
    public function test_transferring_an_hr_position_preserves_pending_owner_invitation_access(): void
    {
        [$legalEntity, $invitedUser, $newUser, $hr] = $this->createFixture(false, true);
        $hr->update(['employee_type' => 'HR']);
        EmployeeRequest::whereEmployeeId($hr->id)->update(['employee_type' => 'HR']);
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id,
            'email' => $invitedUser->email, 'employee_type' => 'OWNER', 'status' => 'NEW',
        ]);

        Repository::employee()->syncEmployeeAccounts([], $legalEntity);

        $this->assertSame($newUser->id, $hr->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $user = $invitedUser->fresh();
            $this->assertTrue($user->hasRole('OWNER', $guard));
            $this->assertTrue($user->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($user->hasDirectPermission(Permission::findByName('connection:write', $guard)));
        }
    }

    /**
     * Revoke newly assigned owner roles even if the caller loaded the account's roles before assignment.
     *
     * @return void
     */
    public function test_owner_revocation_reloads_roles_and_locks_the_same_user_as_assignment(): void
    {
        [, , $user] = $this->createFixture(false, true);
        $user->assignRole('HR');
        $staleUser = $user->fresh()->load('roles');
        $this->assertFalse($staleUser->hasRole('OWNER', 'ehealth'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $user->assignRole('OWNER', 'REORGANIZATION_OWNER');
            $this->assertTrue($user->fresh()->hasAllRoles(['OWNER', 'REORGANIZATION_OWNER'], 'ehealth'));
            $staleUser->revokeOwnerAccess();
            $queryLog = collect(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $roleChanges = $queryLog->filter(static fn (array $entry): bool => (str_contains($entry['query'], 'from "users"')
                && str_contains($entry['query'], 'for update'))
            || str_starts_with($entry['query'], 'insert into "model_has_roles"')
            || str_starts_with($entry['query'], 'delete from "model_has_roles"')
        )->values();

        $this->assertCount(4, $roleChanges);
        $this->assertStringContainsString('for update', $roleChanges[0]['query']);
        $this->assertStringStartsWith('insert', $roleChanges[1]['query']);
        $this->assertSame($roleChanges[0]['query'], $roleChanges[2]['query']);
        $this->assertSame($roleChanges[0]['bindings'], $roleChanges[2]['bindings']);
        $this->assertContains($user->id, $roleChanges[0]['bindings']);
        $this->assertStringStartsWith('delete', $roleChanges[3]['query']);

        $account = $user->fresh();
        $this->assertFalse($account->hasRole('OWNER', 'ehealth'));
        $this->assertFalse($account->hasRole('REORGANIZATION_OWNER', 'ehealth'));
        $this->assertTrue($account->hasRole('HR', 'ehealth'));
    }

    public function test_an_unchanged_account_keeps_owner_access_without_locking_the_user_again(): void
    {
        [, $oldUser, , $employee] = $this->createFixture(false, true);
        EmployeeRequest::whereEmployeeId($employee->id)->update(['email' => $oldUser->email]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            Repository::employee()->linkEmployeeRequest($employee);
            $userLocks = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "users"')
                && str_contains($query['query'], 'for update'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertEmpty($userLocks);
        $this->assertSame($oldUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasDirectPermission(Permission::findByName('connection:write', $guard)));
        }
    }

    /**
     * Verify owner access after the position moves to another account.
     *
     * @param  string  $entityStatus
     * @param  string  $employeeStatus
     * @param  bool  $isActive
     * @param  bool  $keepAccess
     * @param  bool  $batchSync
     * @return void
     */
    #[DataProvider('remainingOwnerScenarios')]
    public function test_transfer_checks_remaining_owner_positions_in_the_legal_entity(
        string $entityStatus,
        string $employeeStatus,
        bool $isActive,
        bool $keepAccess,
        bool $batchSync = false,
    ): void {
        [$legalEntity, $oldUser, $newUser, $employee] = $this->createFixture(false, true);
        $legalEntity->update(['status' => $entityStatus]);
        $remainingOwner = $employee->replicate();
        $remainingOwner->uuid = (string) Str::uuid();
        $remainingOwner->status = $employeeStatus;
        $remainingOwner->is_active = $isActive;
        $remainingOwner->save();

        if ($batchSync) {
            Repository::employee()->syncEmployeeAccounts([], $legalEntity);
        } else {
            Repository::employee()->linkEmployeeRequest($employee);
        }

        $this->assertSame($newUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $formerOwner = $oldUser->fresh();
            $this->assertSame($keepAccess, $formerOwner->hasRole('OWNER', $guard));
            $this->assertSame($keepAccess, $formerOwner->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertSame($keepAccess, $formerOwner->hasDirectPermission(Permission::findByName('connection:write', $guard)));
            $this->assertTrue($formerOwner->hasRole('HR', $guard));
        }
    }

    /**
     * @return array<string, array{string, string, bool, bool, 4?: bool}>
     */
    public static function remainingOwnerScenarios(): array
    {
        return [
            'approved owner remains' => [Status::ACTIVE->value, Status::APPROVED->value, true, true],
            'reorganized owner remains in a reorganized legal entity' => [Status::REORGANIZED->value, Status::REORGANIZED->value, true, true],
            'reorganized position in an active legal entity' => [Status::ACTIVE->value, Status::REORGANIZED->value, true, false],
            'stopped position' => [Status::ACTIVE->value, Status::STOPPED->value, true, false],
            'inactive approved position, detail sync' => [Status::ACTIVE->value, Status::APPROVED->value, false, false],
            'inactive approved position, batch sync' => [Status::ACTIVE->value, Status::APPROVED->value, false, false, true],
        ];
    }

    public function test_transfer_preserves_access_elsewhere_and_restores_the_permission_team(): void
    {
        [$legalEntity, $oldUser, , $employee] = $this->createFixture(false, true);
        $otherLegalEntity = $legalEntity->replicate();
        $otherLegalEntity->uuid = (string) Str::uuid();
        $otherLegalEntity->save();
        $otherOwner = $employee->replicate();
        $otherOwner->uuid = (string) Str::uuid();
        $otherOwner->legalEntityId = $otherLegalEntity->id;
        $otherOwner->legalEntityUuid = $otherLegalEntity->uuid;
        $otherOwner->save();
        $otherOwner->users()->attach($oldUser->id);
        setPermissionsTeamId($otherLegalEntity->id);
        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            $oldUser->assignRole(['OWNER', 'REORGANIZATION_OWNER']);
            $oldUser->unsetRelation('roles')->givePermissionTo('connection:write');
        }
        Auth::shouldUse('ehealth');

        Repository::employee()->linkEmployeeRequest($employee);

        $this->assertSame($otherLegalEntity->id, getPermissionsTeamId());
        foreach (activeGuards() as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasDirectPermission(Permission::findByName('connection:write', $guard)));
        }
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherOwner->id, 'user_id' => $oldUser->id]);
        setPermissionsTeamId($legalEntity->id);
        $this->assertFalse($oldUser->fresh()->hasRole('OWNER', 'ehealth'));
    }

    public function test_failed_access_revocation_rolls_back_the_account_transfer(): void
    {
        [, $oldUser, , $employee] = $this->createFixture(false, true);
        $failRevocation = true;
        DB::listen(function (QueryExecuted $query) use (&$failRevocation): void {
            if ($failRevocation && str_starts_with($query->sql, 'delete from "model_has_roles"')) {
                $failRevocation = false;
                throw new RuntimeException('Owner revocation failed.');
            }
        });

        try {
            Repository::employee()->linkEmployeeRequest($employee);
            $this->fail('The account transfer should fail when revoking owner access fails.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Owner revocation failed.', $exception->getMessage());
        }

        $this->assertSame($oldUser->id, $employee->fresh()->userId);
        foreach (activeGuards() as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasDirectPermission(Permission::findByName('connection:write', $guard)));
        }
    }

    protected function createFixture(bool $hasPivot, bool $newUserExists): array
    {
        config(['cache.default' => 'array', 'permission.cache.store' => 'array', 'session.driver' => 'array']);
        session()->forget('single_role_login');
        Auth::shouldUse('ehealth');
        $type = LegalEntityType::firstOrCreate(['name' => LegalEntity::TYPE_OUTPATIENT]);
        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id,
            'status' => Status::ACTIVE->value, 'is_active' => true,
        ]);
        setPermissionsTeamId($legalEntity->id);
        $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Owner']);
        $oldUser = User::factory()->create(['party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00']);
        $newEmail = Str::uuid().'@example.test';
        $newUser = $newUserExists ? User::factory()->create([
            'email' => $newEmail, 'party_id' => $party->id, 'inserted_at' => '2023-06-01 00:00:00',
        ]) : null;
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $party->id, 'user_id' => $oldUser->id, 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => Status::APPROVED->value, 'is_active' => true, 'start_date' => '2024-01-01', 'inserted_at' => '2024-01-02 00:00:00',
        ]);
        foreach (activeGuards() as $guard) {
            Auth::shouldUse($guard);
            foreach (['OWNER' => 'connection:write', 'REORGANIZATION_OWNER' => 'connection:write', 'HR' => 'employee:read'] as $name => $scope) {
                $permission = Permission::findOrCreate($scope, $guard);
                $permission->legalEntityTypes()->syncWithoutDetaching([$type->id]);
                $role = Role::findOrCreate($name, $guard);
                $role->givePermissionTo($permission);
                $oldUser->assignRole($role);
            }
            $oldUser->unsetRelation('roles')->givePermissionTo('connection:write', 'employee:read');
        }
        Auth::shouldUse('ehealth');
        if ($hasPivot) {
            $employee->users()->attach($oldUser->id);
        }
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_id' => $employee->id, 'email' => $newEmail, 'employee_type' => 'OWNER', 'position' => 'P1',
            'status' => 'APPROVED', 'sync_status' => JobStatus::COMPLETED->value,
            'start_date' => null, 'applied_at' => '2024-07-01 00:00:00',
        ]);

        return [$legalEntity, $oldUser, $newUser, $employee];
    }
}
