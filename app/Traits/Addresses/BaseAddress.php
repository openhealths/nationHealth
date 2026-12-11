<?php

declare(strict_types=1);

namespace App\Traits\Addresses;

use App\Classes\eHealth\EHealth;
use App\Dto\Address\Form\Area as AreaForm;
use App\Dto\Address\Form\District as DistrictForm;
use App\Dto\Address\Form\Settlement as SettlementForm;
use App\Dto\Address\Form\SettlementInfo;
use App\Dto\Address\Form\Street as StreetForm;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthValidationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;

trait BaseAddress
{
    use CachesAddressRegions;

    public const string ADDRESS_CONTEXT_RESIDENCE = 'residence';

    public const string ADDRESS_CONTEXT_RECEPTION = 'reception';

    // Flag to determine if settlement search for addresses should be exact match or not
    public bool $exactSettlementMatch = false;

    // Exact settlement matching for each address in an indexed list.
    public array $exactSettlementMatches = [];

    // Flag to determine if settlement search for reception addresses should be exact match or not
    public bool $exactSettlementReceptionMatch = false;

    /**
     * Keyed state storage for search results per address context.
     * Example keys: 'address', 'receptionAddress'
     */
    protected array $addressesState = [
        self::ADDRESS_CONTEXT_RESIDENCE => [
            'address' => [],
            'districts' => [],
            'settlements' => [],
            'streets' => [],
        ],
        self::ADDRESS_CONTEXT_RECEPTION => [
            'address' => [],
            'districts' => [],
            'settlements' => [],
            'streets' => [],
        ],
    ];

    /**
     * Explicit getter to retrieve internal address state data
     * All non -address keys are delegated to parent
     *
     * @param  string  $property  The property name to set
     * @return mixed
     */
    public function &__get($property): mixed
    {
        if (!$this->isAddressKey($property)) {
            // Here is IMPORTANT to return by local variable!!
            $value = parent::__get($property);

            return $value;
        }

        [$context, $field] = $this->resolveAddressKey($property);

        /**
         * Use reference to expose the actual internal bucket.
         * The leading & makes $ref an alias of addressesState[...] so
         * external mutations affect the original array (required by &__get).
         */
        $ref = &$this->addressesState[$context][$field];

        return $ref;
    }

    /**
     * Explicit setter to update internal address state data
     * All non -address keys are delegated to parent
     *
     * @param  string  $property  The property name to set
     * @param  mixed  $value  The value to assign to the property
     * @return void
     */
    public function __set(string $property, mixed $value): void
    {
        if (!$this->isAddressKey($property)) {
            parent::__set($property, $value);

            return;
        }

        [$context, $field] = $this->resolveAddressKey($property);

        $this->addressesState[$context][$field] = (array) $value;
    }

    /**
     * Check if a given property is an address-related key.
     *
     * This method determines whether the provided property name corresponds
     * to an address field or attribute.
     *
     * @param  string  $property  The property name to check
     * @return bool
     */
    protected function isAddressKey(string $property): bool
    {
        return \in_array($property, [
            'address',
            'receptionAddress',
            'districts',
            'settlements',
            'streets',
            'receptionDistricts',
            'receptionSettlements',
            'receptionStreets',
        ], true);
    }

    /**
     * Resolves the address key for a given property.
     *
     * @param  string  $property  The property name to check
     * @return array
     */
    protected function resolveAddressKey(string $property): array
    {
        return match ($property) {
            'address' => [self::ADDRESS_CONTEXT_RESIDENCE, 'address'],
            'districts' => [self::ADDRESS_CONTEXT_RESIDENCE, 'districts'],
            'settlements' => [self::ADDRESS_CONTEXT_RESIDENCE, 'settlements'],
            'streets' => [self::ADDRESS_CONTEXT_RESIDENCE, 'streets'],

            'receptionAddress' => [self::ADDRESS_CONTEXT_RECEPTION, 'address'],
            'receptionDistricts' => [self::ADDRESS_CONTEXT_RECEPTION, 'districts'],
            'receptionSettlements' => [self::ADDRESS_CONTEXT_RECEPTION, 'settlements'],
            'receptionStreets' => [self::ADDRESS_CONTEXT_RECEPTION, 'streets'],
        };
    }

    /**
     * Update the address region for the current model (via API call)
     *
     * @param  string  $property  // The property name to update
     * @param  string  $districts
     * @param  string  $value
     * @param  string|null  $areaId  The selected area's UUID from the initial options or remote search.
     * @return list<array> District suggestions for this request.
     */
    public function updateRegion(string $property, string $districts, string $value, ?string $areaId = null): array
    {
        $this->setSearchResults($districts, []);

        return $this->getDistricts($property, $districts, $value, $areaId);
    }

