<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\SettlementDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: SettlementDetails::class)]
class SettlementInfo extends Settlement
{
    #[Map(source: '[koatuu]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[koatuu]', if: new SourceClass(self::class))]
    public ?string $koatuu = null;

    #[Map(source: '[parent_settlement]', if: new SourceClass(SettlementDetails::class))]
    #[Map(target: '[parentSettlement]', if: new SourceClass(self::class))]
    public ?string $parentSettlement = null;

    #[Map(source: '[mountain_group]', if: new SourceClass(SettlementDetails::class), transform: 'boolval')]
    #[Map(target: '[mountainGroup]', if: new SourceClass(self::class))]
    public bool $mountainGroup = false;
}
