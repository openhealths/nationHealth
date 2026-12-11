<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Enums\Equipment\Type;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\EquipmentName;
use App\Models\LegalEntity;
use App\Services\Dictionary\Dictionaries\DeviceDefinitionDictionary;
use Illuminate\Support\Facades\Cache;

/**
 * Setup the equipment tests share: the dictionaries the equipment pages and the eHealth response validation read, and
 * equipment in the shape eHealth returns it. Building the response needs the WithFaker trait in the test class.
 */
trait PreparesEquipmentTests
{
    /**
     * Cache the dictionaries the equipment pages read, with no device definitions, so nothing is downloaded from
     * eHealth.
     *
     * @param  array  $inactive  Values deactivated in the dictionaries, name => [code => description]
     * @return void
     */
    protected function mockEquipmentDictionaries(array $inactive = []): void
    {
        $this->mockBasicDictionaries([
            'device_definition_classification_type' => [
                '30221' => 'Реагент швидкого тестування на глюкозу',
                'Z1203010502' => 'Апарати штучної вентиляції легень для дорослих',
            ],
            'device_name_type' => [
                'patient_reported' => 'Вказана пацієнтом',
                'registered' => 'Зареєстрована',
                'user_friendly' => 'Користувацька',
            ],
            'equipment_statuses' => [
                'active' => 'Активний',
                'inactive' => 'Неактивний',
                'entered_in_error' => 'Внесено помилково',
            ],
            'equipment_availability_statuses' => [
                'available' => 'Доступний',
                'damaged' => 'Пошкоджений',
                'destroyed' => 'Не підлягає відновленню',
                'lost' => 'Відсутній',
            ],
            'equipment_status_reasons' => ['typo' => 'Механічна помилка'],
            'device_properties' => ['default' => 'Значення за замовчуванням'],
        ], $inactive);

        Cache::put(DeviceDefinitionDictionary::KEY, [], now()->addDay());
        Cache::put(DeviceDefinitionDictionary::KEY . ':fresh', true, now()->addDay());
    }

    /**
     * Active, available equipment of the legal entity recorded by the employee, in the shape eHealth returns
     * equipment, unless overridden.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Employee  $recorder
     * @param  array  $overrides
     * @return array
     */
    protected function ehealthEquipment(LegalEntity $legalEntity, Employee $recorder, array $overrides = []): array
    {
        return array_replace([
            'id' => $this->faker->uuid(),
            'names' => [['name' => 'Глюкометр', 'type' => Type::REGISTERED->value]],
            'type' => '30221',
            'serial_number' => 'SN-0001',
            'status' => Status::ACTIVE->value,
            'availability_status' => AvailabilityStatus::AVAILABLE->value,
            'recorder' => $recorder->uuid,
            'legal_entity_id' => $legalEntity->uuid,
            'division_id' => null,
            'parent_id' => null,
            'error_reason' => null,
            'inserted_at' => '2026-01-01T00:00:00.000000Z',
            'inserted_by' => $this->faker->uuid(),
            'updated_at' => '2026-10-20T10:00:00.000000Z',
            'updated_by' => $this->faker->uuid(),
        ], $overrides);
    }

    /**
     * The stored equipment in the shape eHealth returns it, unless overridden.
     *
     * @param  Equipment  $equipment
     * @param  Employee  $recorder
     * @param  array  $overrides
     * @return array
     */
    protected function ehealthStoredEquipment(Equipment $equipment, Employee $recorder, array $overrides = []): array
    {
        return $this->ehealthEquipment($equipment->legalEntity, $recorder, [
            'id' => $equipment->uuid,
            'names' => $equipment->names
                ->map(static fn(EquipmentName $name): array => ['name' => $name->name, 'type' => $name->type->value])
                ->all(),
            'type' => $equipment->type,
            'serial_number' => $equipment->serialNumber,
            'status' => $equipment->status->value,
            'availability_status' => $equipment->availabilityStatus->value,
            'division_id' => $equipment->division?->uuid,
            ...$overrides,
        ]);
    }
}
