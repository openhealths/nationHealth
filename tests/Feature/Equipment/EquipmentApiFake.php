<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Classes\eHealth\Api\Equipment as EquipmentApi;
use Tests\Feature\EHealthApiFake;

/**
 * Fake of the eHealth equipment client.
 */
final class EquipmentApiFake extends EHealthApiFake
{
    /**
     * Class of the eHealth API client the fake replaces.
     *
     * @return string
     */
    protected static function client(): string
    {
        return EquipmentApi::class;
    }
}
