<?php

declare(strict_types=1);

namespace App\View\Components\Forms;

use App\Rules\ExcludeEmptyAddressRegion;
use App\Rules\Zip;
use Illuminate\Contracts\View\View;

class AddressesSearch extends Addresses
{
    /**
     * Create a new component instance.
     */
    public function __construct(
        array $address,
        array $districts,
        array $settlements,
        array $streets,
        string $class,
        bool $readonly = false,
        string $property = 'address',
        bool $enableType = false,
        bool $enableCountry = false,
        public bool $settlementTypeRequired = true
    ) {
        parent::__construct($address, $districts, $settlements, $streets, $class, $readonly, $property, $enableType, $enableCountry);
    }

    /**
     * Get the validation rules for the main address.
     *
     * @param array $address
     * @return array
     */
    public static function getAddressRules(array $address): array
    {
        return [
            'address.type' => ['required', 'string'],
            'address.country' => ['required', 'string'],
            'address.area' => ['required', 'string'],
            'address.region' => [new ExcludeEmptyAddressRegion($address['region'] ?? null), 'nullable', 'string'],
            'address.settlementType' => ['required', 'string', 'not_in:-'],
            'address.settlement' => ['required', 'string'],
            'address.settlementId' => ['required', 'string'],
            'address.streetType' => ['nullable', 'string'],
            'address.street' => ['required_with:address.building', 'nullable', 'string'],
            'address.building' => ['required_with:address.apartment', 'nullable', 'string', self::BUILDING_RULE],
            'address.apartment' => ['nullable', 'string'],
            'address.zip' => ['nullable', 'string', new Zip()],
        ];
    }

    /**
     * Get the validation messages for the main address.
     *
     * @return array<string, string>
     */
    public static function getAddressMessages(): array
    {
        return [
            'address.type.required' => __('forms.addresses.error.type'),
            'address.country.required' => __('forms.addresses.error.country'),
            'address.area' => __('forms.addresses.error.area'),
            'address.settlementType' => __('forms.addresses.error.settlementType'),
            'address.settlement' => __('forms.addresses.error.settlement'),
            'address.settlementId.required' => __('forms.addresses.error.settlementId'),
            'address.street.required_with' => __('forms.addresses.error.street_required_with'),
            'address.building.required_with' => __('forms.addresses.error.building_required_with'),
            'address.building' => __('forms.addresses.error.building'),
            'address.apartment' => __('forms.addresses.error.apartment'),
            'address.zip' => __('forms.addresses.error.zip'),
        ];
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View
    {
        return view('components.forms.addresses-search');
    }
}
