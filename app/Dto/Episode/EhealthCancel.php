<?php

declare(strict_types=1);

namespace App\Dto\Episode;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Livewire\Episode\Forms\EpisodeCancellationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Episode cancel payload in the format expected by the eHealth API: the reason and the explanation behind it.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: EpisodeCancellationForm::class)]
class EhealthCancel
{
    use EhealthMapping;

    #[Map(source: 'cancellationReason', transform: [self::class, 'statusReason'])]
    public CodeableConceptEhealth $statusReason;

    public ?string $explanatoryLetter = null;

    /**
     * Cancellation reason code from the form as a codeable concept of the cancellation reasons dictionary.
     *
     * @param  string  $cancellationReason
     * @return CodeableConceptEhealth|null
     */
    public static function statusReason(string $cancellationReason): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::fromDictionaryCode('eHealth/cancellation_reasons', $cancellationReason);
    }
}
