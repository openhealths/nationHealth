<?php

declare(strict_types=1);

namespace App\Dto\Transform\Model;

use App\Classes\eHealth\Api\Responses\Collections\EhealthIdentifier;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Identifier\Model as IdentifierModel;
use App\Enums\ResourceType;
use Symfony\Component\ObjectMapper\TransformCallableInterface;

class CompositionIdentifier implements TransformCallableInterface
{
    public function __construct(
        protected readonly ResourceType $fallback,
        protected readonly ?string $defaultFrom = null,
    ) {}

    /** @param EhealthIdentifier|null $value */
    public function __invoke(mixed $value, object $source, ?object $target): ?IdentifierModel
    {
        if (empty($value['value'])) {
            return $this->defaultFrom ? $target?->{$this->defaultFrom} : null;
        }
        if ($value->get('type')?->has('coding')) {
            return objectMapper()->map($value, IdentifierModel::class);
        }
        $type = $this->fallback;
        if ($type === ResourceType::PERSON && $target instanceof CompositionData && $target->prepersonUuid === $value['value']) {
            $type = ResourceType::PREPERSON;
        }

        // A new identifier needs coding even when eHealth supplied only a UUID or a label.
        $identifier = new EhealthIdentifier([
            'value' => $value['value'],
            'type' => ['coding' => [['code' => $type->value]]] + ($value->get('type')?->only('text')->all() ?? []),
        ]);

        return objectMapper()->map($identifier, IdentifierModel::class);
    }
}
