<?php

declare(strict_types=1);

namespace App\Dto\Composition\Event;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\Input\FormCompositionEvent;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: FormCompositionEvent::class)]
class Ehealth
{
    #[Map(source: '[code]', transform: [CodeableConceptEhealth::class, 'map'])]
    public CodeableConceptEhealth $code;

    /** @var array{start: string, end: ?string} The newborn period must include a null end. */
    #[Map(source: '[period]')]
    public array $period;

    public static function map(array $event): static
    {
        return objectMapper()->map(new FormCompositionEvent($event), static::class);
    }
}