    /**
     * Refresh street suggestions for the current street name and type.
     *
     * @param  string  $property  // The property name to update
     * @param  string  $streets
     * @param  string|null  $value
     * @return void
     */
    public function updateStreet(string $property, string $streets, ?string $value): void
    {
        $this->setSearchResults($streets, []);

        $this->getStreets($property, $streets, $value ?? '');
    }

    /**
     * Update the address settlement value (via API call)
     *
     * @param  string  $property  // The property name to update
     * @param  string  $settlements
     * @param  string  $value
     * @param  string|null  $districtId  The UUID of the district selected in the form.
     * @param  bool  $withoutDistrict  Ignore a manually entered district for a settlement without a registry district.
     * @return list<array> Settlement suggestions for this request.
     */
    public function updateSettlement(string $property, string $settlements, string $value, ?string $districtId = null, bool $withoutDistrict = false): array
    {
        $this->setSearchResults($settlements, []);

        return $this->getSettlements($property, $settlements, $value, $districtId, $withoutDistrict);
    }

    /**
     * Read the address the given property points at.
     * A dotted path represents one address of a list, for example 'addresses.1'.
     *
     * @param  string  $property
     * @return array
     */
    protected function resolveAddress(string $property): array
    {
        [$name, $index] = array_pad(explode('.', $property, 2), 2, null);

        return $index === null
            ? (array) $this->{$name}
            : (array) ($this->{$name}[$index] ?? []);
    }

    /**
     * Set the search results for the given property. A dotted path represents the slot of one
     * address of a list, for example 'districts.1', so that each address searches the registry on its own.
     *
     * @param  string  $property
     * @param  array  $searchResults
     * @return void
     */
    protected function setSearchResults(string $property, array $searchResults): void
    {
        [$name, $index] = array_pad(explode('.', $property, 2), 2, null);

        if ($index === null) {
            $this->{$name} = $searchResults;

            return;
        }

        $lists = (array) $this->{$name};
        $lists[$index] = $searchResults;

        $this->{$name} = $lists;
    }

    /**
     * Search the eHealth address registry and map matching regions to area options.
     *
     * The combobox receives the options directly and renders them in Alpine.
     *
     * #[Renderless] tells Livewire to skip re-rendering the component after this action.
     * Livewire still processes the server request and sends the return value to the browser.
     * When searchAreas() runs on its own, the response omits updated component HTML.
     *
     * @param  string  $name  Search query for the region (partial or full name) entered in the combobox.
     * @return list<array{id: string, name: string}>|null Options, an empty list for blank input or no matches, or null if the search fails.
     */
    #[Renderless]
    public function searchAreas(string $name): ?array
    {
        $name = trim($name);

        if ($name === '') {
            return [];
        }

        try {
            $regionsData = EHealth::address()->getRegions(['name' => $name])->validate();
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when searching for regions');

            return null;
        }

        $mapper = objectMapper();
        $areas = [];

        foreach ($regionsData as $region) {
            $area = $mapper->map($region, AreaForm::class);

            if (mb_stripos($area->name, $name) !== false) {
                $areas[] = $mapper->map($area, Collection::class)->all();
            }
        }

        return $areas;
    }

