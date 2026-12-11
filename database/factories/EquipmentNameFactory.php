<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Equipment\Type;
use App\Models\EquipmentName;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Name of equipment, created through its equipment.
 *
 * @extends Factory<EquipmentName>
 */
class EquipmentNameFactory extends Factory
{
    /**
     * Define the model's default state: the registered name.
     *
     * @return array
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->words(3, true),
            'type' => Type::REGISTERED,
        ];
    }
}
