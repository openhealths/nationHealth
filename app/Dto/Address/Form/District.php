<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\DistrictDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

/**
 * The response's region fields describe the area associated with the district.
 * DistrictDetails supplies the selected region when the scoped response omits it.
 */
#[Map(source: DistrictDetails::class)]
class District
{
    #[Map(source: '[id]', if: new SourceClass(DistrictDetails::class))]
    #[Map(target: '[id]', if: new SourceClass(self::class))]
    public ?string $id = null;

    #[Map(source: '[name]', if: new SourceClass(DistrictDetails::class), transform: [self::class, 'districtName'])]
    #[Map(target: '[name]', if: new SourceClass(self::class))]
    public ?string $name = null;

    #[Map(source: '[region_id]', if: new SourceClass(DistrictDetails::class))]
    #[Map(target: '[areaId]', if: new SourceClass(self::class))]
    public ?string $areaId = null;

    #[Map(source: '[region]', if: new SourceClass(DistrictDetails::class))]
    #[Map(target: '[area]', if: new SourceClass(self::class))]
    public ?string $area = null;

    /**
     * Return the district name shown in the address form.
     *
     * The mapper passes the response record's `name` as $name and the whole
     * record as $district. District search returns `name`, while Get District
     * By Region returns `district`. When `name` is missing or null, read
     * `district` from the same response record.
     *
     * @param  string|null  $name
     * @param  DistrictDetails  $district
     * @return string|null
     */
    public static function districtName(?string $name, DistrictDetails $district): ?string
    {
        return $name ?? $district->get('district');
    }
}
