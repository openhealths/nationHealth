<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/** @extends Collection<int, CompositionIntegrationDetails> */
class CompositionIntegrationGetMany extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|CompositionIntegrationDetails $item): CompositionIntegrationDetails => $item instanceof CompositionIntegrationDetails
                ? $item
                : new CompositionIntegrationDetails($item),
            $this->items,
        );
    }
}
