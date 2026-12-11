<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of party verifications.
 * Each item has the same structure as a single party verification response, so it is wrapped as PartyVerificationDetails.
 *
 * @extends Collection<int, PartyVerificationDetails>
 */
class PartyVerificationGetMany extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn (array|PartyVerificationDetails $item): PartyVerificationDetails => $item instanceof PartyVerificationDetails
                ? $item
                : new PartyVerificationDetails($item),
            $this->items
        );
    }
}
