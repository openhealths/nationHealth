<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\SettlementDetails;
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

    #[Map(source: '[mountain_group]', if: new SourceClass(SettlementDetails::class), transform: [self::class, 'castMountainGroup'])]
    #[Map(target: '[mountainGroup]', if: new SourceClass(self::class))]
    public bool $mountainGroup = false;

    /**
     * Convert the eHealth mountain group flag to a boolean, using false for a missing or null value.
     *
     * Symfony ObjectMapper can pass source and target objects to transform callbacks.
     * This method tolerates those extra arguments, which would make boolval() throw an ArgumentCountError.
     *
     * @param  mixed  $value
     * @return bool
     */
    public static function castMountainGroup(mixed $value): bool
    {
        return (bool) $value;
    }
}
