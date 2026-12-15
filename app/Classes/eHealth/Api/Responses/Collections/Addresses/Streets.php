<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections\Addresses;

use Illuminate\Support\Collection;

/**
 * Street search records wrapped for DTO mapping.
 *
 * @extends Collection<int, StreetDetails>
 */
class Streets extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|StreetDetails $item): StreetDetails => $item instanceof StreetDetails
                ? $item
                : new StreetDetails($item),
            $this->items,
        );
    }
}
