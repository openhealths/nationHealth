<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated composition search results, each wrapped as CompositionDetails.
 *
 * @extends Collection<int, CompositionDetails>
 */
class CompositionGetMany extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|CompositionDetails $item): CompositionDetails => $item instanceof CompositionDetails
                ? $item
                : new CompositionDetails($item),
            $this->items,
        );
    }
}
