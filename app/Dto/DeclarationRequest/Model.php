<?php

declare(strict_types=1);

namespace App\Dto\DeclarationRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestDetails;
use App\Dto\Declaration\Model as DeclarationData;
use App\Enums\Declaration\RequestStatus;
use App\Enums\JobStatus;
use App\Livewire\Declaration\Forms\DeclarationForm;
use App\Models\DeclarationRequest;
use App\Models\Division as DivisionModel;
use App\Models\Employee\Employee as EmployeeModel;
use App\Models\Person\Person as PersonModel;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Maps declaration request form data to model attributes.
 */
#[Map(source: DeclarationRequestDetails::class)]
#[Map(source: DeclarationForm::class)]
#[Map(source: ModelReorganization::class)]
#[Map(target: DeclarationRequest::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $uuid = null;

    #[Map(source: '[person_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'personId', if: new SourceClass(DeclarationForm::class))]
    #[Map(target: 'personId', if: new TargetClass(Ehealth::class))]
    public ?string $personUuid = null;

    #[Map(source: '[employee_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'employeeId', if: new SourceClass(DeclarationForm::class))]
    #[Map(target: 'employeeId', if: new TargetClass(Ehealth::class))]
    public ?string $employeeUuid = null;

    #[Map(source: '[division_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'divisionId', if: new SourceClass(DeclarationForm::class))]
    #[Map(target: 'divisionId', if: new TargetClass(Ehealth::class))]
    public ?string $divisionUuid = null;

    #[Map(source: '[person_local_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'personId', if: new SourceClass(DeclarationForm::class), transform: [self::class, 'resolvePersonId'])]
    #[Map(target: '[personId]', if: new TargetClass(DeclarationRequest::class))]
    public ?int $personId = null;

    #[Map(source: '[employee_local_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'employeeId', if: new SourceClass(DeclarationForm::class), transform: [self::class, 'resolveEmployeeId'])]
    #[Map(target: '[employeeId]', if: new TargetClass(DeclarationRequest::class))]
    public ?int $employeeId = null;

    #[Map(source: '[division_local_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'divisionId', if: new SourceClass(DeclarationForm::class), transform: [self::class, 'resolveDivisionId'])]
    #[Map(target: '[divisionId]', if: new TargetClass(DeclarationRequest::class))]
    public ?int $divisionId = null;

    #[Map(source: '[legal_entity_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    public ?string $legalEntityUuid = null;

    #[Map(source: '[authorize_with?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'authorizeWith', if: new SourceClass(DeclarationForm::class))]
    #[Map(source: 'authorizeWith', if: new SourceClass(ModelReorganization::class))]
    #[Map(target: '[authorizeWith]', if: new TargetClass(DeclarationRequest::class))]
    #[Map(target: 'authorizeWith', if: new TargetClass(Ehealth::class))]
    public ?string $authorizeWith = null;

    #[Map(source: '[parent_declaration_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(source: 'parentDeclarationId', if: new SourceClass(DeclarationForm::class))]
    #[Map(target: '[parentDeclarationUuid]', if: new TargetClass(DeclarationRequest::class))]
    #[Map(target: 'parentDeclarationId', if: new TargetClass(Ehealth::class))]
    public ?string $parentDeclarationUuid = null;

    #[Map(source: '[status]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(target: '[status]', if: new TargetClass(DeclarationRequest::class))]
    public string $status = RequestStatus::DRAFT->value;

    #[Map(source: '[legal_entity_local_id?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(target: '[legalEntityId]', if: new TargetClass(DeclarationRequest::class), transform: [self::class, 'resolveLegalEntityId'])]
    public ?int $legalEntityId = null;

    #[Map(source: '[declaration_number?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $declarationNumber = null;

    #[Map(source: '[start_date?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $startDate = null;

    #[Map(source: '[end_date?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $endDate = null;

    #[Map(source: '[channel?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $channel = null;

    #[Map(source: '[status_reason?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $statusReason = null;

    #[Map(source: '[current_declaration_count?]', if: new SourceClass(DeclarationRequestDetails::class), transform: [self::class, 'nullableInt'])]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?int $currentDeclarationCount = null;

    #[Map(source: '[system_declaration_limit?]', if: new SourceClass(DeclarationRequestDetails::class), transform: [self::class, 'nullableInt'])]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?int $systemDeclarationLimit = null;

    #[Map(source: '[data_to_be_signed?]', if: new SourceClass(DeclarationRequestDetails::class))]
    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?array $dataToBeSigned = null;

    #[Map(if: new TargetClass(DeclarationRequest::class))]
    public ?string $syncStatus = null;

    public static function resolvePersonId(string $uuid): ?int
    {
        $id = PersonModel::whereUuid($uuid)->value('id');

        return $id === null ? null : (int) $id;
    }

    public static function resolveEmployeeId(string $uuid): int
    {
        return (int) EmployeeModel::whereUuid($uuid)
            ->pluck('id')
            ->firstOrFail();
    }

    public static function resolveDivisionId(string $uuid): ?int
    {
        if (empty($uuid)) {
            return null;
        }

        $id = DivisionModel::whereUuid($uuid)->value('id');

        return $id === null ? null : (int) $id;
    }

    public static function resolveLegalEntityId(?int $id, self $source): ?int
    {
        if ($source->uuid !== null) {
            return $id;
        }

        return $id ?? (int) legalEntity()->id;
    }

    public static function nullableInt(int|float|string|null $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    public static function fromDeclaration(DeclarationData $data): self
    {
        $request = new self();

        $request->uuid = $data->declarationRequestUuid;
        $request->legalEntityId = $data->legalEntityId;
        $request->divisionId = $data->divisionId;
        $request->employeeId = $data->employeeId;
        $request->personId = $data->personId;
        $request->syncStatus = JobStatus::PARTIAL->value;

        return $request;
    }
}
