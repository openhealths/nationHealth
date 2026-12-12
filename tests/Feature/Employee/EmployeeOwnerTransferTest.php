<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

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
