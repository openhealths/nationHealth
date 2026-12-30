<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\JobStatus;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use App\Repositories\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeAccountSyncQueryTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Check query growth, prevent repeated full legal entity position reads, and keep stored positions unchanged.
     * Verify ASSISTANT for every synchronized account on all active guards, then skip unchanged approved requests.
     *
     * @param  int  $employeeCount
     * @return void
     */
    #[DataProvider('employeeCounts')]
    public function test_repeated_account_sync_has_linear_query_growth_and_does_not_rewrite_positions(int $employeeCount): void
    {
        config(['cache.default' => 'array', 'permission.cache.store' => 'array', 'session.driver' => 'array']);
        session()->forget('single_role_login');
        Auth::shouldUse('ehealth');
        $type = LegalEntityType::firstOrCreate(['name' => LegalEntity::TYPE_OUTPATIENT]);
        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id,
            'status' => 'ACTIVE', 'is_active' => true,
        ]);
        setPermissionsTeamId($legalEntity->id);
        $guards = activeGuards();
        foreach ($guards as $guard) {
            Role::findOrCreate('ASSISTANT', $guard);
        }

        $users = collect();
        $employeeIds = [];
        for ($index = 0; $index < $employeeCount; $index++) {
            $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Query']);
            $user = User::factory()->create([
                'email' => Str::uuid().'@example.test', 'party_id' => $party->id, 'inserted_at' => '2023-01-01 00:00:00',
            ]);
            $users->push($user);
            $employee = Employee::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
                'party_id' => $party->id, 'user_id' => $user->id, 'employee_type' => 'ASSISTANT', 'position' => 'P1',
                'status' => 'APPROVED', 'is_active' => true, 'start_date' => '2024-01-01', 'inserted_at' => '2024-01-02 00:00:00',
            ]);
            $employee->users()->attach($user->id);
            $employeeIds[] = $employee->id;
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
                'employee_id' => $employee->id, 'email' => $user->email, 'employee_type' => 'ASSISTANT', 'position' => 'P1',
                'status' => 'APPROVED', 'sync_status' => JobStatus::COMPLETED->value,
                'start_date' => '2024-01-01', 'applied_at' => '2024-01-02 00:00:00',
            ]);
        }

        $repository = Repository::employee();
        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $repository->syncEmployeeAccounts([], $legalEntity);
            $this->assertCount(1, DB::getQueryLog(), 'An unchanged sync must stop at the party selection.');
            DB::flushQueryLog();

            // Explicit IDs must still force a fresh check after a details sync.
            $repository->syncEmployeeAccounts($employeeIds, $legalEntity);
            $queryLog = collect(DB::getQueryLog());
            $queries = $queryLog->pluck('query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $pivotReads = $queries->filter(fn (string $query): bool => str_starts_with($query, 'select')
            && preg_match('/^select .*? from "employee_users"/s', $query) === 1);
        $positionWrites = $queries->filter(fn (string $query): bool => str_starts_with($query, 'update "employees"'));

        $this->assertNotEmpty($pivotReads);
        $this->assertLessThanOrEqual($employeeCount, $pivotReads->count());
        // Include per-employee account checks and role queries while limiting the total query count.
        $this->assertLessThanOrEqual(15 * $employeeCount + 10, $queries->count());

        // A repeated legal entity selection loads the same positions for every party even with a linear query count.
        $legalEntityPositionReads = $queryLog
            ->filter(fn (array $query): bool => $this->isLegalEntityPositionRead($query, $legalEntity->id))
            ->groupBy(fn (array $query): string => json_encode([$query['query'], $query['bindings']], JSON_THROW_ON_ERROR));
        foreach ($legalEntityPositionReads as $reads) {
            $this->assertCount(1, $reads, 'The same full legal entity position selection must not repeat for each party.');
        }

        $this->assertEmpty($positionWrites);
        $this->assertSame($employeeCount, DB::table('employee_users')
            ->whereIn('employee_id', Employee::whereLegalEntityId($legalEntity->id)->select('id'))->count());
        foreach ($users as $user) {
            $user->refresh();
            foreach ($guards as $guard) {
                $this->assertTrue(
                    $user->hasRole('ASSISTANT', $guard),
                    "Expected user {$user->id} to have the ASSISTANT role on the {$guard} guard."
                );
            }
        }

        $employee->update(['status' => 'STOPPED', 'is_active' => true]);
        $this->assertTrue($repository->isAccountSyncNeeded($legalEntity));
        $repository->syncEmployeeAccounts([], $legalEntity);
        $this->assertFalse($repository->isAccountSyncNeeded($legalEntity));
        foreach ($guards as $guard) {
            $this->assertFalse($users->last()->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertTrue($users->first()->fresh()->hasRole('ASSISTANT', $guard));
        }
    }

    /**
     * Identify employee selections that are restricted by legal entity but not by party, user, or position identity.
     *
     * @param  array{query: string, bindings: array, time: float}  $query
     * @param  int  $legalEntityId
     * @return bool
     */
    protected function isLegalEntityPositionRead(array $query, int $legalEntityId): bool
    {
        return preg_match('/^select [^()]+ from "employees" where /', $query['query']) === 1
            && str_contains($query['query'], '"legal_entity_id" = ?')
            && in_array($legalEntityId, $query['bindings'], true)
            && preg_match('/(?:"employees"\.)?"(?:party_id|user_id|id|uuid)"\s*(?:=|in\s*\()/i', $query['query']) !== 1;
    }

    /**
     * @return array<string, array{int}>
     */
    public static function employeeCounts(): array
    {
        return ['ten parties' => [10], 'twenty parties' => [20], 'more than one page' => [51]];
    }
}
