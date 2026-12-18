<?php

declare(strict_types=1);

namespace App\View\Components\Forms;

use App\Rules\ExcludeEmptyAddressRegion;
use App\Rules\Zip;
use Illuminate\Contracts\View\View;

class AddressesReception extends Addresses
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
        bool $readonly = false
    ){
        parent::__construct($address, $districts, $settlements, $streets, $class, $readonly, property: 'receptionAddress');
    }

    /**
     * Get the validation rules for the reception address.
     *
     * @param array $address
     * @return array
     */
    public static function getAddressRules(array $address): array
    {
        return [
            'receptionAddress.type' => ['required', 'string'],
            'receptionAddress.country' => ['required', 'string'],
            'receptionAddress.area' => ['required', 'string'],
            'receptionAddress.region' => [new ExcludeEmptyAddressRegion($address['region'] ?? null), 'nullable', 'string'],
            'receptionAddress.settlementType' => ['required', 'string', 'not_in:-'],
            'receptionAddress.settlement' => ['required', 'string'],
            'receptionAddress.settlementId' => ['required', 'string'],
            'receptionAddress.streetType' => ['nullable', 'string'],
            'receptionAddress.street' => ['required_with:receptionAddress.building', 'nullable', 'string'],
            'receptionAddress.building' => ['required_with:receptionAddress.apartment', 'nullable', 'string', self::BUILDING_RULE],
            'receptionAddress.apartment' => ['nullable', 'string'],
            'receptionAddress.zip' => ['nullable', 'string', new Zip()],
        ];
    }

    /**
     * Get the validation messages for the reception address.
     *
     * @return array<string, string>
     */
    public static function getAddressMessages(): array
    {
        return [
            'receptionAddress.type.required' => __('forms.addresses.error.type'),
            'receptionAddress.country.required' => __('forms.addresses.error.country'),
            'receptionAddress.area' => __('forms.addresses.error.area'),
            'receptionAddress.settlementType' => __('forms.addresses.error.settlementType'),
            'receptionAddress.settlement' => __('forms.addresses.error.settlement'),
            'receptionAddress.settlementId.required' => __('forms.addresses.error.settlementId'),
            'receptionAddress.street.required_with' => __('forms.addresses.error.street_required_with'),
            'receptionAddress.building.required_with' => __('forms.addresses.error.building_required_with'),
            'receptionAddress.building' => __('forms.addresses.error.building'),
            'receptionAddress.apartment' => __('forms.addresses.error.apartment'),
            'receptionAddress.zip' => __('forms.addresses.error.zip'),
        ];
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View
    {
        return view('components.forms.addresses-reception');
    }
}
