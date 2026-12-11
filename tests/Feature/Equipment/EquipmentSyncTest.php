<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Livewire\Equipment\EquipmentIndex;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\EquipmentName;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\WithFaker;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Synchronizing the equipment of the legal entity from the list page: the equipment eHealth returns is stored as
 * eHealth returns it, linked to the local division, recorder and parent.
 *
 * Only eHealth is faked, answering with a single page of the list. The tests go in through the page and check the
 * database, so they fail only when what is stored changes.
 */
class EquipmentSyncTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEquipmentTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Legal entity whose divisions, healthcare services and employees are already synchronized, as the equipment
     * synchronization requires.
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
     * Employee who registered the equipment.
     *
     * @var Employee
     */
    private Employee $recorder;

    /**
     * Equipment is stored with every field eHealth returned, linked to the local division and recorder, and the
     * synchronization is completed.
     *
     * @return void
     */
    public function test_equipment_is_stored_as_ehealth_returns_it(): void
    {
        $uuid = $this->faker->uuid();
        $insertedBy = $this->faker->uuid();
        $updatedBy = $this->faker->uuid();
        $eHealth = EquipmentApiFake::respond(200, $this->ehealthList([
            $this->ehealthEquipment($this->legalEntity, $this->recorder, [
                'id' => $uuid,
                'names' => [
                    ['name' => 'Глюкометр', 'type' => 'registered'],
                    ['name' => 'Глюкометр у процедурній', 'type' => 'user_friendly'],
                ],
                'type' => 'Z1203010502',
                'serial_number' => 'SN-0042',
                'inventory_number' => 'INV-42',
                'status' => Status::ACTIVE->value,
                'availability_status' => AvailabilityStatus::DAMAGED->value,
                'division_id' => $this->division->uuid,
                'inserted_at' => '2026-01-01T22:30:00.000000Z',
                'inserted_by' => $insertedBy,
                'updated_at' => '2026-10-20T10:00:00.000000Z',
                'updated_by' => $updatedBy,
            ]),
        ]));

        $this->listPage()->call('sync');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame('GET', $eHealth->receivedRequests[0]->method());

        $equipment = Equipment::whereUuid($uuid)->sole();
        $this->assertSame($this->legalEntity->id, $equipment->legalEntityId);
        $this->assertSame($this->division->id, $equipment->divisionId);
        $this->assertSame($this->recorder->id, $equipment->getAttribute('recorder'));
        $this->assertSame('Z1203010502', $equipment->type);
        $this->assertSame('SN-0042', $equipment->serialNumber);
        $this->assertSame('INV-42', $equipment->inventoryNumber);
        $this->assertSame(Status::ACTIVE, $equipment->status);
        $this->assertSame(AvailabilityStatus::DAMAGED, $equipment->availabilityStatus);
        $this->assertSame(
            [['Глюкометр', 'registered'], ['Глюкометр у процедурній', 'user_friendly']],
            $equipment->names()
                ->orderBy('id')
                ->get()
                ->map(static fn(EquipmentName $name): array => [$name->name, $name->type->value])
                ->all(),
        );
        $this->assertEquals(CarbonImmutable::parse('2026-01-01T22:30:00Z'), $equipment->ehealthInsertedAt);
        $this->assertSame($insertedBy, $equipment->ehealthInsertedBy);
        $this->assertEquals(CarbonImmutable::parse('2026-10-20T10:00:00Z'), $equipment->ehealthUpdatedAt);
        $this->assertSame($updatedBy, $equipment->ehealthUpdatedBy);

        $this->assertSame(
            JobStatus::COMPLETED->value,
            $this->legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EQUIPMENT),
        );
    }

    /**
     * Stored equipment is updated in place with what eHealth returns, and its names are replaced by those eHealth
     * returned.
     *
     * @return void
     */
    public function test_stored_equipment_is_updated_with_what_ehealth_returns(): void
    {
        $equipment = Equipment::factory()->for($this->division)->create(['recorder' => $this->recorder->id]);

        EquipmentApiFake::respond(200, $this->ehealthList([
            $this->ehealthStoredEquipment($equipment, $this->recorder, [
                'names' => [['name' => 'Новий глюкометр', 'type' => 'registered']],
                'status' => Status::INACTIVE->value,
                'availability_status' => AvailabilityStatus::LOST->value,
            ]),
        ]));

        $this->listPage()->call('sync');

        $this->assertDatabaseCount('equipments', 1);
        $this->assertSame($equipment->id, Equipment::whereUuid($equipment->uuid)->value('id'));
        $equipment->refresh();
        $this->assertSame(Status::INACTIVE, $equipment->status);
        $this->assertSame(AvailabilityStatus::LOST, $equipment->availabilityStatus);
        $this->assertSame(['Новий глюкометр'], $equipment->names->pluck('name')->all());
    }

    /**
     * Equipment is linked to its parent from the same list, even when the parent comes after it.
     *
     * @return void
     */
    public function test_equipment_is_linked_to_its_parent_listed_after_it(): void
    {
        $childUuid = $this->faker->uuid();
        $parentUuid = $this->faker->uuid();

        EquipmentApiFake::respond(200, $this->ehealthList([
            $this->ehealthEquipment($this->legalEntity, $this->recorder, ['id' => $childUuid, 'parent_id' => $parentUuid]),
            $this->ehealthEquipment($this->legalEntity, $this->recorder, ['id' => $parentUuid]),
        ]));

        $this->listPage()->call('sync');

        $parent = Equipment::whereUuid($parentUuid)->sole();
        $child = Equipment::whereUuid($childUuid)->sole();

        $this->assertSame($parent->id, $child->parentId);
    }

    /**
     * A list that fails validation is not stored, and the synchronization isn't completed.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_stores_nothing(): void
    {
        $invalidEquipment = $this->ehealthEquipment($this->legalEntity, $this->recorder);
        unset($invalidEquipment['status']);

        EquipmentApiFake::respond(200, $this->ehealthList([$invalidEquipment]));

        $this->listPage()->call('sync');

        $this->assertDatabaseCount('equipments', 0);
        $this->assertNotSame(
            JobStatus::COMPLETED->value,
            $this->legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EQUIPMENT),
        );
    }

    /**
     * Equipment in a division that is not synchronized yet fails the page: nothing of it is stored, not even the
     * equipment of a known division that comes before it, and the synchronization isn't completed.
     *
     * @return void
     */
    public function test_equipment_of_unsynchronized_division_fails_the_synchronization(): void
    {
        EquipmentApiFake::respond(200, $this->ehealthList([
            $this->ehealthEquipment($this->legalEntity, $this->recorder, ['division_id' => $this->division->uuid]),
            $this->ehealthEquipment($this->legalEntity, $this->recorder, ['division_id' => $this->faker->uuid()]),
        ]));

        $this->listPage()->call('sync');

        $this->assertDatabaseCount('equipments', 0);
        $this->assertNotSame(
            JobStatus::COMPLETED->value,
            $this->legalEntity->refresh()->getEntityStatus(LegalEntity::ENTITY_EQUIPMENT),
        );
    }

    /**
     * Create the legal entity with its divisions, healthcare services and employees synchronized, a division and an
     * employee who registers the equipment, and cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->synced()->create([
            'hcs_sync_status' => JobStatus::COMPLETED->value,
            'employee_sync_status' => JobStatus::COMPLETED->value,
        ]);
        $this->division = Division::factory()->for($this->legalEntity)->create();
        $this->recorder = Employee::factory()->for($this->division)->create(['employee_type' => Role::OWNER->value]);

        $this->mockEquipmentDictionaries();
    }

    /**
     * List page opened by the owner.
     *
     * @return Testable
     */
    private function listPage(): Testable
    {
        return Livewire::actingAs($this->userWithRole($this->legalEntity, Role::OWNER))
            ->test(EquipmentIndex::class, ['legalEntity' => $this->legalEntity]);
    }

    /**
     * A single page of the equipment list in the shape eHealth returns it.
     *
     * @param  array  $equipments
     * @return array
     */
    private function ehealthList(array $equipments): array
    {
        return [
            'data' => $equipments,
            'paging' => [
                'page_number' => 1,
                'page_size' => 50,
                'total_entries' => count($equipments),
                'total_pages' => 1,
            ],
        ];
    }
}
