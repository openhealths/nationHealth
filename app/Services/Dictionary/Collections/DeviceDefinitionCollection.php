<?php

declare(strict_types=1);

namespace App\Services\Dictionary\Collections;

use Illuminate\Support\Collection;

class DeviceDefinitionCollection extends Collection
{
    /**
     * Get device definitions formatted for combobox.
     *
     * @return array
     */
    public function comboboxOptions(): array
    {
        return $this->map(static fn(array $item): array => [
            'id' => $item['id'],
            'name' => data_get($item, 'device_names.0.name') ?? $item['id'],
        ])->sortBy('name')->values()->all();
    }
}
