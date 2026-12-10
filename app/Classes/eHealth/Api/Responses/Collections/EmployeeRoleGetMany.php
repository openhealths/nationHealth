<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of employee roles.
 * Each item has the same structure as a single employee role response, so it is wrapped as EmployeeRoleDetails.
 *
 * @extends Collection<int, EmployeeRoleDetails>
 */
class EmployeeRoleGetMany extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|EmployeeRoleDetails $item): EmployeeRoleDetails => $item instanceof EmployeeRoleDetails
                ? $item
                : new EmployeeRoleDetails($item),
            $this->items,
        );
    }
}
