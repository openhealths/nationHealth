<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire\Employee;

use App\Casts\EHealthDateCast;
use App\Models\Relations\Speciality;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmployeeEditPrimarySpecialityDatesTest extends TestCase
{
    #[Test]
    public function ehealth_date_cast_returns_formatted_string_not_carbon(): void
    {
        $model = new Speciality();
        $cast = new EHealthDateCast();

        $value = $cast->get($model, 'attestation_date', '2020-01-15', []);

        $this->assertIsString($value);
        $this->assertSame('2020-01-15', toIsoDate($value));
    }
}
