<?php

declare(strict_types=1);

namespace App\Dto\Input;

use App\Enums\Composition\CompositionExtension;
use InvalidArgumentException;

class FormCompositionExtension extends FormCollection
{
    public function __construct(iterable $items)
    {
        parent::__construct($items);

        $field = $this->writableField();
        if ($this->count() !== 2) {
            throw new InvalidArgumentException('An extension requires exactly one value.');
        }

        // Check before mapping because the mapper can turn the string "false" into true.
        $key = $field->valueKey();
        $value = $this->get($key);
        $valid = $key === 'valueBoolean' ? is_bool($value) : is_string($value);
        if (!$valid) {
            throw new InvalidArgumentException("Invalid or missing $key for {$field->value}.");
        }
    }

    private function writableField(): CompositionExtension
    {
        $code = $this->get('valueCode');
        $field = is_string($code) ? CompositionExtension::tryFrom($code) : null;
        if (!$field?->isWritable()) {
            throw new InvalidArgumentException('An extension requires a writable code.');
        }

        return $field;
    }
}
