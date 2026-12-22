<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\Role as RoleModel;
use App\Models\User;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Role assignment of an approved employee request to every user of the party with lazy loading disabled, as on a
 * local environment.
 */
class EmployeeRequestRoleAssignmentTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function approved_request_assigns_the_role_without_lazy_loading(): void
    {
        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'status' => 'ACTIVE',
            'legal_entity_type_id' => LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT'])->id,
        ]);
        $party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Олена', 'last_name' => 'Коваль',
            'birth_date' => '1990-01-01', 'gender' => 'FEMALE',
        ]);
        [$user, $otherUser] = collect([1, 2])->map(fn (): User => User::create([
            'email' => Str::uuid() . '@example.test', 'password' => bcrypt('test'), 'party_id' => $party->id,
        ]))->all();
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => Role::HR->value, 'position' => 'P14', 'status' => Status::APPROVED,
            'start_date' => '2024-01-01', 'is_active' => true,
        ]);

        foreach (activeGuards() as $guard) {
            RoleModel::findOrCreate(Role::HR->value, $guard);
        }

        $wasPreventing = Model::preventsLazyLoading();
        Model::preventLazyLoading();

        try {
            (new ReflectionMethod(EmployeeRequestProcessor::class, 'assignUserRoles'))
                ->invoke(app(EmployeeRequestProcessor::class), $employee, $legalEntity->id, $user->id);
        } finally {
            Model::preventLazyLoading($wasPreventing);
        }

        setPermissionsTeamId($legalEntity->id);
        foreach ([$user, $otherUser] as $partyUser) {
            $this->assertTrue($partyUser->fresh()->hasRole(Role::HR->value));
            $this->assertTrue($employee->users()->whereKey($partyUser->id)->exists());
        }
    }
}
