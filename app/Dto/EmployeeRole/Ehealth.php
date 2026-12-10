<?php

declare(strict_types=1);

namespace App\Dto\EmployeeRole;

use App\Dto\EhealthMapping;
use App\Livewire\EmployeeRole\Forms\EmployeeRoleForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Employee role payload in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: EmployeeRoleForm::class)]
class Ehealth
{
    use EhealthMapping;

    public string $employeeId;

    public string $healthcareServiceId;
}
