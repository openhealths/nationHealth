<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/** @extends Collection<string, mixed> */
class CompositionRelationDetails extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        if (is_array($this->get('targetIdentifier'))) {
            $this->put('targetIdentifier', new EhealthIdentifier($this->get('targetIdentifier')));
        }
    }
}
