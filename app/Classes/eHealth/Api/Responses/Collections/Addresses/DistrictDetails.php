<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections\Addresses;

use Illuminate\Support\Collection;

/**
 * District response data with the original eHealth field names.
 * A scoped response can use its selected region to supply omitted region fields.
 *
 * @extends Collection<string, mixed>
 */
class DistrictDetails extends Collection
{
    /**
     * @param  iterable|null  $items  Validated district fields.
     * @param  string|null  $regionId  The region UUID used for the scoped request.
     * @param  string|null  $region  The selected region's name from the address form.
     */
    public function __construct(?iterable $items = [], ?string $regionId = null, ?string $region = null)
    {
        parent::__construct($items);

        if ($regionId !== null) {
            $this->put('region_id', $this->get('region_id') ?? $regionId);
        }

        if ($region !== null) {
            $this->put('region', $this->get('region') ?? $region);
        }
    }
}
