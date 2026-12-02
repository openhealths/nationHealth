<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\RegionDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: RegionDetails::class)]
class Area
{
    #[Map(source: '[id]', if: new SourceClass(RegionDetails::class))]
    #[Map(target: '[id]', if: new SourceClass(self::class))]
    public ?string $id = null;

    #[Map(source: '[name]', if: new SourceClass(RegionDetails::class), transform: [self::class, 'regionName'])]
    #[Map(target: '[name]', if: new SourceClass(self::class))]
    public ?string $name = null;

    /**
     * Use the registry's `name` or the `region` key from the published response example.
     * (some of API endpoints return the region name under the `region` key)
     *
     * @param  string|null  $name
     * @param  RegionDetails  $region
     * @return string|null
     */
    public static function regionName(?string $name, RegionDetails $region): ?string
    {
        return $name ?: $region->get('region');
    }
}
