<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated composition details or one item returned by search, with the original eHealth field names.
 * References use EhealthIdentifier. Type, category and event codes use EhealthCodeableConcept.
 *
 * @extends Collection<string, mixed>
 */
class CompositionDetails extends Collection
{
    /** The complete document before wrapping nested fields, used for signing. */
    public readonly array $document;

    /**
     * @param  iterable|null  $items
     */
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->document = $this->all();

        // Older documents can contain a single object instead of a list.
        $links = $this->get('relatesTo');
        if (is_array($links)) {
            $this->put('relatesTo', collect(array_is_list($links) ? $links : [$links])->map(
                static fn(array|CompositionRelationDetails $link): CompositionRelationDetails => $link instanceof CompositionRelationDetails
                    ? $link
                    : new CompositionRelationDetails($link),
            ));
        }

        foreach (['subject', 'author', 'custodian', 'encounter', 'episodeOfCare', 'section.focus'] as $path) {
            $identifier = data_get($this->items, $path);
            if (is_array($identifier)) {
                data_set($this->items, $path, new EhealthIdentifier($identifier));
            }
        }

        foreach (['type', 'category'] as $field) {
            if (is_array($this->get($field))) {
                $this->put($field, new EhealthCodeableConcept($this->get($field)));
            }
        }

        if (is_array($this->get('event'))) {
            $this->put('event', collect($this->get('event'))->map(
                static fn(array|CompositionEventDetails $event): CompositionEventDetails => $event instanceof CompositionEventDetails
                    ? $event
                    : new CompositionEventDetails($event),
            ));
        }

        if (is_array($this->get('extension'))) {
            $this->put('extension', collect($this->get('extension'))->map(collect(...))->keyBy('valueCode'));
        }
    }
}
