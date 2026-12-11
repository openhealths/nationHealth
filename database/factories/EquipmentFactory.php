<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Models\Division;
use App\Models\Equipment;
use App\Models\EquipmentName;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Equipment>
 */
class EquipmentFactory extends Factory
{
    /**
     * Define the model's default state: active, available equipment registered in eHealth in a division of its legal
     * entity, of a type that doesn't require a serial number.
     *
     * @return array
     */
    public function definition(): array
    {
        return [
            'uuid' => $this->faker->uuid(),
            'division_id' => Division::factory(),
            'legal_entity_id' => static fn(array $attributes): ?int => Division::whereKey($attributes['division_id'])->value('legal_entity_id'),
            'type' => '30221',
            'serial_number' => $this->faker->bothify('SN-####-????'),
            'status' => Status::ACTIVE,
            'availability_status' => AvailabilityStatus::AVAILABLE,
            'ehealth_inserted_at' => $this->faker->dateTimeBetween('-2 years', '-1 year'),
            'ehealth_inserted_by' => $this->faker->uuid(),
            'ehealth_updated_at' => $this->faker->dateTimeBetween('-1 year'),
            'ehealth_updated_by' => $this->faker->uuid(),
        ];
    }

    /**
     * Give the equipment a name unless the test gave its own, since eHealth registers equipment with at least one.
     *
     * @return static
     */
    public function configure(): static
    {
        return $this->afterCreating(static function (Equipment $equipment): void {
            if ($equipment->names()->doesntExist()) {
                EquipmentName::factory()->create(['equipment_id' => $equipment->id]);
            }
        });
    }

    /**
     * Draft saved locally and not sent to eHealth yet, so it has no eHealth ID and no eHealth history.
     *
     * @return static
     */
    public function draft(): static
    {
        return $this->state([
            'uuid' => null,
            'status' => Status::DRAFT,
            'ehealth_inserted_at' => null,
            'ehealth_inserted_by' => null,
            'ehealth_updated_at' => null,
            'ehealth_updated_by' => null,
        ]);
    }
}
