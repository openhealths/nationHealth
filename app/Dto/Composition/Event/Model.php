<?php

declare(strict_types=1);

namespace App\Dto\Composition\Event;

use App\Classes\eHealth\Api\Responses\Collections\CompositionEventDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Input\FormCompositionEvent;
use App\Dto\Transform\Ehealth\DefaultCodingSystem;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: CompositionEventDetails::class, if: new SourceClass(CompositionEventDetails::class), transform: [self::class, 'providedFields'])]
#[Map(source: FormCompositionEvent::class, if: new SourceClass(FormCompositionEvent::class))]
final class Model
{
    #[Map(source: '[code?]', if: new SourceClass(CompositionEventDetails::class), transform: new DefaultCodingSystem('COMPOSITION_EVENTS'))]
    #[Map(source: '[code]', if: new SourceClass(FormCompositionEvent::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $code = null;

    /** @var array{start?: ?string, end?: ?string}|null */
    #[Map(source: '[period?]')]
    public ?array $period = null;

    /** @var array<string, true> Draft events replace both fields. Search results may omit either. */
    #[Map(if: false)]
    public private(set) array $provided = ['code' => true, 'code.coding' => true, 'period' => true];

    public static function providedFields(self $event, CompositionEventDetails $details): self
    {
        $event->provided = array_fill_keys(array_keys($details->all()), true);
        foreach (['coding', 'text'] as $key) {
            if ($details->get('code')?->has($key)) {
                $event->provided["code.$key"] = true;
            }
        }

        return $event;
    }

    public static function map(array $event): self
    {
        return objectMapper()->map(new FormCompositionEvent($event), self::class);
    }
}
