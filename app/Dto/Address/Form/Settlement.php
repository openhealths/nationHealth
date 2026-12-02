<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\SettlementDetails;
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

    #[Map(source: '[district]', if: new SourceClass(SettlementDetails::class), transform: [self::class, 'districtName'])]
    #[Map(target: '[region]', if: new SourceClass(self::class))]
    public string $region = '-';

    #[Map(source: '[region_id]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[areaId]', if: new SourceClass(self::class))]
    public ?string $areaId = null;

    #[Map(source: '[region]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[area]', if: new SourceClass(self::class))]
    public ?string $area = null;

    /**
     * The API returns `name`, while the published response example uses `settlement_name`.
     */
    public static function settlementName(?string $name, SettlementDetails $settlement): ?string
    {
        return $name ?? $settlement->get('settlement_name');
    }

    /**
     * The address form displays a dash when the settlement has no district.
     */
    public static function districtName(?string $district): string
    {
        return $district ?: '-';
    }
}
