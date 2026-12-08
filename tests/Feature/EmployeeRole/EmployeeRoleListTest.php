<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Enums\User\Role;
use App\Livewire\EmployeeRole\EmployeeRoleIndex;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\EmployeeRole;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\Client\Request;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Searching the employee roles in eHealth from the list page, and the actions on the roles found.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * The tests check the requests sent to eHealth, the database and the roles the page gets from its answer.
 */
class EmployeeRoleListTest extends TestCase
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
     * Owner of the legal entity, who opens the list.
     *
     * @var User
     */
    private User $owner;

    /**
     * Each filter goes to eHealth as its parameter, the employee and the service by their uuids.
     *
     * @return void
     */
    public function test_search_sends_the_filters_as_ehealth_parameters(): void
    {
        config(['pagination.per_page' => 2]);
        $eHealth = EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([]));

        $this->listPage()
            ->set('filterEmployeeId', $this->employee->uuid)
            ->set('filterHealthcareServiceId', $this->healthcareService->uuid)
            ->set('filterStatus', Status::INACTIVE->value)
            ->call('search');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame([
            'employee_id' => $this->employee->uuid,
            'healthcare_service_id' => $this->healthcareService->uuid,
            'page' => '1',
            'page_size' => '2',
            'status' => 'INACTIVE',
        ], $this->queryParameters($eHealth->receivedRequests[0]));
    }

    /**
     * A search shows the roles eHealth returns with the values from eHealth and stores nothing.
     *
     * @return void
     */
    public function test_search_shows_roles_from_ehealth_without_storing_them(): void
    {
        $storedRole = EmployeeRole::factory()->for($this->employee)->for($this->healthcareService)->create();
        $notStoredUuid = $this->faker->uuid();
        EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([
            $this->ehealthStoredEmployeeRole($storedRole, ['status' => Status::INACTIVE->value]),
            $this->ehealthEmployeeRole($this->employee, $this->healthcareService, ['id' => $notStoredUuid]),
        ]));

        $employeeRoles = $this->listPage()
            ->call('search')
            ->viewData('employeeRoles');

        $this->assertSame([$storedRole->uuid, $notStoredUuid], $employeeRoles->pluck('uuid')->all());
        $this->assertSame([Status::INACTIVE->value, Status::ACTIVE->value], $employeeRoles->pluck('status')->all());

        $this->assertSame(Status::ACTIVE, $storedRole->refresh()->status);
        $this->assertDatabaseCount('employee_roles', 1);
    }

    /**
     * A found role that is stored offers the actions on its stored record.
     *
     * @return void
     */
    public function test_found_role_that_is_stored_offers_its_actions(): void
    {
        $storedRole = EmployeeRole::factory()->for($this->employee)->for($this->healthcareService)->create();
        EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([$this->ehealthStoredEmployeeRole($storedRole)]));

        $this->listPage()
            ->call('search')
            ->assertSeeHtml(route('employee-role.view', [$this->legalEntity, $storedRole->id]));
    }

    /**
     * Opening a found role that isn't stored gets it from eHealth, stores it for its employee and service and opens
     * its page.
     *
     * @return void
     */
    public function test_opening_a_found_role_stores_it_and_opens_its_page(): void
    {
        $uuid = $this->faker->uuid();
        $eHealth = EmployeeRoleApiFake::respond(200, [
            'data' => $this->ehealthEmployeeRole($this->employee, $this->healthcareService, ['id' => $uuid]),
        ]);

        $listPage = $this->listPage()->call('syncByUuid', $uuid, true);

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertStringEndsWith("/api/employee_roles/$uuid", $eHealth->receivedRequests[0]->url());

        $storedRole = EmployeeRole::whereUuid($uuid)->sole();
        $this->assertSame($this->employee->id, $storedRole->employeeId);
        $this->assertSame($this->healthcareService->id, $storedRole->healthcareServiceId);
        $listPage->assertRedirect(route('employee-role.view', [$this->legalEntity, $storedRole->id]));
    }

    /**
     * Deactivating a found role that isn't stored stores it first and goes on with the id of the stored record, which
     * the confirmation is opened with, without leaving the list.
     *
     * @return void
     */
    public function test_deactivation_of_a_found_role_gets_the_id_of_its_stored_record(): void
    {
        $uuid = $this->faker->uuid();
        EmployeeRoleApiFake::respond(200, [
            'data' => $this->ehealthEmployeeRole($this->employee, $this->healthcareService, ['id' => $uuid]),
        ]);

        $this->listPage()
            ->call('syncByUuid', $uuid)
            ->assertReturned(EmployeeRole::whereUuid($uuid)->sole()->id)
            ->assertNoRedirect();
    }

    /**
     * The next page is requested from eHealth with the same filters.
     *
     * @return void
     */
    public function test_next_page_is_requested_from_ehealth(): void
    {
        config(['pagination.per_page' => 2]);
        $eHealth = EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList(
            [$this->ehealthEmployeeRole($this->employee, $this->healthcareService)],
            totalEntries: 3,
        ));

        $this->listPage()
            ->call('search')
            ->call('nextPage');

        $this->assertCount(2, $eHealth->receivedRequests);
        $this->assertSame(
            ['page' => '2', 'page_size' => '2', 'status' => 'ACTIVE'],
            $this->queryParameters($eHealth->receivedRequests[1]),
        );
    }

    /**
     * Resetting the filters ends the search: the page shows the stored roles again, without another request to
     * eHealth.
     *
     * @return void
     */
    public function test_reset_returns_to_stored_roles(): void
    {
        $storedRole = EmployeeRole::factory()->for($this->employee)->for($this->healthcareService)->create();
        $eHealth = EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([]));

        $employeeRoles = $this->listPage()
            ->call('search')
            ->call('resetFilters')
            ->viewData('employeeRoles');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame([$storedRole->id], $employeeRoles->pluck('id')->all());
    }

    /**
     * A response that doesn't match the eHealth contract shows an error and no roles, not the stored ones.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_shows_an_error_instead_of_roles(): void
    {
        EmployeeRole::factory()->for($this->employee)->for($this->healthcareService)->create();
        $roleWithoutStatus = $this->ehealthEmployeeRole($this->employee, $this->healthcareService);
        unset($roleWithoutStatus['status']);
        EmployeeRoleApiFake::respond(200, $this->ehealthEmployeeRoleList([$roleWithoutStatus]));

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('search')
            ->assertSee(__('employee-roles.errors.search_failed'));

        $this->assertTrue($listPage->viewData('employeeRoles')->isEmpty());
    }

    /**
     * Create the legal entity with its owner, a stored employee and a stored healthcare service in one division, and
     * cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($this->legalEntity)->create();
        $this->employee = Employee::factory()->for($division)->create();
        $this->healthcareService = HealthcareService::factory()->for($division)->create();

        $this->owner = $this->userWithRole($this->legalEntity, Role::OWNER);

        $this->mockBasicDictionaries();
    }

    /**
     * List of the roles, opened by the owner.
     *
     * @return Testable
     */
    private function listPage(): Testable
    {
        return Livewire::actingAs($this->owner)->test(EmployeeRoleIndex::class);
    }

    /**
     * Query parameters the request was sent with, sorted by name.
     *
     * @param  Request  $request
     * @return array
     */
    private function queryParameters(Request $request): array
    {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
        ksort($query);

        return $query;
    }
}
