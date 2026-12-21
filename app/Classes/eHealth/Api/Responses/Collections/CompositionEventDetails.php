<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/** @extends Collection<string, mixed> */
class CompositionEventDetails extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        if (is_array($this->get('code'))) {
            $this->put('code', new EhealthCodeableConcept($this->get('code')));
        }
    }
}
