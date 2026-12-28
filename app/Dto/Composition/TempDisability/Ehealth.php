<?php

declare(strict_types=1);

namespace App\Dto\Composition\TempDisability;

use App\Dto\Composition\Ehealth as CompositionEhealth;
use App\Dto\Composition\Event\Ehealth as EventEhealth;
use App\Dto\Composition\Event\ValidityPeriod;
use App\Dto\Composition\Extension\Ehealth as ExtensionEhealth;
use App\Dto\Identifier\Ehealth as IdentifierEhealth;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Enums\Composition\CompositionExtension as Extension;
use App\Enums\Composition\CompositionType;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: CompositionTempDisabilityForm::class)]
class Ehealth extends CompositionEhealth
{
    public const CompositionType TYPE = CompositionType::TEMP_DISABILITY;

    /** @var list<EventEhealth> */
    #[Map(source: 'eventPeriodStart', transform: [self::class, 'event'])]
    public array $event;

    /** @var list<ExtensionEhealth> */
    #[Map(source: 'informWithUuid', transform: [self::class, 'extensions'])]
    public array $extension;

    /** @var array{code: string, targetIdentifier: IdentifierEhealth}|null */
    #[Map(source: 'relatesToTargetUuid', transform: [self::class, 'relation'])]
    public ?array $relatesTo = null;

    public static function event(string $start, CompositionTempDisabilityForm $form): array
    {
        return [EventEhealth::map(ValidityPeriod::event($start, $form->eventPeriodEnd))];
    }

    public static function relation(?string $uuid, CompositionTempDisabilityForm $form): ?array
    {
        // Continuation is a local prefill hint. eHealth assigns appends or transforms.
        return $uuid && $form->relatesToCode === 'replaces' ? [
            'code' => 'replaces',
            'targetIdentifier' => ReferenceEhealth::composition($uuid)->identifier,
        ] : null;
    }

    public static function extensions(?string $uuid, CompositionTempDisabilityForm $form): array
    {
        $items = self::informWith($uuid);

        if ($form->isAccident) {
            $items[] = ExtensionEhealth::map(Extension::IS_ACCIDENT, true);
        }
        if ($form->isIntoxicated) {
            $items[] = ExtensionEhealth::map(Extension::IS_INTOXICATED, true);
        }
        if ($form->isForeignTreatment) {
            $items[] = ExtensionEhealth::map(Extension::IS_FOREIGN_TREATMENT, true);
        }
        if ($form->isForceRenew) {
            $items[] = ExtensionEhealth::map(Extension::IS_FORCE_RENEW, true);
        }

        if (filled($form->treatmentViolation)) {
            $items[] = ExtensionEhealth::map(Extension::TREATMENT_VIOLATION, $form->treatmentViolation);
            $items[] = ExtensionEhealth::map(Extension::TREATMENT_VIOLATION_DATE, $form->treatmentViolationDate);
        }

        return $items;
    }
}
