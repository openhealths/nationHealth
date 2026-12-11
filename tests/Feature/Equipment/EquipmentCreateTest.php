<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Enums\User\Role;
use App\Livewire\Equipment\EquipmentCreate;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Equipment;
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
 * Creating equipment: the checks made before the request and sending it to eHealth.
 *
 * Only what lies outside the application is faked: eHealth answers through a stubbed HTTP client, and the
 * dictionaries, which the application downloads from eHealth, are put straight into the cache it reads them from.
 * Authorization, validation and the database stay real.
 */
class EquipmentCreateTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesEquipmentTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Legal entity the user works in.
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
     * Owner of the legal entity, allowed to create equipment.
     *
     * @var User
     */
    private User $owner;

    /**
     * The owner's employee record, which registers the equipment.
     *
     * @var Employee
     */
    private Employee $ownerEmployee;

    /**
     * The entered data is sent to eHealth as active and available equipment recorded by the user's employee, and the
     * equipment eHealth returns is stored with its local division and recorder.
     *
     * @return void
     */
    public function test_equipment_is_sent_to_ehealth_and_stored(): void
    {
        $uuid = $this->faker->uuid();
        $eHealth = EquipmentApiFake::respond(201, [
            'data' => $this->ehealthEquipment($this->legalEntity, $this->ownerEmployee, [
                'id' => $uuid,
                'division_id' => $this->division->uuid,
                'inventory_number' => 'INV-7',
            ]),
        ]);

        $this->filledForm()
            ->set('form.inventoryNumber', 'INV-7')
            ->call('create')
            ->assertHasNoErrors()
            ->assertRedirectToRoute('equipment.index', [$this->legalEntity]);

        $this->assertCount(1, $eHealth->receivedRequests);
        $request = $eHealth->receivedRequests[0];
        $this->assertSame('POST', $request->method());
        $this->assertStringEndsWith('/api/equipment', $request->url());
        $this->assertEquals([
            'names' => [['name' => 'Глюкометр', 'type' => 'registered']],
            'type' => '30221',
            'serial_number' => 'SN-0001',
            'status' => 'active',
            'availability_status' => 'available',
            'recorder' => $this->ownerEmployee->uuid,
            'division_id' => $this->division->uuid,
            'inventory_number' => 'INV-7',
        ], $request->data());

        $equipment = Equipment::whereUuid($uuid)->firstOrFail();
        $this->assertSame($this->legalEntity->id, $equipment->legalEntityId);
        $this->assertSame($this->division->id, $equipment->divisionId);
        $this->assertSame($this->ownerEmployee->id, $equipment->getAttribute('recorder'));
        $this->assertSame(Status::ACTIVE, $equipment->status);
        $this->assertSame(AvailabilityStatus::AVAILABLE, $equipment->availabilityStatus);
        $this->assertSame(['Глюкометр'], $equipment->names->pluck('name')->all());
    }

    /**
     * Equipment types and whether equipment of the type is sent without a serial number.
     *
     * @return array
     */
    public static function typesWithoutSerialNumber(): array
    {
        return [
            'type listed as requiring a serial number' => ['Z1203010502', false],
            'other type' => ['30221', true],
        ];
    }

    /**
     * The serial number is required only for the types the configuration lists; without it equipment of such a type
     * is not sent.
     *
     * @param  string  $type
     * @param  bool  $isSent
     * @return void
     */
    #[DataProvider('typesWithoutSerialNumber')]
    public function test_serial_number_is_required_only_for_listed_types(string $type, bool $isSent): void
    {
        $eHealth = EquipmentApiFake::respond(201, [
            'data' => $this->ehealthEquipment($this->legalEntity, $this->ownerEmployee, ['type' => $type, 'serial_number' => null]),
        ]);

        $createPage = $this->filledForm()
            ->set('form.type', $type)
            ->set('form.serialNumber', null)
            ->call('create');

        if ($isSent) {
            $createPage->assertHasNoErrors();
            $this->assertCount(1, $eHealth->receivedRequests);
            $this->assertArrayNotHasKey('serial_number', $eHealth->receivedRequests[0]->data());
        } else {
            $createPage->assertHasErrors('form.serialNumber')->assertNoRedirect();
            $this->assertSame([], $eHealth->receivedRequests);
            $this->assertDatabaseCount('equipments', 0);
        }
    }

    /**
     * Statuses of equipment already holding the inventory number, and whether the number can be used again.
     *
     * @return array
     */
    public static function inventoryNumberHolders(): array
    {
        return [
            'active equipment' => [Status::ACTIVE, false],
            'inactive equipment' => [Status::INACTIVE, true],
        ];
    }

    /**
     * An inventory number is unique among the equipment of the legal entity that is not inactive: a number in use is
     * not sent, while the number of inactive equipment can be given again.
     *
     * @param  Status  $holderStatus
     * @param  bool  $isSent
     * @return void
     */
    #[DataProvider('inventoryNumberHolders')]
    public function test_inventory_number_of_equipment_that_is_not_inactive_cannot_be_used_again(Status $holderStatus, bool $isSent): void
    {
        Equipment::factory()->for($this->division)->create(['inventory_number' => 'INV-7', 'status' => $holderStatus]);
        $eHealth = EquipmentApiFake::respond(201, [
            'data' => $this->ehealthEquipment($this->legalEntity, $this->ownerEmployee, ['inventory_number' => 'INV-7']),
        ]);

        $createPage = $this->filledForm()
            ->set('form.inventoryNumber', 'INV-7')
            ->call('create');

        if ($isSent) {
            $createPage->assertHasNoErrors();
            $this->assertCount(1, $eHealth->receivedRequests);
        } else {
            $createPage->assertHasErrors('form.inventoryNumber')->assertNoRedirect();
            $this->assertSame([], $eHealth->receivedRequests);
        }
    }

    /**
     * A draft is stored locally without an eHealth ID, and nothing is sent to eHealth.
     *
     * @return void
     */
    public function test_draft_is_stored_without_sending(): void
    {
        $eHealth = EquipmentApiFake::respond(201, ['data' => $this->ehealthEquipment($this->legalEntity, $this->ownerEmployee)]);

        $this->filledForm()
            ->call('createLocally')
            ->assertHasNoErrors()
            ->assertRedirectToRoute('equipment.index', [$this->legalEntity]);

        $this->assertSame([], $eHealth->receivedRequests);

        $draft = Equipment::sole();
        $this->assertNull($draft->uuid);
        $this->assertSame(Status::DRAFT, $draft->status);
        $this->assertSame($this->division->id, $draft->divisionId);
        $this->assertSame(['Глюкометр'], $draft->names->pluck('name')->all());
    }

    /**
     * Ways eHealth fails the request.
     *
     * @return array
     */
    public static function ehealthFailures(): array
    {
        return [
            'eHealth rejects the request' => [
                static fn(): EquipmentApiFake => EquipmentApiFake::respond(500, ['error' => ['message' => 'Internal server error']]),
            ],
            'eHealth is unreachable' => [
                static fn(): EquipmentApiFake => EquipmentApiFake::unreachable(),
            ],
        ];
    }

    /**
     * When eHealth rejects the request or can't be reached, nothing is stored and the user stays on the form.
     *
     * @param  Closure  $fakeEHealth
     * @return void
     */
    #[DataProvider('ehealthFailures')]
    public function test_failed_ehealth_request_stores_nothing(Closure $fakeEHealth): void
    {
        $fakeEHealth();

        $this->filledForm()
            ->call('create')
            ->assertNoRedirect();

        $this->assertDatabaseCount('equipments', 0);
    }

    /**
     * A response that fails validation is not stored.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_stores_nothing(): void
    {
        $invalidEquipment = $this->ehealthEquipment($this->legalEntity, $this->ownerEmployee);
        unset($invalidEquipment['status']);

        EquipmentApiFake::respond(201, ['data' => $invalidEquipment]);

        $this->filledForm()
            ->call('create')
            ->assertNoRedirect();

        $this->assertDatabaseCount('equipments', 0);
    }

    /**
     * A doctor holds the write scope but has no right to create equipment, and is stopped before the form is even
     * validated, so nothing is sent or stored.
     *
     * @return void
     */
    public function test_user_without_permission_cannot_create_equipment(): void
    {
        $doctor = $this->userWithRole($this->legalEntity, Role::DOCTOR);
        $eHealth = EquipmentApiFake::respond(201, ['data' => $this->ehealthEquipment($this->legalEntity, $this->ownerEmployee)]);

        $this->filledForm($doctor)
            ->call('create')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertSame([], $eHealth->receivedRequests);
        $this->assertDatabaseCount('equipments', 0);
    }

    /**
     * Create the legal entity with a division and its owner, whose employee record registers the equipment, and
     * cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = LegalEntity::factory()->create();
        $this->division = Division::factory()->for($this->legalEntity)->create();

        $this->owner = $this->userWithRole($this->legalEntity, Role::OWNER);
        $this->ownerEmployee = Employee::factory()->for($this->division)->create(['employee_type' => Role::OWNER->value]);
        $this->owner->employees()->attach($this->ownerEmployee);

        $this->mockEquipmentDictionaries();
    }

    /**
     * Create page opened by the given user, the owner by default, with a named glucometer placed in the division.
     *
     * @param  User|null  $user
     * @return Testable
     */
    private function filledForm(?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->owner)
            ->test(EquipmentCreate::class, ['legalEntity' => $this->legalEntity])
            ->set('form.names', [['name' => 'Глюкометр', 'type' => 'registered']])
            ->set('form.type', '30221')
            ->set('form.serialNumber', 'SN-0001')
            ->set('form.divisionId', $this->division->uuid);
    }
}
