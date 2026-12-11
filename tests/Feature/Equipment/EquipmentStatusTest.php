<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Enums\User\Role;
use App\Livewire\Equipment\EquipmentView;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\EquipmentName;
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
 * Changing the status and the availability of equipment from its page, and the warning about the equipment
 * registered with it as the parent.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * Authorization, validation and the database stay real.
 */
class EquipmentStatusTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEquipmentTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Division the equipment is placed in.
     *
     * @var Division
     */
    private Division $division;

    /**
     * Employee who registered the equipment.
     *
     * @var Employee
     */
    private Employee $recorder;

    /**
     * Active, available equipment opened on the page.
     *
     * @var Equipment
     */
    private Equipment $equipment;

    /**
     * Owner of the legal entity, allowed to change the status and the availability.
     *
     * @var User
     */
    private User $owner;

    /**
     * Marking equipment as entered in error sends the status with the reason, stores what eHealth returns, and the
     * open page shows the new status and reason at once.
     *
     * @return void
     */
    public function test_entered_in_error_status_is_sent_with_its_reason_and_shown_on_the_page(): void
    {
        $eHealth = EquipmentApiFake::respond(200, [
            'data' => $this->ehealthStoredEquipment($this->equipment, $this->recorder, [
                'status' => Status::ENTERED_IN_ERROR->value,
                'error_reason' => 'typo',
            ]),
        ]);

        $this->viewPage()
            ->set('status', Status::ENTERED_IN_ERROR->value)
            ->set('errorReason', 'typo')
            ->call('updateStatus', $this->equipment->uuid)
            ->assertHasNoErrors()
            ->assertSeeHtml('value="' . e(Status::ENTERED_IN_ERROR->label()) . '"')
            ->assertDontSeeHtml('value="' . e(Status::ACTIVE->label()) . '"')
            ->assertSeeHtml('value="Механічна помилка"');

        $this->assertCount(1, $eHealth->receivedRequests);
        $request = $eHealth->receivedRequests[0];
        $this->assertSame('PATCH', $request->method());
        $this->assertStringEndsWith("/api/equipment/{$this->equipment->uuid}/actions/change_status", $request->url());
        $this->assertEquals(['status' => 'entered_in_error', 'error_reason' => 'typo'], $request->data());

        $this->equipment->refresh();
        $this->assertSame(Status::ENTERED_IN_ERROR, $this->equipment->status);
        $this->assertSame('typo', $this->equipment->errorReason);
    }

    /**
     * Equipment can't be marked as entered in error without a reason; nothing is sent.
     *
     * @return void
     */
    public function test_entered_in_error_status_is_not_sent_without_a_reason(): void
    {
        $eHealth = EquipmentApiFake::respond(200, ['data' => $this->ehealthStoredEquipment($this->equipment, $this->recorder)]);

        $this->viewPage()
            ->set('status', Status::ENTERED_IN_ERROR->value)
            ->set('errorReason', '')
            ->call('updateStatus', $this->equipment->uuid)
            ->assertHasErrors('errorReason');

        $this->assertSame([], $eHealth->receivedRequests);
        $this->assertSame(Status::ACTIVE, $this->equipment->refresh()->status);
    }

    /**
     * Availability statuses and whether equipment with it can be made inactive.
     *
     * @return array
     */
    public static function availabilityBeforeDeactivation(): array
    {
        return [
            'available' => [AvailabilityStatus::AVAILABLE, false],
            'damaged' => [AvailabilityStatus::DAMAGED, true],
        ];
    }

    /**
     * Available equipment can't be made inactive: the user is told to change its availability first and nothing is
     * sent. Once the availability is changed, the inactive status is sent.
     *
     * @param  AvailabilityStatus  $availabilityStatus
     * @param  bool  $isSent
     * @return void
     */
    #[DataProvider('availabilityBeforeDeactivation')]
    public function test_equipment_is_made_inactive_only_after_its_availability_is_changed(
        AvailabilityStatus $availabilityStatus,
        bool $isSent,
    ): void {
        $this->equipment->update(['availability_status' => $availabilityStatus]);
        $eHealth = EquipmentApiFake::respond(200, [
            'data' => $this->ehealthStoredEquipment($this->equipment, $this->recorder, ['status' => Status::INACTIVE->value]),
        ]);

        $viewPage = $this->viewPage()
            ->set('status', Status::INACTIVE->value)
            ->set('errorReason', '')
            ->call('updateStatus', $this->equipment->uuid);

        if ($isSent) {
            $viewPage->assertHasNoErrors();
            $this->assertCount(1, $eHealth->receivedRequests);
            $this->assertEquals(['status' => 'inactive'], $eHealth->receivedRequests[0]->data());
            $this->assertSame(Status::INACTIVE, $this->equipment->refresh()->status);
        } else {
            $viewPage->assertHasErrors(['status' => __('validation.attributes.statusIncorrect')]);
            $this->assertSame([], $eHealth->receivedRequests);
            $this->assertSame(Status::ACTIVE, $this->equipment->refresh()->status);
        }
    }

    /**
     * Changing the availability sends it, stores what eHealth returns, and the open page shows the new availability
     * at once.
     *
     * @return void
     */
    public function test_availability_is_sent_and_shown_on_the_page(): void
    {
        $eHealth = EquipmentApiFake::respond(200, [
            'data' => $this->ehealthStoredEquipment($this->equipment, $this->recorder, [
                'availability_status' => AvailabilityStatus::DAMAGED->value,
            ]),
        ]);

        $this->viewPage()
            ->set('availabilityStatus', AvailabilityStatus::DAMAGED->value)
            ->call('updateAvailabilityStatus', $this->equipment->uuid)
            ->assertHasNoErrors()
            ->assertSeeHtml('value="' . e(AvailabilityStatus::DAMAGED->label()) . '"')
            ->assertDontSeeHtml('value="' . e(AvailabilityStatus::AVAILABLE->label()) . '"');

        $this->assertCount(1, $eHealth->receivedRequests);
        $request = $eHealth->receivedRequests[0];
        $this->assertSame('PATCH', $request->method());
        $this->assertStringEndsWith(
            "/api/equipment/{$this->equipment->uuid}/actions/change_availability_status",
            $request->url(),
        );
        $this->assertEquals(['availability_status' => 'damaged'], $request->data());

        $this->assertSame(AvailabilityStatus::DAMAGED, $this->equipment->refresh()->availabilityStatus);
    }

    /**
     * Changes made on the page: how each is made, and how eHealth fails it.
     *
     * @return array
     */
    public static function failedChanges(): array
    {
        $changeStatus = static fn(Testable $viewPage, string $uuid): Testable => $viewPage
            ->set('status', Status::ENTERED_IN_ERROR->value)
            ->set('errorReason', 'typo')
            ->call('updateStatus', $uuid);
        $changeAvailability = static fn(Testable $viewPage, string $uuid): Testable => $viewPage
            ->set('availabilityStatus', AvailabilityStatus::DAMAGED->value)
            ->call('updateAvailabilityStatus', $uuid);

        return [
            'status, eHealth rejects the request' => [$changeStatus, 'rejected'],
            'status, eHealth returns an invalid response' => [$changeStatus, 'invalid'],
            'availability, eHealth rejects the request' => [$changeAvailability, 'rejected'],
            'availability, eHealth returns an invalid response' => [$changeAvailability, 'invalid'],
        ];
    }

    /**
     * When eHealth rejects the change or returns an invalid response, the stored equipment stays as it was.
     *
     * @param  Closure  $change
     * @param  string  $failure
     * @return void
     */
    #[DataProvider('failedChanges')]
    public function test_failed_change_leaves_equipment_unchanged(Closure $change, string $failure): void
    {
        $invalidEquipment = $this->ehealthStoredEquipment($this->equipment, $this->recorder, [
            'status' => Status::ENTERED_IN_ERROR->value,
            'availability_status' => AvailabilityStatus::DAMAGED->value,
        ]);
        unset($invalidEquipment['updated_at']);

        match ($failure) {
            'rejected' => EquipmentApiFake::respond(500, ['error' => ['message' => 'Internal server error']]),
            'invalid' => EquipmentApiFake::respond(200, ['data' => $invalidEquipment]),
        };

        $change($this->viewPage(), $this->equipment->uuid);

        $this->equipment->refresh();
        $this->assertSame(Status::ACTIVE, $this->equipment->status);
        $this->assertSame(AvailabilityStatus::AVAILABLE, $this->equipment->availabilityStatus);
    }

    /**
     * Before the status or availability of parent equipment is changed, the user sees the equipment registered with
     * it as the parent; a local draft naming it as the parent is not registered and is not listed.
     *
     * @return void
     */
    public function test_child_equipment_warning_lists_registered_children_only(): void
    {
        Equipment::factory()
            ->for($this->division)
            ->has(EquipmentName::factory()->state(['name' => 'Зареєстрований датчик']), 'names')
            ->create(['parent_id' => $this->equipment->id]);
        Equipment::factory()
            ->for($this->division)
            ->draft()
            ->has(EquipmentName::factory()->state(['name' => 'Датчик у чернетці']), 'names')
            ->create(['parent_id' => $this->equipment->id]);

        $this->viewPage()
            ->call('loadChildEquipments', $this->equipment->uuid)
            ->assertSee(__('equipments.child_equipment_warning'))
            ->assertSee('Зареєстрований датчик')
            ->assertDontSee('Датчик у чернетці');
    }

    /**
     * Create active, available equipment in a division of the legal entity, registered by an employee, with the
     * owner who opens its page, and cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $legalEntity = LegalEntity::factory()->create();
        $this->division = Division::factory()->for($legalEntity)->create();
        $this->recorder = Employee::factory()->for($this->division)->create(['employee_type' => Role::OWNER->value]);
        $this->equipment = Equipment::factory()->for($this->division)->create(['recorder' => $this->recorder->id]);

        $this->owner = $this->userWithRole($legalEntity, Role::OWNER);

        $this->mockEquipmentDictionaries();
    }

    /**
     * Page of the equipment opened by the owner.
     *
     * @return Testable
     */
    private function viewPage(): Testable
    {
        return Livewire::actingAs($this->owner)
            ->test(EquipmentView::class, ['legalEntity' => $this->equipment->legalEntity, 'equipment' => $this->equipment]);
    }
}
