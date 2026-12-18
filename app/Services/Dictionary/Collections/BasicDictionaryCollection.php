<?php

declare(strict_types=1);

namespace App\Services\Dictionary\Collections;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * A dictionary can hold several values of one code: when the wording of a code changes, the old value is deactivated
 * and a new one is added. A stored record is shown with the value that was in force when the record was created.
 */
class BasicDictionaryCollection extends Collection
{
    /**
     * Values of each code by dictionary name, gathered on the first lookup of a single record.
     *
     * @var array<string, array<string, array>>
     */
    protected array $codeVersions = [];

    /**
     * Get dictionary values by dictionary name.
     * Searches for a specific dictionary by name and returns its values.
     *
     * Pass false to keep the deactivated values as well. That is needed wherever an already stored code has to be resolved or validated,
     * because it may have been deactivated in eHealth after the record was created.
     *
     * @param  string  $name  Dictionary name to search for
     * @param  bool  $onlyActive  Keep only the values still offered for selection
     * @return self Collection containing dictionary values
     * @throws InvalidArgumentException When dictionary name is not found
     */
    public function byName(string $name, bool $onlyActive = true): self
    {
        $dictionary = $this->firstWhere('name', $name);

        if (!$dictionary) {
            throw new InvalidArgumentException("Dictionary '{$name}' not found");
        }

        if ($onlyActive && !($dictionary['is_active'] ?? true)) {
            return new self();
        }

        $values = new self($dictionary['values'] ?? []);

        return $onlyActive ? $values->onlyActive() : $values;
    }

    /**
     * Get multiple dictionaries by names with code => description mapping.
     * Retrieves multiple dictionaries and formats them as code-description pairs, filtering out empty dictionaries.
     * Names missing from the catalog are skipped, so one unknown name does not break the whole set.
     * The moment a stored record was created gives its codes the wording in force then; the listed codes still follow $onlyActive.
     *
     * @param  array  $names  Array of dictionary names to retrieve
     * @param  bool  $onlyActive  Keep only values still offered for selection; false resolves stored labels
     * @param  CarbonInterface|string|null  $at  Creation moment of the record shown; null gives the current wording
     * @return Collection
     */
    public function getMultipleFormatted(array $names, bool $onlyActive = true, CarbonInterface|string|null $at = null): Collection
    {
        return collect($names)
            ->intersect($this->pluck('name'))
            ->mapWithKeys(function (string $name) use ($onlyActive, $at): array {
                if (!$onlyActive || blank($at)) {
                    return [$name => $this->byName($name, $onlyActive)->asCodeDescription($at)];
                }

                // An earlier wording of an active code belongs to its deactivated value, so all values are read for
                // the wording, while only the active codes are listed
                return [
                    $name => $this->byName($name, onlyActive: false)
                        ->asCodeDescription($at)
                        ->intersectByKeys($this->byName($name)->asCodeDescription()),
                ];
            })
            ->filter(fn(Collection $dictionary) => $dictionary->isNotEmpty());
    }

    /**
     * Description of a code in the wording in force when a stored record was created.
     * The values of the dictionary are gathered by code on the first call, so a list can look up each of its rows.
     *
     * @param  string  $name  Dictionary name
     * @param  string|null  $code  Code stored in the record
     * @param  CarbonInterface|string|null  $at  Creation moment of the record; null gives the current wording
     * @return string|null Null when the dictionary has no such code
     */
    public function descriptionAt(string $name, ?string $code, CarbonInterface|string|null $at): ?string
    {
        if ($code === null) {
            return null;
        }

        if (!isset($this->codeVersions[$name])) {
            $this->codeVersions[$name] = [];

            foreach ($this->firstWhere('name', $name)['values'] ?? [] as $value) {
                if (isset($value['code'], $value['description'])) {
                    $this->codeVersions[$name][$value['code']][] = $value;
                }
            }
        }

        $versions = $this->codeVersions[$name][$code] ?? null;

        return $versions === null ? null : new static($versions)->asCodeDescription($at)->first();
    }

    /**
     * Keep only the values that are still offered for selection, nested child values included.
     *
     * @return self
     */
    public function onlyActive(): self
    {
        return $this->filter(static fn(array $value): bool => $value['is_active'] ?? true)
            ->map(static function (array $value): array {
                if (!empty($value['child_values'])) {
                    $value['child_values'] = new self($value['child_values'])->onlyActive()->all();
                }

                return $value;
            });
    }