    /**
     * Search eHealth districts and store the results mapped through DistrictForm.
     *
     * The form stores the area in area and the district in region. The browser supplies
     * the selected area's UUID from initial options or remote search for Districts by Region.
     * Without a confirmed UUID, the general search filters by the saved area name when available.
     * The verified registry area gives the fields omitted by the scoped response.
     * When an area and settlement UUID are entered, load the settlement's current district once.
     * Match the current district name locally and search by its full name; a settlement without a district gives no suggestions.
     * Queries shorter than two characters return before making a request.
     * eHealth request and validation errors are handled here.
     *
     * @param  string  $property  Address property or indexed path, for example 'address' or 'addresses.1'.
     * @param  string  $districts  Search results property or indexed path, for example 'districts.1'.
     * @param  string|null  $name  Partial or full district name. Null uses the address's region field.
     * @param  string|null  $areaId  The selected area's UUID, if available.
     * @return list<array> District suggestions for this request.
     */
    public function getDistricts(string $property, string $districts, ?string $name = null, ?string $areaId = null): array
    {
        $address = $this->resolveAddress($property);

        $name = trim($name ?? $address['region'] ?? '');

        if (mb_strlen($name) < 2) {
            return [];
        }

        $area = Str::trim($address['area'] ?? '') ?: null;
        $areaId = trim($areaId ?? '');

        $settlementName = trim($address['settlement'] ?? '');
        $settlementId = ($address['settlementId'] ?? '') ?: null;

        try {
            $mapper = objectMapper();
            $settlementDistrict = null;

            if ($area && $settlementName !== '' && $settlementId) {
                // Saved addresses may have a missing or outdated district, so load its current value from eHealth.
                // Offer only the settlement's actual district, or no districts when the registry returns null.
                $settlementDetails = EHealth::address()->getSettlementDetails(strtolower($settlementId))->validate();

                $settlement = $mapper->map($settlementDetails, SettlementForm::class);
                $settlementDistrict = trim($settlement->region ?? '');

                if ($settlementDistrict === ''
                    || mb_strtolower(trim($settlement->area ?? '')) !== mb_strtolower(trim($area))
                    || mb_stripos($settlementDistrict, $name) === false
                ) {
                    $this->setSearchResults($districts, []);

                    return [];
                }
            }

            $searchName = $settlementDistrict ?? $name;

            $searchArea = $this->findDistrictSearchArea($areaId, $area ?? '');

            // If an area UUID is confirmed, search districts should use the 'Districts by Region' endpoint;
            // otherwise, use the general 'List of Districts By Search Params' endpoint.
            if ($searchArea !== null) {
                $districtsData = EHealth::address()->getDistrictsByRegion($searchArea->id, ['name' => $searchName], $searchArea->name)->validate();
            } else {
                $query = ['name' => $searchName];

                if ($area) {
                    $query['region'] = $area;
                }

                $districtsData = EHealth::address()->getDistricts($query)->validate();
            }

            $districtSearchResults = [];

            foreach ($districtsData as $district) {
                $districtResult = $mapper->map($district, DistrictForm::class);

                if ($districtResult->id && $districtResult->name) {
                    if ($settlementDistrict !== null
                        && mb_strtolower(trim($districtResult->name)) !== mb_strtolower($settlementDistrict)
                    ) {
                        continue;
                    }

                    $districtSearchResults[] = $mapper->map($districtResult, Collection::class);
                }
            }

            $this->setSearchResults($districts, $districtSearchResults);

            return array_map(static fn(Collection $result): array => $result->all(), $districtSearchResults);
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when searching for districts');

            return [];
        }
    }

    /**
     * Confirm the area UUID and name within the registry before using the scoped district search.
     * An unsuccessful check leaves district search available by the area's name.
     *
     * @param  string  $areaId  The area's eHealth UUID
     * @param  string  $area  The area name
     * @return AreaForm|null The matched registry area
     */
    protected function findDistrictSearchArea(string $areaId, string $area): ?AreaForm
    {
        if (!Str::isUuid($areaId) || $area === '') {
            return null;
        }

        try {
            $regions = self::getCachedRegions();

            foreach ($regions as $record) {
                $candidate = objectMapper()->map($record, AreaForm::class);

                if (strtolower($candidate->id ?? '') === strtolower($areaId)
                    && mb_strtolower(Str::trim($candidate->name ?? '')) === mb_strtolower($area)
                ) {
                    return $candidate;
                }
            }
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when verifying district search area');
        }

        return null;
    }

    /**
     * Search eHealth settlements and store the results mapped through SettlementForm.
     *
     * Use Settlements by district after confirming the UUID against the current district and area names.
     * The confirmed registry district supplies context for its records.
     * The general search uses the area and district names when set.
     * The browser can recover the UUID for a saved district from the existing settlement's details.
     * A manually entered district is ignored when the selected settlement has no registry district.
     * Exact matching uses the flag for the current address form.
     * Queries shorter than two characters return before making an API request.
     *
     * @param  string  $property  Address property or indexed path, for example 'receptionAddress' or 'addresses.1'.
     * @param  string  $settlements  Search results property or indexed path, for example 'settlements.1'.
     * @param  string|null  $name  Partial or full settlement name. Null uses the address's settlement field.
     * @param  string|null  $districtId  The UUID of the district selected in the form.
     * @param  bool  $withoutDistrict  Search without filtering by a manually entered district name.
     * @return list<array> Settlement suggestions for this request.
     */
    public function getSettlements(string $property, string $settlements, ?string $name = null, ?string $districtId = null, bool $withoutDistrict = false): array
    {
        $address = $this->resolveAddress($property);

        $name = trim($name ?? $address['settlement'] ?? '');

        if (mb_strlen($name) < 2) {
            return [];
        }

        $area = trim($address['area'] ?? '');

        $district = Str::trim($address['region'] ?? '');

        $districtId = trim($districtId ?? '');

        // Registry search ignores free-text districts and legacy dashes.
        if ($withoutDistrict || $district === '-') {
            $district = '';
        }

        try {
            $mapper = objectMapper();

            $query = ['name' => $name];

            $searchDistrict = $this->findSettlementSearchDistrict($districtId, $district, $area);

            if ($searchDistrict !== null) {
                // The district UUID in the URL limits the search to that district.
                $settlementsData = EHealth::address()->getSettlementsByDistrict($searchDistrict->id, $query)->validate()
                    ->withDistrict($searchDistrict->id, $searchDistrict->name, $searchDistrict->area);
            } else {
                // Use the saved geographic names when the district UUID is unavailable or unconfirmed.
                if ($area !== '') {
                    $query['region'] = $area;
                }

                if ($district !== '') {
                    $query['district'] = $district;
                }

                $settlementsData = EHealth::address()->getSettlements($query)->validate();
            }

            [, $index] = array_pad(explode('.', $property, 2), 2, null);

            $exactMatch = $index !== null
                ? ($this->exactSettlementMatches[$index] ?? false)
                : ($property === 'receptionAddress' ? $this->exactSettlementReceptionMatch : $this->exactSettlementMatch);

            $settlementSearchResults = [];

            foreach ($settlementsData as $settlement) {
                $settlementResult = $mapper->map($settlement, SettlementForm::class);

                if (!$settlementResult->id || !$settlementResult->name) {
                    continue;
                }

                if ($exactMatch && mb_strtolower($settlementResult->name) !== mb_strtolower($name)) {
                    continue;
                }

                $settlementSearchResults[] = $mapper->map($settlementResult, Collection::class);
            }

            $this->setSearchResults($settlements, $settlementSearchResults);

            return array_map(static fn(Collection $result): array => $result->all(), $settlementSearchResults);
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when searching for settlements');

            return [];
        }
    }

