<?php

declare(strict_types=1);

namespace App\Dto\Employee;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Models\Employee\Employee;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Position attributes of Get Employee details mapped to the Employee model.
 *
 * uuid and status have no model mapping: uuid identifies the position, status is normalized by the repository.
 */
#[Map(source: EmployeeDetails::class)]
#[Map(target: Employee::class)]
class Model
{
    #[Map(source: '[uuid]', if: new SourceClass(EmployeeDetails::class))]
    public string $uuid = '';

    #[Map(source: '[status]', if: new SourceClass(EmployeeDetails::class))]
    public string $status = '';

    #[Map(source: '[position]', if: new SourceClass(EmployeeDetails::class))]
    #[Map(if: new TargetClass(Employee::class))]
    public ?string $position = null;

    #[Map(source: '[start_date]', if: new SourceClass(EmployeeDetails::class))]
    #[Map(if: new TargetClass(Employee::class))]
    public ?string $startDate = null;

    #[Map(source: '[end_date]', if: new SourceClass(EmployeeDetails::class))]
    #[Map(if: new TargetClass(Employee::class))]
    public ?string $endDate = null;

    #[Map(source: '[is_active]', if: new SourceClass(EmployeeDetails::class))]
    #[Map(if: new TargetClass(Employee::class))]
    public bool $isActive = false;
}
