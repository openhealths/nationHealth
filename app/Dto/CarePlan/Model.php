<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\LocalDateTime;
use App\Enums\CarePlanStatus;
use App\Livewire\CarePlan\Forms\CarePlanForm;
use App\Models\CarePlan;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Care plan form mapped to database attributes, which are then mapped to the care plan model.
 * Every property stored on the care plan has its own #[Map], since Eloquent attributes are not declared properties
 * and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The concepts, the references and the period are mapped from the form only, since they are stored as related records.
 * The form has no status, so the care plan keeps the draft status.
 */
#[Map(target: CarePlan::class, source: CarePlanForm::class)]
class Model
{
    #[Map]
    public string $uuid;

    #[Map(if: new TargetClass(CarePlan::class))]
    public string $status = CarePlanStatus::DRAFT->value;

    #[Map]
    public string $intent;

    #[Map]
    public string $title;

    #[Map]
    public ?string $context = null;

    #[Map]
    public ?string $description = null;

    #[Map]
    public ?string $note = null;

    /** @var list<array{coding: list<array{system: string, code: string}>, text?: string}> */
    #[Map]
    public array $addresses = [];

    #[Map(source: 'category', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'category'])]
    public CodeableConceptModel $categoryConcept;

    #[Map(source: 'termsOfService', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'termsOfService'])]
    public CodeableConceptModel $termsOfServiceConcept;

    #[Map(source: 'authorUuid', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'employee'])]
    public ReferenceModel $authorReference;

    #[Map(source: 'patientUuid', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'patient'])]
    public ReferenceModel $subjectReference;

    #[Map(source: 'encounter', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'encounter'])]
    public ReferenceModel $encounterIdentifier;

    #[Map(source: 'legalEntityUuid', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'legalEntity'])]
    public ReferenceModel $managingOrganization;

    /** @var list<ReferenceModel> */
    #[Map(source: 'episodes', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'episodesOfCare'])]
    public array $supportingInfoReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: 'coAuthors', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'employees'])]
    public array $contributors = [];

    #[Map(source: 'periodStart', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'periodStart'])]
    public string $periodStart;

    #[Map(source: 'periodEnd', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'periodEnd'])]
    public ?string $periodEnd = null;

    /**
     * Care plan category code from the form as a codeable concept of the care plan categories dictionary.
     *
     * @param  string  $category
     * @return CodeableConceptModel|null
     */
    public static function category(string $category): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'eHealth/care_plan_categories', 'code' => $category]]]);
    }

    /**
     * Terms of service code from the form as a codeable concept of the providing condition dictionary.
     *
     * @param  string  $termsOfService
     * @return CodeableConceptModel|null
     */
    public static function termsOfService(string $termsOfService): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'PROVIDING_CONDITION', 'code' => $termsOfService]]]);
    }

    /**
     * Start date and time from the form as an ISO 8601 date-time in UTC.
     * The time is read from the form, since a transform receives the source along with the mapped value.
     *
     * @param  string  $periodStart
     * @param  CarePlanForm  $form
     * @return string
     */
    public static function periodStart(string $periodStart, CarePlanForm $form): string
    {
        return LocalDateTime::toUtc($periodStart, $form->periodStartTime);
    }

    /**
     * End of the end date from the form as an ISO 8601 date-time in UTC, null when no end is given.
     *
     * @param  string  $periodEnd
     * @return string|null
     */
    public static function periodEnd(string $periodEnd): ?string
    {
        return $periodEnd === '' ? null : LocalDateTime::toUtc($periodEnd, '23:59:59');
    }
}
