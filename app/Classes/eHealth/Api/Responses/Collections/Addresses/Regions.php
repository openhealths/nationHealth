<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections\Addresses;

use Illuminate\Support\Collection;

/**
 * Region response records wrapped for DTO mapping.
 *
 * @extends Collection<int, RegionDetails>
 */
class Regions extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|RegionDetails $item): RegionDetails => $item instanceof RegionDetails
                ? $item
                : new RegionDetails($item),
            $this->items,
        );
    }
}
