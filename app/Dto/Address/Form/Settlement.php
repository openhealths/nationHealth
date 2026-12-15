<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\SettlementDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: SettlementDetails::class)]
class Settlement
{
    #[Map(source: '[id]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[id]', if: new SourceClass(self::class))]
    public ?string $id = null;

    #[Map(source: '[name]', if: new SourceClass(SettlementDetails::class), transform: [self::class, 'settlementName'])]
    #[Map(target: '[name]', if: new SourceClass(self::class))]
    public ?string $name = null;

    #[Map(source: '[type]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[settlementType]', if: new SourceClass(self::class))]
    public ?string $settlementType = null;

    #[Map(source: '[district_id]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[districtId]', if: new SourceClass(self::class))]
    public ?string $districtId = null;

    #[Map(source: '[district]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[region]', if: new SourceClass(self::class))]
    public ?string $region = null;

    #[Map(source: '[region_id]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[areaId]', if: new SourceClass(self::class))]
    public ?string $areaId = null;

    #[Map(source: '[region]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[area]', if: new SourceClass(self::class))]
    public ?string $area = null;

    /**
     * The general search and detail responses use `name`. The district list uses `settlement_name`.
     *
     * @param  string|null  $name
     * @param  SettlementDetails  $settlement
     * @return string|null
     */
    public static function settlementName(?string $name, SettlementDetails $settlement): ?string
    {
        return $name ?? $settlement->get('settlement_name');
    }
}
