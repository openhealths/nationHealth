<?php

declare(strict_types=1);

namespace App\Traits\Addresses;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\Regions;
use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use Illuminate\Support\Facades\Cache;

trait CachesAddressRegions
{
    protected const int REGIONS_CACHE_TTL = 86_400;

    protected const int REGIONS_CACHE_LIMIT = 50;

    /**
     * Share up to 50 validated region records between address forms and UUID checks for 24 hours.
     * Cache raw record arrays so each caller receives its own typed collection.
     * A failed request or validation leaves the cache unchanged.
     *
     * @return Regions
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    protected static function getCachedRegions(): Regions
    {
        $key = 'ehealth.uaddresses.regions.v1.' . hash('sha256', rtrim(config('ehealth.api.domain'), '/'));

        $records = Cache::remember($key, self::REGIONS_CACHE_TTL, static function (): array {
            $regions = EHealth::address()->getRegions(['page' => 1, 'page_size' => self::REGIONS_CACHE_LIMIT])->validate();

            return $regions->toBase()->toArray();
        });

        return new Regions($records);
    }
}
