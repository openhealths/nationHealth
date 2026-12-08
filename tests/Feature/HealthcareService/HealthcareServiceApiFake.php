<?php

declare(strict_types=1);

namespace Tests\Feature\HealthcareService;

use App\Classes\eHealth\Api\HealthcareService as HealthcareServiceApi;
use Tests\Feature\EHealthApiFake;

/**
 * Fake of the eHealth healthcare service client.
 */
final class HealthcareServiceApiFake extends EHealthApiFake
{
    /**
     * Class of the eHealth API client the fake replaces.
     *
     * @return string
     */
    protected static function client(): string
    {
        return HealthcareServiceApi::class;
    }
}
