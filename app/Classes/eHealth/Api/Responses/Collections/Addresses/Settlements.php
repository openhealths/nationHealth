<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections\Addresses;

use Illuminate\Support\Collection;

/**
 * Settlement response records wrapped for DTO mapping.
 *
 * @extends Collection<int, SettlementDetails>
 */
class Settlements extends Collection
{
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|SettlementDetails $item): SettlementDetails => $item instanceof SettlementDetails
                ? $item
                : new SettlementDetails($item),
            $this->items,
        );
    }

    /**
     * Add the selected district and region to the records returned by Settlements by district.
     *
     * @param  string  $districtId
     * @param  string  $district
     * @param  string  $region
     * @return self
     */
    public function withDistrict(string $districtId, string $district, string $region): self
    {
        return $this->map(
            static fn(SettlementDetails $settlement): SettlementDetails => new SettlementDetails([
                ...$settlement->all(),
                'district_id' => $districtId,
                'district' => $district,
                'region' => $region,
            ]),
        );
    }
}
