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
    public const string ADDRESS_CONTEXT_RESIDENCE = 'residence';

    public const string ADDRESS_CONTEXT_RECEPTION = 'reception';

    // Flag to determine if settlement search for addresses should be exact match or not
    public bool $exactSettlementMatch = false;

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

        $this->addressesState[$context][$field] = (array)$value;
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
            'receptionStreets' => [self::ADDRESS_CONTEXT_RECEPTION, 'streets']
        };
    }

    /**
     * Update the address region for the current model (via API call)
     *
     * @param  string  $property  // The property name to update
     * @param  string  $districts
     * @param  string  $value
     * @param  string|null  $areaId  The selected area's UUID from the already loaded region options.
     * @return void
     */
    public function updateRegion(string $property, string $districts, string $value, ?string $areaId = null): void
    {
        $this->setSearchResults($districts, []);

        $this->getDistricts($property, $districts, $value, $areaId);
    }

    /**
     * Update the address street value (via API call)
     *
     * @param  string  $property  // The property name to update
     * @param  string  $streets
     * @param  string  $value
     * @return void
     */
    public function updateStreet(string $property, string $streets, string $value): void
    {
        $this->setSearchResults($streets, []);

        if (mb_strlen(trim($value)) >= 2) {
            $this->getStreets($property, $streets, $value);
        }
    }

    /**
     * Update the address settlement value (via API call)
     *
     * @param  string  $property  // The property name to update
     * @param  string  $settlements
     * @param  string  $value
     * @param  string|null  $districtId  The UUID of the district selected in the form.
     * @return void
     */
    public function updateSettlement(string $property, string $settlements, string $value, ?string $districtId = null): void
    {
        $this->setSearchResults($settlements, []);

        $this->getSettlements($property, $settlements, $value, $districtId);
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
            ? (array)$this->{$name}
            : (array)($this->{$name}[$index] ?? []);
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

        $lists = (array)$this->{$name};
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
     * the selected area's UUID from the already loaded region options for Districts by Region.
     * Without an area, the search uses 'List Of Districts By Search Params' endpoint.
     * The selected area gives the fields omitted by the scoped response.
     * Queries shorter than two characters return before making a request.
     * eHealth request and validation errors are handled here.
     *
     * @param  string  $property  Address property or indexed path, for example 'address' or 'addresses.1'.
     * @param  string  $districts  Search results property or indexed path, for example 'districts.1'.
     * @param  string|null  $name  Partial or full district name. Null uses the address's region field.
     * @param  string|null  $areaId  The selected area's UUID. Required when the address has an area.
     * @return void
     */
    public function getDistricts(string $property, string $districts, ?string $name = null, ?string $areaId = null): void
    {
        $address = $this->resolveAddress($property);

        $name = trim($name ?? $address['region'] ?? '');

        if (mb_strlen($name) < 2) {
            return;
        }

        $area = ($address['area'] ?? '') ?: null;

        try {
            $mapper = objectMapper();

            $districtsData = $area
                ? EHealth::address()->getDistrictsByRegion($areaId, ['name' => $name], $area)->validate()
                : EHealth::address()->getDistricts(['name' => $name])->validate();

            $districtSearchResults = [];

            foreach ($districtsData as $district) {
                $districtResult = $mapper->map($district, DistrictForm::class);

                if ($districtResult->id && $districtResult->name) {
                    $districtSearchResults[] = $mapper->map($districtResult, Collection::class);
                }
            }

            $this->setSearchResults($districts, $districtSearchResults);
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when searching for districts');
        }
    }

    /**
     * Search eHealth settlements and store the results mapped through SettlementForm.
     *
     * Use Settlements by district when a registry district has been selected.
     * The district and area already in the form supply context for its records.
     * Without a district, the general search uses the area filter when set.
     * A saved district name requires a registry selection before a scoped search can run.
     * Exact matching uses the flag for the current address form.
     * Queries shorter than two characters return before making an API request.
     *
     * @param  string  $property  Address property or indexed path, for example 'receptionAddress' or 'addresses.1'.
     * @param  string  $settlements  Search results property or indexed path, for example 'settlements.1'.
     * @param  string|null  $name  Partial or full settlement name. Null uses the address's settlement field.
     * @param  string|null  $districtId  The UUID of the district selected in the form.
     * @return void
     */
    public function getSettlements(string $property, string $settlements, ?string $name = null, ?string $districtId = null): void
    {
        $address = $this->resolveAddress($property);

        $name = trim($name ?? $address['settlement'] ?? '');

        if (mb_strlen($name) < 2) {
            return;
        }

        $area = trim($address['area'] ?? '');
        $district = trim($address['region'] ?? '');

        // Treat blank names, legacy dashes and Kyiv districts as absent for registry search.
        if ($district === '' || $district === '-' || mb_strtoupper($area) === 'М.КИЇВ') {
            $district = null;
        }

        if ($district !== null && ($districtId === null || $area === '')) {
            return;
        }

        try {
            $mapper = objectMapper();

            $query = ['name' => $name];

            if ($district !== null) {
                // The district UUID in the URL limits the search to that district.
                $settlementsData = EHealth::address()->getSettlementsByDistrict($districtId, $query)->validate()
                    ->withDistrict($districtId, $district, $area);
            } else {
                // Limit the general search to the selected area when set.
                if ($area !== '') {
                    $query['region'] = $area;
                }

                $settlementsData = EHealth::address()->getSettlements($query)->validate();
            }

            $exactMatch = $property === 'receptionAddress'
                ? $this->exactSettlementReceptionMatch
                : $this->exactSettlementMatch;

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
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when searching for settlements');
        }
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
     * The address's settlementId is required for the request. A selected streetType
     * restricts the search to that type. An empty type omits the API type filter,
     * allowing results of all street types. eHealth request and validation errors
     * are handled here.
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

        if (empty($settlementId)) {
            return;
        }

        $query = [
            'settlement_id' => $settlementId,
            'name' => trim($name ?? $address['street'] ?? ''),
        ];

        $streetType = trim($address['streetType'] ?? '');

        if ($streetType !== '') {
            $query['type'] = $streetType;
        }

        try {
            $streetsData = EHealth::address()->getStreets($query)->validate();
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle('Error when searching for streets');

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
