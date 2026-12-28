<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/** @extends Collection<string, mixed> */
class EhealthIdentifier extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        if (is_array($this->get('type'))) {
            $this->put('type', new EhealthCodeableConcept($this->get('type')));
        }
    }
}
