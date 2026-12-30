<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of declaration requests.
 *
 * @extends Collection<int, DeclarationRequestDetails>
 */
final class DeclarationRequestGetMany extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|DeclarationRequestDetails $item): DeclarationRequestDetails => $item instanceof DeclarationRequestDetails ? $item : new DeclarationRequestDetails($item),
            $this->items,
        );
    }
}
