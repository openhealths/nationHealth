<?php

declare(strict_types=1);

namespace App\Dto\Composition\Newborn;

use App\Dto\Composition\Ehealth as CompositionEhealth;
use App\Dto\Composition\Event\Ehealth as EventEhealth;
use App\Dto\Composition\Event\ValidityPeriod;
use App\Dto\Composition\Extension\Ehealth as ExtensionEhealth;
use App\Enums\Composition\CompositionExtension as Extension;
use App\Enums\Composition\CompositionType;
use App\Livewire\Composition\Forms\CompositionNewbornForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: CompositionNewbornForm::class)]
class Ehealth extends CompositionEhealth
{
    public const CompositionType TYPE = CompositionType::NEWBORN;

    /** @var list<EventEhealth> */
    #[Map(source: 'newbornBirthDate', transform: [self::class, 'event'])]
    public array $event;

    /** @var list<ExtensionEhealth> */
    #[Map(source: 'informWithUuid', transform: [self::class, 'extensions'])]
    public array $extension;

    public static function event(string $date): array
    {
        return [EventEhealth::map(ValidityPeriod::event($date))];
    }

    public static function extensions(?string $uuid, CompositionNewbornForm $form): array
    {
        return [
            ...self::informWith($uuid),
            ExtensionEhealth::map(Extension::NEWBORN_BIRTH_DATE, $form->newbornBirthDate),
            ExtensionEhealth::map(Extension::NEWBORN_SEX, $form->newbornSex),
        ];
    }
}
