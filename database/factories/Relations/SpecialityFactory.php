<?php

declare(strict_types=1);

namespace Database\Factories\Relations;

use App\Models\Employee\Employee;
use App\Models\Relations\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Speciality>
 */
class SpecialityFactory extends Factory
{
    /**
     * Define the model's default state: the main family doctor speciality of an employee.
     *
     * @return array
     */
    public function definition(): array
    {
        return [
            'speciality' => 'FAMILY_DOCTOR',
            'speciality_officio' => true,
            'level' => 'FIRST',
            'attestation_name' => $this->faker->company(),
            'attestation_date' => CarbonImmutable::now()->subYears(2)->toDateString(),
            'certificate_number' => $this->faker->bothify('??######'),
            'specialityable_type' => Employee::class,
            'specialityable_id' => Employee::factory(),
        ];
    }
}