    /**
     * Confirm a received district UUID against the address names before using its scoped endpoint.
     * A failed or incomplete registry check leaves settlement search available by geographic names.
     *
     * @param  string  $districtId  The district's eHealth UUID
     * @param  string  $district  The district name
     * @param  string  $area  The area name
     * @return DistrictForm|null The matched district, or null if not found or invalid
     */
    protected function findSettlementSearchDistrict(
        string $districtId,
        string $district,
        string $area,
    ): ?DistrictForm {
        if (!Str::isUuid($districtId) || $district === '' || $area === '') {
            return null;
        }

        try {
            $districts = EHealth::address()->getDistricts(['name' => $district, 'region' => $area])->validate();

            foreach ($districts as $record) {
                $candidate = objectMapper()->map($record, DistrictForm::class);

                if (strtolower($candidate->id ?? '') === strtolower($districtId)
                    && mb_strtolower(Str::trim($candidate->name ?? '')) === mb_strtolower($district)
                    && mb_strtolower(Str::trim($candidate->area ?? '')) === mb_strtolower($area)
                ) {
                    return $candidate;
                }
            }
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when verifying settlement search district');
        }

        return null;
    }

    /**
     * Load validated settlement details for the address form's details popover.
     *
     * The SettlementInfo DTO maps the response to the fields used by Alpine.
     * With #[Renderless], Livewire can return the array to Alpine without re-rendering the form.
     *
     * @param  string  $id  The settlement's eHealth UUID
     * @return array Details, or null for an invalid UUID or a handled eHealth error.
     */
    #[Renderless]
    public function getSettlementDetails(string $id): ?array
    {
        if (!Str::isUuid($id)) {
            return null;
        }

        try {
            $settlement = EHealth::address()->getSettlementDetails(strtolower($id))->validate();
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when loading settlement details');

            return null;
        }

        $mapper = objectMapper();
        $details = $mapper->map($settlement, SettlementInfo::class);

        return $mapper->map($details, Collection::class)->all();
    }

    /**
     * Search eHealth streets within the selected settlement and store the results mapped through StreetForm.
     *
     * A request requires a settlementId and either a selected streetType or a street name
     * of at least two characters. Empty filters are omitted from the request.
     *
     * @param  string  $property  Address property or indexed path, for example 'address' or 'addresses.1'.
     * @param  string  $streets  Search results property or indexed path, for example 'receptionStreets' or 'streets.1'.
     * @param  string|null  $name  Partial or full street name. Null uses the address's street field.
     * @return void
     */
    public function getStreets(string $property, string $streets, ?string $name = null): void
    {
        $address = $this->resolveAddress($property);

        $settlementId = $address['settlementId'] ?? null;
        $streetName = trim($name ?? $address['street'] ?? '');
        $streetType = trim($address['streetType'] ?? '');

        if (empty($settlementId) || (mb_strlen($streetName) < 2 && $streetType === '')) {
            return;
        }

        $query = ['settlement_id' => $settlementId];

        if ($streetName !== '') {
            $query['name'] = $streetName;
        }

        if ($streetType !== '') {
            $query['type'] = $streetType;
        }

        try {
            $streetsData = EHealth::address()->getStreets($query)->validate();
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when searching for streets');

            return;
        }

        $mapper = objectMapper();
        $streetSearchResults = [];

        foreach ($streetsData as $streetDetails) {
            $streetResult = $mapper->map($streetDetails, StreetForm::class);
            $streetSearchResults[] = $mapper->map($streetResult, Collection::class);
        }

        $this->setSearchResults($streets, $streetSearchResults);
    }
}
