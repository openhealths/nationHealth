<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Livewire\EmployeeRole\EmployeeRoleIndex;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\WithFaker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Synchronizing the employee roles of the legal entity from the list page: the roles eHealth returns are stored as
 * eHealth returns them, for the employees and healthcare services stored already.
 *
 * Only eHealth is faked, answering with a single page of the list. The tests go in through the page and check the
 * database, so they don't depend on the classes that map the response to the database.
 */
class EmployeeRoleSyncTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEmployeeRoleTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Legal entity the user works in, with its own synchronization completed.
     *
     * @var LegalEntity
     */
    private LegalEntity $legalEntity;

    /**
     * Stored employee the roles belong to.
     *
     * @var Employee
     */
    private Employee $employee;

    /**
     * Stored healthcare service the roles are in.
     *
     * @var HealthcareService
     */
    private HealthcareService $healthcareService;

    /**
     * Owner of the legal entity, allowed to synchronize employee roles.
     *
     * @var User
     */
    private User $owner;

    /**
     * A new role is stored for the stored employee and service with what eHealth returned, and the synchronization of
     * the roles is completed.
     *
     * @return void
     */
    public function test_role_is_stored_as_ehealth_returns_it(): void
    {
        $uuid = $this->faker->uuid();
        $insertedBy = $this->faker->uuid();
        $updatedBy = $this->faker->uuid();

        $eHealth = EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([
            $this->ehealthEmployeeRole($this->employee, $this->healthcareService, [
                'id' => $uuid,
                'status' => Status::ACTIVE->value,
                'is_active' => true,
                'inserted_by' => $insertedBy,
                'updated_by' => $updatedBy,
            ]),
        ]));

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('sync')
            ->assertSee(__('forms.success.updated'));

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame('GET', $eHealth->receivedRequests[0]->method());

        $employeeRole = EmployeeRole::whereUuid($uuid)->sole();
        $this->assertSame($this->employee->id, $employeeRole->employeeId);
        $this->assertSame($this->healthcareService->id, $employeeRole->healthcareServiceId);
        $this->assertSame(Status::ACTIVE, $employeeRole->status);
        $this->assertTrue($employeeRole->isActive);
        $this->assertNull($employeeRole->endDate);
        $this->assertSame($insertedBy, $employeeRole->ehealthInsertedBy);
        $this->assertSame($updatedBy, $employeeRole->ehealthUpdatedBy);

        $this->assertSame(
            JobStatus::COMPLETED->value,
            $this->legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_ROLE),
        );
    }

    /**
     * A stored role is updated in place with what eHealth returns.
     *
     * @return void
     */
    public function test_stored_role_is_updated_with_what_ehealth_returns(): void
    {
        $employeeRole = EmployeeRole::factory()->for($this->employee)->for($this->healthcareService)->create();

        EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([
            $this->ehealthStoredEmployeeRole($employeeRole, [
                'status' => Status::INACTIVE->value,
                'end_date' => '2026-12-07T10:00:00.000000Z',
            ]),
        ]));

        $this->listPage()->call('sync');

        $this->assertDatabaseCount('employee_roles', 1);
        $employeeRole->refresh();
        $this->assertSame(Status::INACTIVE, $employeeRole->status);
        $this->assertSame('2026-12-07', $employeeRole->endDate->toDateString());
        $this->assertSame($this->employee->id, $employeeRole->employeeId);
        $this->assertSame($this->healthcareService->id, $employeeRole->healthcareServiceId);
    }

    /**
     * A list that fails validation is not stored, and the user is told the synchronization failed.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_stores_nothing(): void
    {
        $invalidEmployeeRole = $this->ehealthEmployeeRole($this->employee, $this->healthcareService);
        unset($invalidEmployeeRole['status']);

        EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([$invalidEmployeeRole]));

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('sync')
            ->assertSee(__('employee-roles.errors.sync_failed'));

        $this->assertDatabaseCount('employee_roles', 0);
    }

    /**
     * Fields of a role that refer to records stored only after their own synchronization.
     *
     * @return array
     */
    public static function unsynchronizedReferences(): array
    {
        return [
            'employee that is not synchronized' => ['employee_id'],
            'healthcare service that is not synchronized' => ['healthcare_service_id'],
        ];
    }

    /**
     * A role of an employee or a service that is not stored yet fails the page: nothing of it is stored, not even the
     * role of the stored employee and service that comes before it, the synchronization isn't completed, and the user
     * is asked to update the employees and services and try again.
     *
     * @param  string  $reference
     * @return void
     */
    #[DataProvider('unsynchronizedReferences')]
    public function test_role_referring_to_an_unsynchronized_record_fails_the_synchronization(string $reference): void
    {
        EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([
            $this->ehealthEmployeeRole($this->employee, $this->healthcareService),
            $this->ehealthEmployeeRole($this->employee, $this->healthcareService, [$reference => $this->faker->uuid()]),
        ]));

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('sync')
            ->assertSee(__('employee-roles.errors.sync_failed'));

        $this->assertDatabaseCount('employee_roles', 0);
        $this->assertNotSame(
            JobStatus::COMPLETED->value,
            $this->legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_ROLE),
        );
    }

    /**
     * Create the synchronized legal entity with its owner, a stored employee and a stored healthcare service in one
     * division, and cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->synced()->create();
        $division = Division::factory()->for($this->legalEntity)->create();
        $this->employee = Employee::factory()->for($division)->create();
        $this->healthcareService = HealthcareService::factory()->for($division)->create();

        $this->owner = $this->userWithRole($this->legalEntity, Role::OWNER);

        $this->mockBasicDictionaries();
    }

    /**
     * List of the stored roles, opened by the owner.
     *
     * @return Testable
     */
    private function listPage(): Testable
    {
        return Livewire::actingAs($this->owner)->test(EmployeeRoleIndex::class);
    }
}
