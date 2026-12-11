<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections\Addresses;

use Illuminate\Support\Collection;

/**
 * District response records wrapped for DTO mapping.
 *
 * @extends Collection<int, DistrictDetails>
 */
class Districts extends Collection
{
    /**
     * @param  iterable<array|DistrictDetails>|null  $items
     * @param  string|null  $regionId  The region UUID used for the scoped request.
     * @param  string|null  $region  The selected region's name from the address form.
     */
    public function __construct(?iterable $items = [], ?string $regionId = null, ?string $region = null)
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|DistrictDetails $item): DistrictDetails => $item instanceof DistrictDetails && $regionId === null && $region === null
                ? $item
                : new DistrictDetails($item, $regionId, $region),
            $this->items,
        );
    }
}
