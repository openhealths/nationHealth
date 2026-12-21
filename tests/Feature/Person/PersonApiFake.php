<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Classes\eHealth\Api\Person as PersonApi;
use Tests\Feature\EHealthApiFake;

final class PersonApiFake extends EHealthApiFake
{
    protected static function client(): string
    {
        return PersonApi::class;
    }
}
