<?php

declare(strict_types=1);

namespace App\Dto\Composition\TempDisability;

use App\Models\MedicalEvents\Sql\Composition;
use Symfony\Component\ObjectMapper\Attribute\Map;

/** The prior conclusion supplies details, never the new encounter, author or authentication method. */
#[Map(source: Composition::class)]
class Form extends Details
{
    #[Map(source: '[uuid]')]
    public string $relatesToTargetUuid;

    #[Map(source: '[sectionFocusUuid]', transform: [self::class, 'focus'])]
    public string $sectionFocusUuid;

    /** After identification the old preperson must not be reused as a caregiver. */
    public static function focus(?string $uuid, Composition $previous): string
    {
        return $uuid === $previous->subjectUuid ? '' : ($uuid ?? '');
    }
}
