<?php

declare(strict_types=1);

namespace App\Services\Dictionary\Collections;

use Illuminate\Support\Collection;

class ServiceCollection extends Collection
{
    /**
     * Get flattened service structure.
     *
     * Converts hierarchical service structure into a flat collection,
     * processing nested groups and services while filtering out inactive
     * elements and removing duplicates by service ID.
     *
     * @return self Flattened collection of unique active services
     */
    public function flattened(): self
    {
        $items = $this->flatMap(function (array $item) {
            return $this->flattenServiceItem($item);
        });
        $seenIds = [];

        return $items->filter(static function (array $item) use (&$seenIds): bool {
            $id = serialize($item['id']);
            if (isset($seenIds[$id])) {
                return false;
            }

            $seenIds[$id] = true;

            return true;
        });
    }

    /**
     * Get the service groups of every level, each with its nested groups and services.
     *
     * An inactive group hides its subgroups, as in flattened().
     *
     * @param  bool  $onlyActive
     * @return Collection
     */
    public function serviceGroups(bool $onlyActive = true): Collection
    {
        return $this->flatMap(fn(array $group): array => $this->withSubgroups($group, $onlyActive))->values();
    }

    /**
     * Get the code and the name of every service and service group by ID, inactive ones included.
     *
     * @return array
     */
    public function codesAndNames(): array
    {
        return $this->collectCodesAndNames($this->all());
    }

    /**
     * Map the ID of every given node and the nodes nested in it to the code and the name.
     *
     * @param  array  $items
     * @return array
     */
    protected function collectCodesAndNames(array $items): array
    {
        $entries = [];

        foreach ($items as $item) {
            $entries[$item['id']] = ['code' => $item['code'], 'name' => $item['name']];
            $entries += $this->collectCodesAndNames([...$item['groups'] ?? [], ...$item['services'] ?? []]);
        }

        return $entries;
    }

    /**
     * Recursively flatten the structure of a service element.
     *
     * Processes nested service groups and services recursively,
     * filtering out inactive elements and normalizing the structure.
     * Handles both 'groups' and 'services' nested properties.
     *
     * @param  array  $item  Service item to flatten
     * @return Collection Collection of flattened service items
     */
    protected function flattenServiceItem(array $item): Collection
    {
        // Remove inactive elements
        if (isset($item['is_active']) && $item['is_active'] === false) {
            return collect();
        }

        $result = collect([
            [
                'code' => $item['code'],
                'name' => $item['name'],
                'id' => $item['id'],
                'category' => $item['category'] ?? null,
                'type' => array_key_exists('category', $item) ? 'service' : 'service_group',
                'request_allowed' => $item['request_allowed'] ?? false,
                'is_active' => $item['is_active'] ?? true,
            ],
        ]);

        // Process groups if they exist
        if (isset($item['groups'])) {
            $groupItems = collect($item['groups'])
                ->flatMap(fn(array $group) => $this->flattenServiceItem($group));
            $result = $result->merge($groupItems);
        }

        // Process services if they exist
        if (isset($item['services'])) {
            $serviceItems = collect($item['services'])
                ->flatMap(fn(array $service) => $this->flattenServiceItem($service));
            $result = $result->merge($serviceItems);
        }

        return $result;
    }

    /**
     * Get the group followed by its subgroups of every level.
     *
     * @param  array  $group
     * @param  bool  $onlyActive
     * @return array
     */
    protected function withSubgroups(array $group, bool $onlyActive): array
    {
        if ($onlyActive && !($group['is_active'] ?? false)) {
            return [];
        }

        $groups = [$group];

        foreach ($group['groups'] ?? [] as $subgroup) {
            array_push($groups, ...$this->withSubgroups($subgroup, $onlyActive));
        }

        return $groups;
    }
}
