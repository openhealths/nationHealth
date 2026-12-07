<?php

declare(strict_types=1);

namespace App\Dto\EmployeeRole;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleDetails;
use App\Models\EmployeeRole;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Validated eHealth response of an employee role mapped to model attributes, which are then mapped to the employee role model.
 * Every property stored on the employee role has a #[Map] for the model, since Eloquent attributes are not declared properties
 * and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The employee and healthcare service uuids have none, since the model links them by their ids.
 */
#[Map(source: EmployeeRoleDetails::class)]
#[Map(target: EmployeeRole::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $uuid;

    #[Map(source: '[employee_id]', if: new SourceClass(EmployeeRoleDetails::class))]
    public string $employeeUuid;

    #[Map(source: '[healthcare_service_id]', if: new SourceClass(EmployeeRoleDetails::class))]
    public string $healthcareServiceUuid;

    #[Map(source: '[start_date]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $startDate;

    #[Map(source: '[end_date]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public ?string $endDate = null;

    #[Map(source: '[status]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $status;

    #[Map(source: '[is_active]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public bool $isActive;

    #[Map(source: '[inserted_at]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $ehealthInsertedAt;

    #[Map(source: '[inserted_by]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $ehealthInsertedBy;

    #[Map(source: '[updated_at]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $ehealthUpdatedAt;

    #[Map(source: '[updated_by]', if: new SourceClass(EmployeeRoleDetails::class))]
    #[Map(if: new TargetClass(EmployeeRole::class))]
    public string $ehealthUpdatedBy;
}
