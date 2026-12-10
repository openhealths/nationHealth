<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Enums\Status as EmployeeStatus;
use App\Enums\User\Role;
use App\Livewire\EmployeeRole\EmployeeRoleCreate;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\Relations\Speciality;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\WithFaker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Creating an employee role: the checks made before the request and sending it to eHealth.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * Authorization, validation and the database stay real.
 */
class EmployeeRoleCreateTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEmployeeRoleTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Legal entity the user works in.
     *
     * @var LegalEntity
     */
    private LegalEntity $legalEntity;

    /**
     * Division of the employee and the healthcare service.
     *
     * @var Division
     */
    private Division $division;

    /**
     * Approved doctor whose main speciality is family doctor.
     *
     * @var Employee
     */
    private Employee $employee;

    /**
     * Active family doctor service the role is created in.
     *
     * @var HealthcareService
     */
    private HealthcareService $healthcareService;

    /**
     * Owner of the legal entity, allowed to create employee roles.
     *
     * @var User
     */
    private User $owner;

    /**
     * The chosen employee and service are sent to eHealth, and the role eHealth returns is stored as active for them.
     *
     * @return void
     */
    public function test_role_is_sent_to_ehealth_and_stored_as_active(): void
    {
        $uuid = $this->faker->uuid();
        $eHealth = EmployeeRoleApiFake::respond(201, [
            'data' => $this->ehealthEmployeeRole($this->employee, $this->healthcareService, ['id' => $uuid]),
        ]);

        $this->filledForm()
            ->call('create')
            ->assertHasNoErrors()
            ->assertRedirectToRoute('employee-role.index', [$this->legalEntity]);

        $this->assertCount(1, $eHealth->receivedRequests);
        $request = $eHealth->receivedRequests[0];
        $this->assertSame('POST', $request->method());
        $this->assertStringEndsWith('/api/employee_roles', $request->url());
        $this->assertEquals(
            ['employee_id' => $this->employee->uuid, 'healthcare_service_id' => $this->healthcareService->uuid],
            $request->data(),
        );

        $employeeRole = EmployeeRole::whereUuid($uuid)->firstOrFail();
        $this->assertSame($this->employee->id, $employeeRole->employeeId);
        $this->assertSame($this->healthcareService->id, $employeeRole->healthcareServiceId);
        $this->assertSame(Status::ACTIVE, $employeeRole->status);
        $this->assertTrue($employeeRole->isActive);
        $this->assertSame(__('employee-roles.success.created'), session('success'));
    }

    /**
     * An employee can't get a second active role in the same service: the request is not sent and the user sees why.
     *
     * @return void
     */
    public function test_second_active_role_for_the_same_employee_and_service_is_not_sent(): void
    {
        EmployeeRole::factory()->for($this->employee)->for($this->healthcareService)->create();
        $eHealth = EmployeeRoleApiFake::respond(201, ['data' => $this->ehealthEmployeeRole($this->employee, $this->healthcareService)]);

        $createPage = $this->filledForm();
        $this->travel(1)->seconds();

        $createPage->call('create')
            ->assertNoRedirect()
            ->assertSee(__('validation.attributes.employeeRole.constraint.duplicateActiveRole'));

        $this->assertSame([], $eHealth->receivedRequests);
        $this->assertDatabaseCount('employee_roles', 1);
    }

    /**
     * A role is not sent for an employee whose main speciality differs from the speciality of the service.
     *
     * @return void
     */
    public function test_employee_whose_main_speciality_differs_from_the_service_is_not_sent(): void
    {
        $therapist = Employee::factory()
            ->for($this->division)
            ->has(Speciality::factory()->state(['speciality' => 'THERAPIST']), 'specialities')
            ->create();
        $eHealth = EmployeeRoleApiFake::respond(201, ['data' => $this->ehealthEmployeeRole($therapist, $this->healthcareService)]);

        $createPage = $this->filledForm()->set('form.employeeId', $therapist->uuid);
        $this->travel(1)->seconds();

        $createPage->call('create')
            ->assertNoRedirect()
            ->assertSee(__('validation.attributes.employeeRole.constraint.specialityMismatch'));

        $this->assertSame([], $eHealth->receivedRequests);
        $this->assertDatabaseCount('employee_roles', 0);
    }

    /**
     * Employees a role can't be created for: the attributes that make the employee one of them.
     *
     * @return array
     */
    public static function employeesWithoutRoles(): array
    {
        return [
            'employee who is not approved' => [['status' => EmployeeStatus::DISMISSED]],
            'employee of a type that has no roles' => [['employee_type' => Role::HR->value]],
        ];
    }

    /**
     * A role is created only for an approved doctor, specialist, assistant or laborant; for another employee the
     * request is not sent.
     *
     * @param  array  $employeeAttributes
     * @return void
     */
    #[DataProvider('employeesWithoutRoles')]
    public function test_role_is_not_sent_for_an_employee_it_cannot_be_created_for(array $employeeAttributes): void
    {
        $this->employee->update($employeeAttributes);
        $eHealth = EmployeeRoleApiFake::respond(201, ['data' => $this->ehealthEmployeeRole($this->employee, $this->healthcareService)]);

        $this->filledForm()
            ->call('create')
            ->assertHasErrors('form.employeeId')
            ->assertNoRedirect();

        $this->assertSame([], $eHealth->receivedRequests);
        $this->assertDatabaseCount('employee_roles', 0);
    }

    /**
     * Ways eHealth fails the request: how eHealth is faked, and the message the user then sees.
     *
     * @return array
     */
    public static function ehealthFailures(): array
    {
        return [
            'eHealth rejects the request' => [
                static fn(): EmployeeRoleApiFake => EmployeeRoleApiFake::respond(500, ['error' => ['message' => 'Internal server error']]),
                static fn(): string => '500: Internal server error',
            ],
            'eHealth is unreachable' => [
                static fn(): EmployeeRoleApiFake => EmployeeRoleApiFake::unreachable(),
                static fn(): string => __('messages.connection_exception'),
            ],
        ];
    }

    /**
     * When eHealth rejects the request or can't be reached, nothing is stored and the user sees why.
     *
     * @param  Closure  $fakeEHealth
     * @param  Closure  $expectedMessage
     * @return void
     */
    #[DataProvider('ehealthFailures')]
    public function test_failed_ehealth_request_stores_nothing(Closure $fakeEHealth, Closure $expectedMessage): void
    {
        $fakeEHealth();

        $createPage = $this->filledForm();
        $this->travel(1)->seconds();

        $createPage->call('create')
            ->assertNoRedirect()
            ->assertSee($expectedMessage());

        $this->assertDatabaseCount('employee_roles', 0);
    }

    /**
     * A response that fails validation is not stored.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_stores_nothing(): void
    {
        $invalidEmployeeRole = $this->ehealthEmployeeRole($this->employee, $this->healthcareService);
        unset($invalidEmployeeRole['status']);

        EmployeeRoleApiFake::respond(201, ['data' => $invalidEmployeeRole]);

        $createPage = $this->filledForm();
        $this->travel(1)->seconds();

        $createPage->call('create')
            ->assertNoRedirect()
            ->assertSee(__('messages.database_error'));

        $this->assertDatabaseCount('employee_roles', 0);
    }

    /**
     * A doctor of the legal entity has no right to create employee roles and is stopped before anything is sent or
     * stored.
     *
     * @return void
     */
    public function test_user_without_permission_cannot_create_role(): void
    {
        $doctor = $this->userWithRole($this->legalEntity, Role::DOCTOR);
        $eHealth = EmployeeRoleApiFake::respond(201, ['data' => $this->ehealthEmployeeRole($this->employee, $this->healthcareService)]);

        $createPage = $this->filledForm($doctor);
        $this->travel(1)->seconds();

        $createPage->call('create')
            ->assertNoRedirect()
            ->assertSee(__('employee-roles.policy.create'));

        $this->assertSame([], $eHealth->receivedRequests);
        $this->assertDatabaseCount('employee_roles', 0);
    }

    /**
     * Create the legal entity with its owner, an approved family doctor and an active family doctor service in one
     * division, and cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->create();
        $this->division = Division::factory()->for($this->legalEntity)->create();
        $this->employee = Employee::factory()->for($this->division)->has(Speciality::factory(), 'specialities')->create();
        $this->healthcareService = HealthcareService::factory()->for($this->division)->create();

        $this->owner = $this->userWithRole($this->legalEntity, Role::OWNER);

        $this->mockBasicDictionaries();
    }

    /**
     * Create page opened by the given user, the owner by default, with the family doctor and the family doctor
     * service chosen.
     *
     * @param  User|null  $user
     * @return Testable
     */
    private function filledForm(?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->owner)
            ->test(EmployeeRoleCreate::class)
            ->set('form.employeeId', $this->employee->uuid)
            ->set('form.healthcareServiceId', $this->healthcareService->uuid);
    }
}
