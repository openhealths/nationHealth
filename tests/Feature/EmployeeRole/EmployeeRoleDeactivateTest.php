<?php

declare(strict_types=1);

namespace Tests\Feature\EmployeeRole;

use App\Enums\EmployeeRole\Status;
use App\Enums\User\Role;
use App\Livewire\EmployeeRole\EmployeeRoleIndex;
use App\Models\EmployeeRole;
use App\Models\LegalEntity;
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
 * Deactivating an employee role from the list of roles.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * Authorization, validation and the database stay real.
 */
class EmployeeRoleDeactivateTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEmployeeRoleTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Active role stored locally before every test.
     *
     * @var EmployeeRole
     */
    private EmployeeRole $employeeRole;

    /**
     * Owner of the legal entity, allowed to deactivate employee roles.
     *
     * @var User
     */
    private User $owner;

    /**
     * The role is deactivated in eHealth, the role eHealth returns is stored, and the user is told about it.
     *
     * @return void
     */
    public function test_role_is_deactivated_in_ehealth_and_stored_as_returned(): void
    {
        $eHealth = EmployeeRoleApiFake::respond(200, [
            'data' => $this->ehealthStoredEmployeeRole($this->employeeRole, [
                'status' => Status::INACTIVE->value,
                'end_date' => '2026-12-07T10:00:00.000000Z',
            ]),
        ]);

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('deactivate', $this->employeeRole->id)
            ->assertSee(__('employee-roles.success.deactivated'));

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame('PATCH', $eHealth->receivedRequests[0]->method());
        $this->assertStringEndsWith(
            "/api/employee_roles/{$this->employeeRole->uuid}/actions/deactivate",
            $eHealth->receivedRequests[0]->url(),
        );

        $employeeRole = $this->employeeRole->fresh();
        $this->assertSame(Status::INACTIVE, $employeeRole->status);
        $this->assertSame('2026-12-07', $employeeRole->endDate->toDateString());
    }

    /**
     * Ways eHealth fails the request: how eHealth is faked, and the message the user then sees.
     *
     * @return array
     */
    public static function ehealthFailures(): array
    {
        return [
            'eHealth refuses a role it has deactivated already' => [
                static fn(): EmployeeRoleApiFake => EmployeeRoleApiFake::respond(409, [
                    'error' => ['type' => 'request_conflict', 'message' => 'INACTIVE employee role cannot be DEACTIVATED'],
                ]),
                static fn(): string => __('employee-roles.api_errors.status_cannot_be_deactivated'),
            ],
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
     * When eHealth refuses the request or can't be reached, the role stays active and the user sees why.
     *
     * @param  Closure  $fakeEHealth
     * @param  Closure  $expectedMessage
     * @return void
     */
    #[DataProvider('ehealthFailures')]
    public function test_failed_ehealth_request_leaves_the_role_active(Closure $fakeEHealth, Closure $expectedMessage): void
    {
        $fakeEHealth();

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('deactivate', $this->employeeRole->id)
            ->assertSee($expectedMessage())
            ->assertDontSee(__('employee-roles.success.deactivated'));

        $this->assertRoleActive();
    }

    /**
     * A response that fails validation is not stored, so the role stays active.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_leaves_the_role_active(): void
    {
        $invalidEmployeeRole = $this->ehealthStoredEmployeeRole($this->employeeRole, ['status' => Status::INACTIVE->value]);
        unset($invalidEmployeeRole['is_active']);

        EmployeeRoleApiFake::respond(200, ['data' => $invalidEmployeeRole]);

        $listPage = $this->listPage();
        $this->travel(1)->seconds();

        $listPage->call('deactivate', $this->employeeRole->id)
            ->assertSee(__('messages.database_error'))
            ->assertDontSee(__('employee-roles.success.deactivated'));

        $this->assertRoleActive();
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

        $legalEntity = LegalEntity::factory()->create();
        $this->employeeRole = EmployeeRole::factory()->ofLegalEntity($legalEntity)->create();

        $this->owner = $this->userWithRole($legalEntity, Role::OWNER);

        $this->mockBasicDictionaries();
    }

    /**
     * Assert that the stored role is still active.
     *
     * @return void
     */
    private function assertRoleActive(): void
    {
        $employeeRole = $this->employeeRole->fresh();

        $this->assertSame(Status::ACTIVE, $employeeRole->status);
        $this->assertNull($employeeRole->endDate);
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
