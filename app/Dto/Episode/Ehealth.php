<?php

declare(strict_types=1);

namespace App\Dto\Episode;

use App\Dto\Coding\Ehealth as CodingEhealth;
use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Dto\Transform\LocalDateTime;
use App\Enums\Episode\Status;
use App\Livewire\Episode\Forms\EpisodeForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Episode create payload in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 * The form has no status, so the episode is created as active.
 */
#[Map(source: EpisodeForm::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: 'uuid')]
    public string $id;

    #[Map(source: 'typeCode', transform: [self::class, 'type'])]
    public CodingEhealth $type;

    public string $name;

    public string $status = Status::ACTIVE->value;

    #[Map(source: 'managingOrganizationId', transform: [ReferenceEhealth::class, 'legalEntity'])]
    public ReferenceEhealth $managingOrganization;

    /** @var array{start: string} */
    #[Map(source: 'startDate', transform: [self::class, 'period'])]
    public array $period;

    #[Map(source: 'careManagerId', transform: [ReferenceEhealth::class, 'employee'])]
    public ReferenceEhealth $careManager;

    /**
     * Episode type code from the form as a coding of the episode types dictionary.
     *
     * @param  string  $typeCode
     * @return CodingEhealth
     */
    public static function type(string $typeCode): CodingEhealth
    {
        return CodingEhealth::map(['system' => 'eHealth/episode_types', 'code' => $typeCode]);
    }

    /**
     * Start date and time from the form as the period start, an ISO 8601 date-time in UTC.
     * The time is read from the form, since a transform receives the source along with the mapped value.
     *
     * @param  string  $startDate
     * @param  EpisodeForm  $form
     * @return array{start: string}
     */
    public static function period(string $startDate, EpisodeForm $form): array
    {
        return ['start' => LocalDateTime::toUtc($startDate, $form->startTime)];
    }
}
