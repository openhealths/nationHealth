<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use App\Enums\Party\VerificationDirection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Validated verification of one party with snake_case keys, as returned by eHealth.
 * Get by id, update and each item of the list return the same structure, so this one class is used for all of them.
 * The result of each known registry is wrapped as PartyVerificationSourceDetails with its registry name as the source.
 *
 * @extends Collection<string, mixed>
 */
class PartyVerificationDetails extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        if (is_array($this->get('details'))) {
            $details = array_filter(Arr::only($this->get('details'), VerificationDirection::values()));

            $this->put('details', array_map(
                static fn (string $source, array|PartyVerificationSourceDetails $sourceDetails): PartyVerificationSourceDetails => $sourceDetails instanceof PartyVerificationSourceDetails
                    ? $sourceDetails
                    : new PartyVerificationSourceDetails([...$sourceDetails, 'source' => $source]),
                array_keys($details),
                $details
            ));
        }
    }
}
