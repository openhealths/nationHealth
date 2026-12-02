<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Settlement response records wrapped for DTO mapping.
 *
 * @extends Collection<int, SettlementDetails>
 */
class Settlements extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|SettlementDetails $item): SettlementDetails => $item instanceof SettlementDetails
                ? $item
                : new SettlementDetails($item),
            $this->items,
        );
    }
}
