<?php

declare(strict_types=1);

namespace App\Rules;

use Illuminate\Support\Str;
use Illuminate\Validation\Rules\ExcludeIf;

/**
 * Omit an empty district or its display placeholder from validated address data.
 * Keep entered district names exactly as supplied.
 */
class ExcludeEmptyAddressRegion extends ExcludeIf
{
    public function __construct(mixed $region)
    {
        parent::__construct(
            $region === null || (\is_string($region) && \in_array(Str::trim($region), ['', '-'], true)),
        );
    }
}
