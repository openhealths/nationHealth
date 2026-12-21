<?php

declare(strict_types=1);

namespace App\Dto\Composition\Relation;

use App\Classes\eHealth\Api\Responses\Collections\CompositionRelationDetails;
use App\Dto\Identifier\Model as IdentifierModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\Model\CompositionIdentifier;
use App\Enums\ResourceType;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: CompositionRelationDetails::class, if: new SourceClass(CompositionRelationDetails::class), transform: [self::class, 'providedFields'])]
#[Map(source: CompositionTempDisabilityForm::class, if: new SourceClass(CompositionTempDisabilityForm::class))]
final class Model
{
    #[Map(source: '[code]', if: new SourceClass(CompositionRelationDetails::class))]
    #[Map(source: 'relatesToCode', if: new SourceClass(CompositionTempDisabilityForm::class))]
    public string $code;

    #[Map(source: '[targetIdentifier]', if: new SourceClass(CompositionRelationDetails::class), transform: new CompositionIdentifier(ResourceType::COMPOSITION))]
    #[Map(source: 'relatesToTargetUuid', if: new SourceClass(CompositionTempDisabilityForm::class), transform: [self::class, 'mapTargetIdentifier'])]
    public IdentifierModel $targetIdentifier;

    /** @var array<string, true> Each target can omit different fields, even after a reorder. */
    #[Map(if: false)]
    public private(set) array $provided = [
        'targetIdentifier.type.coding' => true,
        'targetIdentifier.type.text' => true,
    ];

    public static function providedFields(self $relation, CompositionRelationDetails $details): self
    {
        $relation->provided = [];
        $type = $details->get('targetIdentifier')->get('type');
        foreach (['coding', 'text'] as $key) {
            if ($type?->has($key)) {
                $relation->provided["targetIdentifier.type.$key"] = true;
            }
        }

        return $relation;
    }

    public static function mapTargetIdentifier(string $uuid): IdentifierModel
    {
        return ReferenceModel::composition($uuid)->identifier;
    }
}
