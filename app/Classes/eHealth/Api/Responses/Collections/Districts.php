<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * District response records wrapped for DTO mapping.
 *
 * @extends Collection<int, DistrictDetails>
 */
class Districts extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|DistrictDetails $item): DistrictDetails => $item instanceof DistrictDetails
                ? $item
                : new DistrictDetails($item),
            $this->items,
        );
    }
}
