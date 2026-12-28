<?php

declare(strict_types=1);

namespace App\Dto\Composition\TempDisability;

use App\Dto\Transform\LocalDateTime;
use Symfony\Component\ObjectMapper\Attribute\Map;

abstract class Details
{
    #[Map(source: '[category].value')]
    public string $category;

    #[Map(source: '[eventPeriodStartDate]')]
    public string $eventPeriodStart;

    #[Map(source: '[eventPeriodEndDate]')]
    public string $eventPeriodEnd;

    #[Map(source: '[isAccident]', transform: [self::class, 'flag'])]
    public bool $isAccident;

    #[Map(source: '[isIntoxicated]', transform: [self::class, 'flag'])]
    public bool $isIntoxicated;

    #[Map(source: '[isForeignTreatment]', transform: [self::class, 'flag'])]
    public bool $isForeignTreatment;

    #[Map(source: '[isForceRenew]', transform: [self::class, 'flag'])]
    public bool $isForceRenew;

    public ?string $treatmentViolation = null;

    #[Map(source: '[treatmentViolationDate]', transform: [LocalDateTime::class, 'toFormDate'])]
    public ?string $treatmentViolationDate = null;

    public static function flag(?bool $value): bool
    {
        return (bool) $value;
    }
}
