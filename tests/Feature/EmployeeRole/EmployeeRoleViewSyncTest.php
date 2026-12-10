<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Enums\User\Role;
use App\Livewire\EmployeeRole\EmployeeRoleView;
use App\Models\EmployeeRole;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\WithFaker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Refreshing an employee role from eHealth on its view page.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * The eHealth client still builds the request and validates the response, and the repository writes it, so the test
 * covers the whole path from the API answer to the stored record.
 */
class EmployeeRoleViewSyncTest extends TestCase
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
     * Role that exists locally as ACTIVE before every test.
     *
     * @var EmployeeRole
     */
    private EmployeeRole $employeeRole;

    /**
     * Owner of the legal entity, who opens the role's page.
     *
     * @var User
     */
    private User $owner;

    /**
     * A role deactivated in eHealth becomes inactive locally after sync.
     *
     * @return void
     */
    public function test_sync_stores_the_role_as_returned_by_ehealth(): void
    {
        $updatedBy = $this->faker->uuid();
        $eHealth = EmployeeRoleApiFake::respond(200, [
            'data' => $this->ehealthStoredEmployeeRole($this->employeeRole, [
                'status' => Status::INACTIVE->value,
                'is_active' => false,
                'end_date' => '2026-10-20',
                'updated_by' => $updatedBy,
            ]),
        ]);

        $viewPage = $this->viewPage();
        $this->travel(1)->seconds();

        $viewPage->call('sync')
            ->assertSee(__('employee-roles.success.synced'));

        $employeeRole = $this->employeeRole->fresh();
        $this->assertSame(Status::INACTIVE, $employeeRole->status);
        $this->assertFalse($employeeRole->isActive);
        $this->assertSame('2026-10-20', $employeeRole->endDate->toDateString());
        $this->assertSame($updatedBy, $employeeRole->ehealthUpdatedBy);

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame('GET', $eHealth->receivedRequests[0]->method());
        $this->assertStringEndsWith("/api/employee_roles/{$this->employeeRole->uuid}", $eHealth->receivedRequests[0]->url());
    }

    /**
     * An eHealth error leaves the stored role untouched and tells the user about the failure.
     *
     * @return void
     */
    public function test_failed_ehealth_request_leaves_the_role_unchanged(): void
    {
        EmployeeRoleApiFake::respond(500, ['error' => ['message' => 'Internal server error']]);

        $viewPage = $this->viewPage();
        $this->travel(1)->seconds();

        $viewPage->call('sync')
            ->assertSee('500: Internal server error')
            ->assertDontSee(__('employee-roles.success.synced'));

        $this->assertRoleUnchanged();
    }

    /**
     * A response that fails validation is not written to the database.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_leaves_the_role_unchanged(): void
    {
        $invalidEmployeeRole = $this->ehealthStoredEmployeeRole($this->employeeRole, ['status' => Status::INACTIVE->value]);
        unset($invalidEmployeeRole['is_active']);

        EmployeeRoleApiFake::respond(200, ['data' => $invalidEmployeeRole]);

        $viewPage = $this->viewPage();
        $this->travel(1)->seconds();

        $viewPage->call('sync')
            ->assertSee(__('messages.database_error'))
            ->assertDontSee(__('employee-roles.success.synced'));

        $this->assertRoleUnchanged();
    }

    /**
     * Create the legal entity with its owner and the active role stored locally, and cache the dictionaries the page
     * uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->create();
        $this->employeeRole = EmployeeRole::factory()
            ->ofLegalEntity($this->legalEntity)
            ->create([
                'status' => Status::ACTIVE,
                'is_active' => true,
                'end_date' => null,
            ]);

        $this->owner = $this->userWithRole($this->legalEntity, Role::OWNER);

        $this->mockBasicDictionaries();
    }

    /**
     * Assert that the stored role still holds the values it had before sync.
     *
     * @return void
     */
    private function assertRoleUnchanged(): void
    {
        $employeeRole = $this->employeeRole->fresh();

        $this->assertSame(Status::ACTIVE, $employeeRole->status);
        $this->assertTrue($employeeRole->isActive);
        $this->assertNull($employeeRole->endDate);
    }

    /**
     * View page of the stored role, opened by the owner.
     *
     * @return Testable
     */
    private function viewPage(): Testable
    {
        return Livewire::actingAs($this->owner)
            ->test(EmployeeRoleView::class, ['legalEntity' => $this->legalEntity, 'employeeRole' => $this->employeeRole]);
    }
}