    /**
     * Get simple code => description mapping from complex structure.
     * A code with several values takes the one in force at the given moment, and the active one without a moment.
     *
     * @param  CarbonInterface|string|null  $at  Creation moment of the record the codes belong to
     * @return Collection
     */
    public function asCodeDescription(CarbonInterface|string|null $at = null): Collection
    {
        $moment = blank($at) ? null : CarbonImmutable::parse($at);
        $versions = [];

        foreach ($this->items as $value) {
            if (isset($value['code'], $value['description'])) {
                $versions[$value['code']][] = $value;
            }
        }

        return new static(array_map(
            static fn(array $codeVersions): string => self::versionAt($codeVersions, $moment)['description'],
            $versions,
        ));
    }

    /**
     * Format as large dictionary with extended data structure.
     *
     * @return Collection
     */
    public function asLargeDictionary(): Collection
    {
        return $this->filter(fn(array $value) => isset($value['code'], $value['description']))
            ->mapWithKeys(fn(array $value) => [
                $value['code'] => [
                    'description' => $value['description'],
                    'is_active' => $value['is_active'] ?? true,
                    'child_values' => $value['child_values'] ?? [],
                ],
            ]);
    }

    /**
     * Get flattened values with child values recursively processed.
     * Recursively processes dictionary items and their child values,
     * creating a flat collection of all codes and descriptions including nested child elements.
     *
     * @param  bool  $onlyLeaf  Keep only values without child values
     * @return Collection
     */
    public function flattenedChildValues(bool $onlyLeaf = false): Collection
    {
        return $this->flatMap(function (mixed $item) use ($onlyLeaf) {
            if (!is_array($item)) {
                return collect();
            }

            $collectDescriptions = static function (array $data) use (&$collectDescriptions, $onlyLeaf): Collection {
                return collect($data)->flatMap(function (array $value, int|string $key) use ($collectDescriptions, $onlyLeaf) {
                    $result = collect();

                    $code = is_string($key) ? $key : ($value['code'] ?? null);
                    $hasChildren = !empty($value['child_values']);

                    if (
                        $code
                        && isset($value['description'])
                        && (!$onlyLeaf || !$hasChildren)
                    ) {
                        $result->put($code, $value['description']);
                    }

                    if ($hasChildren) {
                        $result = $result->merge($collectDescriptions($value['child_values']));
                    }

                    return $result;
                });
            };

            return $collectDescriptions([$item]);
        });
    }

    /**
     * The value of a code to read for a record created at the given moment. It is chosen among all values of the code
     * at once, so the order they are listed in does not matter.
     * At a moment, the latest value added by then is read, and the earliest one for a moment before all of them. A value
     * without its date cannot be placed in time, so it is left out while the code has dated values.
     * Without a moment, or when no value of the code is dated, the active value is read, then a dated one before an
     * undated one, then the latest added. Of equal values the one listed first is read.
     *
     * @param  array  $versions  Values of one code
     * @param  CarbonImmutable|null  $moment  Creation moment of the record
     * @return array
     */
    protected static function versionAt(array $versions, ?CarbonImmutable $moment): array
    {
        // Almost every code has a single value, so dates are parsed only when there is a choice to make
        if (count($versions) === 1) {
            return $versions[0];
        }

        $dates = array_map(
            static fn(array $value): ?float => blank($value['inserted_at'] ?? null)
                ? null
                : CarbonImmutable::parse($value['inserted_at'])->getPreciseTimestamp(),
            $versions,
        );
        $momentDate = $moment?->getPreciseTimestamp();
        $byMoment = $momentDate !== null && array_filter($dates, static fn(?float $date): bool => $date !== null) !== [];

        $chosen = null;
        $chosenRank = null;

        foreach ($versions as $index => $value) {
            $date = $dates[$index];

            if ($byMoment && $date === null) {
                continue;
            }

            // Ranks are compared element by element. At a moment, a value in force outranks a later one, the latest one
            // in force wins, and of later ones the earliest; the date is negated for the latter so that a higher rank
            // still wins.
            if ($byMoment) {
                $inForce = $date <= $momentDate;
                $valueRank = [$inForce, $inForce ? $date : -$date];
            } else {
                $valueRank = [$value['is_active'] ?? true, $date !== null, $date];
            }

            if ($chosen === null || $valueRank > $chosenRank) {
                $chosen = $value;
                $chosenRank = $valueRank;
            }
        }

        return $chosen;
    }
}
