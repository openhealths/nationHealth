<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Dto\Transform\LocalDateTime;
use App\Enums\CarePlanStatus;
use App\Livewire\CarePlan\Forms\CarePlanForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Care plan create payload in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 * The form has no status, so the care plan is created as new.
 * The addressed conditions are codeable concepts already, so they are sent as the form holds them.
 */
#[Map(source: CarePlanForm::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: 'uuid')]
    public string $id;

    public string $intent;

    public string $status = CarePlanStatus::PENDING->value;

    public string $title;

    #[Map(source: 'category', transform: [self::class, 'category'])]
    public CodeableConceptEhealth $category;

    #[Map(source: 'termsOfService', transform: [self::class, 'termsOfService'])]
    public CodeableConceptEhealth $termsOfService;

    public ?string $description = null;

    public ?string $note = null;

    /** @var array{start: string, end?: string} */
    #[Map(source: 'periodStart', transform: [self::class, 'period'])]
    public array $period;

    #[Map(source: 'encounter', transform: [ReferenceEhealth::class, 'encounter'])]
    public ReferenceEhealth $encounter;

    #[Map(source: 'authorUuid', transform: [ReferenceEhealth::class, 'employee'])]
    public ReferenceEhealth $author;

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'coAuthors', transform: [ReferenceEhealth::class, 'employees'])]
    public array $contributor = [];

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'episodes', transform: [ReferenceEhealth::class, 'episodesOfCare'])]
    public array $supportingInfo = [];

    /** @var list<array{coding: list<array{system: string, code: string}>, text?: string}> */
    public array $addresses;

    /**
     * Care plan category code from the form as a codeable concept of the care plan categories dictionary.
     *
     * @param  string  $category
     * @return CodeableConceptEhealth|null
     */
    public static function category(string $category): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::map(['coding' => [['system' => 'eHealth/care_plan_categories', 'code' => $category]]]);
    }

    /**
     * Terms of service code from the form as a codeable concept of the providing condition dictionary.
     *
     * @param  string  $termsOfService
     * @return CodeableConceptEhealth|null
     */
    public static function termsOfService(string $termsOfService): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::map(['coding' => [['system' => 'PROVIDING_CONDITION', 'code' => $termsOfService]]]);
    }

    /**
     * Period dates from the form as ISO 8601 date-times in UTC. The period lasts to the end of the end date,
     * and has no end when none is given.
     * The start time and the end are read from the form, since a transform receives the source along with the mapped value.
     *
     * @param  string  $periodStart
     * @param  CarePlanForm  $form
     * @return array{start: string, end?: string}
     */
    public static function period(string $periodStart, CarePlanForm $form): array
    {
        $period = ['start' => LocalDateTime::toUtc($periodStart, $form->periodStartTime)];

        if ($form->periodEnd !== '') {
            $period['end'] = LocalDateTime::toUtc($form->periodEnd, '23:59:59');
        }

        return $period;
    }
}
