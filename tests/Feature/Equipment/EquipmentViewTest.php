<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Enums\Equipment\Status as EquipmentStatus;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Livewire\Equipment\EquipmentView;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\EquipmentName;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\WithFaker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * The equipment page: the stored values it shows, including those deactivated after the equipment was registered,
 * and getting the equipment from eHealth again.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * Authorization and the database stay real.
 */
class EquipmentViewTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEquipmentTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Legal entity the equipment belongs to.
     *
     * @var LegalEntity
     */
    private LegalEntity $legalEntity;

    /**
     * Division the equipment is placed in.
     *
     * @var Division
     */
    private Division $division;

    /**
     * Owner of the legal entity, who opens the page.
     *
     * @var User
     */
    private User $owner;

    /**
     * The type of equipment is shown by its name even after the type was deactivated in the dictionary.
     *
     * @return void
     */
    public function test_deactivated_type_is_shown_by_its_name(): void
    {
        $equipment = Equipment::factory()->for($this->division)->create(['type' => '53307']);

        $this->viewPage($equipment)->assertSeeHtml('value="Глюкоза IVD, реагент"');
    }

    /**
     * The division of equipment is shown after the division was deactivated.
     *
     * @return void
     */
    public function test_inactive_division_is_shown(): void
    {
        $inactiveDivision = Division::factory()
            ->for($this->legalEntity)
            ->create(['name' => 'Закрита амбулаторія', 'status' => Status::INACTIVE]);
        $equipment = Equipment::factory()->for($inactiveDivision)->create();

        $this->viewPage($equipment)->assertSeeHtml('value="Закрита амбулаторія"');
    }

    /**
     * The parent of equipment is shown after the parent was made inactive.
     *
     * @return void
     */
    public function test_inactive_parent_is_shown(): void
    {
        $inactiveParent = Equipment::factory()
            ->for($this->division)
            ->has(EquipmentName::factory()->state(['name' => 'Монітор пацієнта']), 'names')
            ->create(['status' => EquipmentStatus::INACTIVE]);
        $equipment = Equipment::factory()->for($this->division)->create(['parent_id' => $inactiveParent->id]);

        $this->viewPage($equipment)->assertSeeHtml('value="Монітор пацієнта"');
    }

    /**
     * Getting the equipment from eHealth again stores what eHealth returns, and the open page shows it at once: here
     * the equipment was moved to another division.
     *
     * @return void
     */
    public function test_synced_equipment_is_stored_and_shown_on_the_page(): void
    {
        $recorder = Employee::factory()->for($this->division)->create(['employee_type' => Role::OWNER->value]);
        $equipment = Equipment::factory()->for($this->division)->create(['recorder' => $recorder->id]);
        $newDivision = Division::factory()->for($this->legalEntity)->create(['name' => 'Хірургічне відділення']);
        $eHealth = EquipmentApiFake::respond(200, [
            'data' => $this->ehealthStoredEquipment($equipment, $recorder, ['division_id' => $newDivision->uuid]),
        ]);

        $this->viewPage($equipment)
            ->call('sync')
            ->assertSeeHtml('value="Хірургічне відділення"')
            ->assertDontSeeHtml('value="' . e($this->division->name) . '"');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame('GET', $eHealth->receivedRequests[0]->method());
        $this->assertStringEndsWith("/api/equipment/$equipment->uuid", $eHealth->receivedRequests[0]->url());

        $this->assertSame($newDivision->id, $equipment->refresh()->divisionId);
    }

    /**
     * Create the legal entity with a division and its owner, and cache the dictionaries the page uses, with a type
     * deactivated after equipment was registered with it.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->create();
        $this->division = Division::factory()->for($this->legalEntity)->create(['name' => 'Амбулаторія загальної практики']);
        $this->owner = $this->userWithRole($this->legalEntity, Role::OWNER);

        $this->mockEquipmentDictionaries([
            'device_definition_classification_type' => ['53307' => 'Глюкоза IVD, реагент'],
        ]);
    }

    /**
     * Page of the equipment opened by the owner, with the equipment read from the database as the route reads it.
     *
     * @param  Equipment  $equipment
     * @return Testable
     */
    private function viewPage(Equipment $equipment): Testable
    {
        return Livewire::actingAs($this->owner)
            ->test(EquipmentView::class, ['legalEntity' => $this->legalEntity, 'equipment' => $equipment->fresh()]);
    }
}
