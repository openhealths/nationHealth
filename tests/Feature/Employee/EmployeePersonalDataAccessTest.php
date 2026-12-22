<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Livewire\Employee\EmployeePositionAdd;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role as RoleModel;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Access to personal data editing and to a request for another position (TV 3.23).
 */
class EmployeePersonalDataAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected LegalEntity $legalEntity;
    protected Party $party;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->legalEntity = $this->legalEntity();
        $this->instance('legalEntity', $this->legalEntity);
        $this->party = $this->party();
        $this->user = User::create([
            'email' => Str::uuid() . '@example.test', 'password' => bcrypt('test'), 'party_id' => $this->party()->id,
        ]);
    }

    #[Test]
    public function personal_data_requires_the_right_to_submit_employee_requests(): void
    {
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST);

        $this->assertSame(404, $this->updatePersonalData()->status());

        $this->allowEmployeeRequests();
        $this->assertTrue($this->updatePersonalData()->allowed());
    }

    #[Test]
    public function a_login_with_the_doctor_role_does_not_use_the_rights_of_the_owner_role(): void
    {
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST);
        setPermissionsTeamId($this->legalEntity->id);
        $permission = Permission::findOrCreate('employee_request:write', Auth::getDefaultDriver());
        $this->legalEntity->type->permissions()->syncWithoutDetaching($permission);
        $owner = RoleModel::findOrCreate(Role::OWNER->value, Auth::getDefaultDriver());
        $owner->givePermissionTo($permission);
        $this->user->assignRole($owner);

        $this->assertTrue($this->updatePersonalData()->allowed());

        session()->put('single_role_login', Role::DOCTOR->value);
        $this->assertSame(404, $this->updatePersonalData()->status());
    }

    #[Test]
    public function a_person_of_another_legal_entity_is_not_found(): void
    {
        $this->allowEmployeeRequests();
        $this->employee($this->party, $this->legalEntity(), Role::RECEPTIONIST);

        $this->assertSame(404, $this->updatePersonalData()->status());
        Livewire::actingAs($this->user)
            ->test(EmployeePositionAdd::class, ['legalEntity' => $this->legalEntity, 'party' => $this->party])
            ->assertNotFound();
    }

    #[Test]
    public function another_position_is_allowed_for_a_person_of_the_current_legal_entity(): void
    {
        $this->allowEmployeeRequests();
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST);

        $this->assertTrue(
            Gate::forUser($this->user)->inspect('create', [EmployeeRequest::class, $this->party])->allowed()
        );
    }

    #[Test]
    public function a_person_without_an_approved_position_cannot_be_edited(): void
    {
        $this->allowEmployeeRequests();
        $this->employee($this->party, $this->legalEntity, Role::RECEPTIONIST, Status::DISMISSED);

        $this->assertSame(__('employees.policy.not_approved_no_edit'), $this->updatePersonalData()->message());
    }

    #[Test]
    public function the_current_owner_is_edited_only_with_the_legal_entity(): void
    {
        $this->allowEmployeeRequests();
        $this->employee($this->party, $this->legalEntity, Role::OWNER);

        $this->assertSame(__('employees.policy.owner_personal_data'), $this->updatePersonalData()->message());
    }

    protected function updatePersonalData(): Response
    {
        return Gate::forUser($this->user)->inspect('updatePersonalData', $this->party);
    }

    protected function allowEmployeeRequests(): void
    {
        Gate::define('employee_request:write', fn (): bool => true);
    }

    protected function legalEntity(): LegalEntity
    {
        return LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'status' => 'ACTIVE',
            'legal_entity_type_id' => LegalEntityType::firstOrCreate(['name' => 'PRIMARY_CARE'])->id,
        ]);
    }

    protected function party(): Party
    {
        return Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Олена', 'last_name' => 'Коваль',
            'birth_date' => '1990-01-01', 'gender' => 'FEMALE',
        ]);
    }

    protected function employee(
        Party $party,
        LegalEntity $legalEntity,
        Role $role,
        Status $status = Status::APPROVED
    ): Employee {
        return Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
            'employee_type' => $role, 'position' => 'P1', 'status' => $status, 'start_date' => '2024-01-01',
            'is_active' => $status === Status::APPROVED,
        ]);
    }
}
