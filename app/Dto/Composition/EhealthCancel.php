<?php

declare(strict_types=1);

namespace App\Dto\Composition;

use App\Dto\CodeableConcept\Ehealth as Concept;
use App\Dto\EhealthMapping;
use App\Dto\Identifier\Ehealth as Identifier;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Livewire\Composition\Forms\CompositionCancellationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: CompositionCancellationForm::class)]
class EhealthCancel
{
    use EhealthMapping;

    #[Map(source: 'compositionUuid', transform: [self::class, 'mapIdentifier'])]
    public Identifier $identifier;

    #[Map(source: 'reason', transform: [self::class, 'reason'])]
    public Concept $reason;

    public static function mapIdentifier(string $uuid): Identifier
    {
        return ReferenceEhealth::composition($uuid)->identifier;
    }

    public static function reason(string $code, CompositionCancellationForm $form): Concept
    {
        return Concept::map([
            'coding' => [['system' => 'eHealth/composition_cancellation_reasons', 'code' => $code]],
            'text' => $form->reasonText,
        ]);
    }
}
