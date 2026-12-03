@php
    natcasesort($dictionaries['STREET_TYPE']);

    $addressTypes = dictionary()->basics()->byName('ADDRESS_TYPE') ?? [];
    $addressCountries = dictionary()->basics()->byName('COUNTRY') ?? [];
@endphp

<div
    x-data="{
        searchStartLength: 2,
        address: $wire.entangle('receptionAddress'),
        readonly: {{ $readonly ? 'true' : 'false' }},
        selecting: false,
        clearStreet() {
            this.address.building = '';
            this.address.apartment = '';
            this.address.zip = '';
        },
        clearSettlement() {
            this.address.streetType = '';
            this.address.street = '';
            this.clearStreet();
        },
        clearRegion() {
            this.address.settlementType = '';
            this.address.settlement = '';
            this.address.settlementId = '';
            this.clearSettlement();
        },
        clearArea() {
            this.address.region = '';
            this.clearRegion();
        },
        init() {
            if (this.readonly) {
                return;
            }

            this.$watch('address.area', value => {
                    this.clearArea();
            });
            this.$watch('address.region', value => {
                    if (!this.selecting) {
                        return;
                    }

                    this.clearRegion();
            });
            this.$watch('address.settlement', value => {
                    if (this.address.area === 'М.КИЇВ') {
                        this.address.settlementType = 'CITY';
                        this.address.settlement = 'Київ';
                        this.address.settlementId = 'adaa4abf-f530-461c-bcbf-a0ac210d955b';

                        return;
                    }

                    if (!this.selecting) {
                        return;
                    }

                    this.clearSettlement();
            });
            this.$watch('address.street', value => {
                if (!this.selecting) {
                    return;
                }

                this.clearStreet();
            });
        }
    }"
    x-init="init()"
    class="{{ $class }}"
>
    {{-- COUNTRY --}}
    <div class="form-group group">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.country"
                required
                id="addressCountryReception"
                @blur="selecting = false"
                {{-- This need to properly set a Kyiv area --}}
                aria-describedby="@error('receptionAddress.country') addressCountryErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error('receptionAddress.country') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="readonly"
            >
                <option :value="address.country" hidden x-text="address.country"></option>

                @forelse ($addressCountries as $country)
                    <option value="{{ $country['code'] }}" @disabled($country['code'] !== 'UA')>
                        {{ $country['description'] }}
                    </option>
                @empty
                @endforelse
            </select>
        </x-forms.listbox>

        @error('receptionAddress.country')
            <p id="addressCountryErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressCountryReception" class="label z-10"> {{ __('forms.country') }} </label>
    </div>

    {{-- ADDRESS TYPE --}}
    <div class="form-group group">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.type"
                required
                id="addressTypeReception"
                @blur="selecting = false"
                {{-- This need to properly set a Kyiv area --}}
                aria-describedby="@error('receptionAddress.type') addressTypeErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error('receptionAddress.type') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="readonly"
            >
                <option :value="address.type" hidden x-text="address.type"></option>

                @forelse ($addressTypes as $type)
                    <option value="{{ $type['code'] }}" @disabled($type['code'] !== 'RECEPTION')>
                        {{ $type['description'] }}
                    </option>
                @empty
                @endforelse
            </select>
        </x-forms.listbox>

        @error('receptionAddress.type')
            <p id="addressTypeErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressTypeReception" class="label z-10"> {{ __('forms.address_type') }} </label>
    </div>

    {{-- SETTLEMENT ID --}}
    <div class="form-group group">
        <input
            required
            x-model="address.settlementId"
            type="text"
            placeholder=" "
            id="addressSettlementId{{ $uid }}"
            value="{{ $address['settlementId'] ?? '-' }}"
            class="input peer"
            disabled
        />

        @error('receptionAddress.settlementId')
            <p id="addressSettlementIdErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressSettlementId{{ $uid }}" class="label z-10">
            {{ __('forms.settlement_id') }}
        </label>
    </div>

    {{-- AREA --}}
    <div class="form-group group !z-[18]">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model.live="address.area"
                required
                id="addressRArea"
                @blur="selecting=false"
                @change="address.settlement=null" {{-- This need to properly set a Kyiv area --}}
                aria-describedby="@error('receptionAddress.area') addressRAreaErrorHelp @enderror"
                class="input-select text-gray-800 @error('receptionAddress.area') input-error border-red-500 focus:border-red-500 @enderror peer"
                :disabled="readonly"
            >
                <option value="_placeholder_" hidden>-- {{ __('forms.select') }} --</option>

                @forelse ($regions as $regionItem)
                    <option value="{{ $regionItem['name'] }}">
                        {{ $regionItem['name'] }}
                    </option>
                @empty
                @endforelse

            </select>
        </x-forms.listbox>

        @error('receptionAddress.area')
            <p id="addressRAreaErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRArea" class="label z-10">
            {{ __('forms.area') }}
        </label>
    </div>

    {{-- REGION --}}
    <div class="form-group group !z-[17]"
         {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
         x-data="{
            showTo: false,
            districts: $wire.entangle('receptionDistricts'),
            initialized: false,
            init() {
                if (this.readonly) {
                    return;
                }

                // tracking changes of region, but skip first time
                this.$watch('address.region', value => {
                    if (!this.initialized) {
                        this.initialized = true;

                        return; // do nothing at first time
                    }

                    if (this.selecting || address.area === 'М.КИЇВ') return;

                    if (!value || value.length < searchStartLength) {
                        this.showTo = false;
                        return;
                    }

                    $wire.call('updateRegion', 'receptionAddress', 'receptionDistricts', value).then(() => this.showTo = true);
                });

                // when Livewire returned districts — decide to show dropdown or not
                this.$watch('districts', value => {
                    if (this.selecting) {
                        return;
                    }

                    this.showTo = Array.isArray(value) && value.length > 0;
                });
            }
        }"
         x-init="init()"
    >
        <input
            x-model.debounce.400ms="address.region"
            @keydown.escape="showTo = false"
            @change="showTo = false"
            @blur="selecting = false; districts = []"
            type="text"
            placeholder=" "
            id="addressRRegion"
            autocomplete="off"
            aria-describedby="@error('receptionAddress.region') addressRRegionErrorHelp @enderror"
            x-ref="regionInput"
            class="input pe-16! @error('receptionAddress.region') input-error border-red-500 focus:border-red-500 @enderror peer"
            :disabled="!address.area || address.area === 'М.КИЇВ' || readonly"
        />
        <button
            type="button"
            x-cloak
            @mousedown.prevent
            aria-label="{{ __('forms.clear_selection') }}"
            class="selection-clear selection-input-clear"
            x-show="address.region && !readonly"
            @click="address.region = ''; clearRegion(); showTo = false; $refs.regionInput.focus()"
        >
            @icon('close', 'size-4')
        </button>
        <span aria-hidden="true" class="selection-chevron selection-input-chevron"></span>

        <div x-show="showTo" x-cloak>
            <x-forms.listbox
                panel="div"
                x-on:click.away="showTo = false"
                x-transition
            >
                <ul class="text-sm" aria-labelledby="dropdownHoverButton">
                    <template x-for="district in districts" :key="district.id">
                        <li
                            x-on:mousedown.stop="
                                selecting = true;
                                showTo = false;

                                address.region = district.name.replace(/'/g, '\'');
                            "
                            class="selection-option"
                        >
                            <span x-text="district.name"></span>
                        </li>
                    </template>

                    <div x-show="!districts || (Array.isArray(districts) && districts.length === 0)" x-cloak>
                        <li class="cursor-default px-4 py-2">
                            {{ __('forms.nothing_found') }}
                        </li>
                    </div>
                </ul>
            </x-forms.listbox>
        </div>

        @error('receptionAddress.region')
            <p id="addressRRegionErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRRegion" class="label z-10">
            {{ __('forms.region') }}
        </label>
    </div>

    {{-- TYPE --}}
    <div class="form-group group !z-[16]">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.settlementType"
                required
                @blur="selecting=false"
                id="addressRSettlementType"
                aria-describedby="@error('receptionAddress.settlementType') addressRSettlementTypeErrorHelp @enderror"
                class="input-select text-gray-800 @error('receptionAddress.settlementType') input-error border-red-500 focus:border-red-500 @enderror peer"
                :disabled="!address.area || readonly"
            >
                <option value="_placeholder_" selected hidden>-- {{ __('forms.select') }} --</option>

                @isset($dictionaries['SETTLEMENT_TYPE'])
                    @foreach($dictionaries['SETTLEMENT_TYPE'] as $key => $type)
                        <option class="normal-case"
                                {{ isset($address['settlementType']) && $address['settlementType'] === $key ? 'selected': ''}}
                                value="{{ $key }}"
                        >
                            {{ $type }}
                        </option>
                    @endforeach
                @endisset
            </select>
        </x-forms.listbox>

        @error('receptionAddress.settlementType')
            <p id="addressRSettlementTypeErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRSettlementType" class="label z-10">
            {{ __('forms.settlement_type') }}
        </label>
    </div>

    {{-- SETTLEMENT --}}
    <div class="form-group group !z-[15] self-start"
         {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
         x-data="{
            showTo: false,
            settlements: $wire.entangle('receptionSettlements'),
            initialized: false,
            exactSearch: $wire.entangle('exactSettlementReceptionMatch'),
            init() {
                if (this.readonly) {
                    return;
                }

                this.$watch('address.settlement', value => {
                    // tracking changes of settlement, but skip first time
                    if (!this.initialized) {
                        this.initialized = true;

                        return; // do nothing at first time
                    }

                    if (this.selecting || address.area === 'М.КИЇВ') return;

                    if (!value || value.length < searchStartLength) {
                        this.showTo = false;
                        return;
                    }

                    $wire.call('updateSettlement', 'receptionAddress', 'receptionSettlements', value).then(() =>  this.showTo = true);
                });

                // when Livewire returned settlements — decide to show dropdown or not
                this.$watch('settlements', value => {
                    if (this.selecting) {
                        return;
                    }

                    this.showTo = Array.isArray(value) && value.length > 0;
                });
            }
        }"
         x-init="init()"
    >
        <div class="relative">
            <input
                x-model.debounce.400ms="address.settlement"
                @keydown.escape="showTo = false"
                @change="showTo = false; settlements = []"
                @blur="selecting = false"
                required
                type="text"
                placeholder=" "
                id="addressRSettlement"
                autocomplete="off"
                aria-describedby="@error('receptionAddress.settlement') addressRSettlementErrorHelp @enderror"
                x-ref="settlementInput"
                class="input pe-16! @error('receptionAddress.settlement') input-error border-red-500 focus:border-red-500 @enderror peer"
                :disabled="!address.settlementType || address.area === 'М.КИЇВ' || readonly"
            />
            <button
                type="button"
                x-cloak
                @mousedown.prevent
                aria-label="{{ __('forms.clear_selection') }}"
                class="selection-clear selection-input-clear"
                x-show="address.settlement && !readonly"
                @click="address.settlement = ''; address.settlementId = ''; clearSettlement(); showTo = false; $refs.settlementInput.focus()"
            >
                @icon('close', 'size-4')
            </button>
            <span aria-hidden="true" class="selection-chevron selection-input-chevron"></span>

            <div x-show="showTo && address.area !== 'М.КИЇВ'" x-cloak>
                <x-forms.listbox
                    panel="div"
                    x-on:click.away="showTo = false"
                    x-transition
                >
                    <ul class="text-sm" aria-labelledby="dropdownHoverButton">
                        <template x-for="settlement in settlements" :key="settlement.id">
                            <li
                                x-on:mousedown.stop="
                                    selecting = true;
                                    showTo = false;

                                    address.settlement = settlement.name.replace(/'/g, '\'');
                                    address.settlementId = settlement.id;
                                "
                                class="selection-option"
                            >
                                <span x-text="settlement.name"></span>
                            </li>
                        </template>

                        <div x-show="!settlements || (Array.isArray(settlements) && settlements.length === 0)" x-cloak>
                            <li class="cursor-default px-4 py-2">
                                {{ __('forms.nothing_found') }}
                            </li>
                        </div>
                    </ul>
                </x-forms.listbox>
            </div>

            @error('receptionAddress.settlement')
                <p id="addressRSettlementErrorHelp" class="text-error">
                    {{ $message }}
                </p>
            @enderror

            <label for="addressRSettlement" class="label z-10">
                {{ __('forms.settlement') }}
            </label>
        </div>

        <div class="mt-2 flex items-center gap-2">
            <input
                type="checkbox"
                id="exactSettlementSearch"
                class="default-checkbox text-blue-500 focus:ring-blue-200"
                x-model="exactSearch"
                :checked="exactSearch"
                :disabled="!address.settlementType || address.area === 'М.КИЇВ' || readonly"
            >
            <label for="exactSettlementSearch" class="text-xs font-medium text-gray-500 dark:text-gray-300">{{ __('Шукати по точному співпадінню назви') }}</label>
        </div>
    </div>

    {{-- STREET_TYPE --}}
    <div class="form-group group !z-[14]">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.streetType"
                id="addressRStreetType"
                @blur="selecting=false"
                aria-describedby="@error('receptionAddress.streetType') addressRStreetTypeErrorHelp @enderror"
                class="input-select text-gray-800 @error('receptionAddress.streetType') input-error border-red-500 focus:border-red-500 @enderror peer"
                :disabled="!address.settlement || readonly"
            >
                <option value="_placeholder_" selected hidden>-- {{ __('forms.select') }} --</option>

                @if($dictionaries['STREET_TYPE'])
                    @foreach($dictionaries['STREET_TYPE'] as $key => $type)
                        <option class="normal-case"
                                {{ isset($address['streetType']) && $address['streetType'] === $key ? 'selected': ''}}
                                value="{{ $key }}"
                        >
                            {{ $type }}
                        </option>
                    @endforeach
                @endif
            </select>
        </x-forms.listbox>

        @error('receptionAddress.streetType')
            <p id="addressRStreetTypeErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRStreetType" class="label absolute z-20">
            {{ __('forms.street_type') }}
        </label>
    </div>

    {{-- STREET --}}
    <div class="form-group group !z-[13] self-start"
         {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
         x-data="{
            showTo: false,
            streets: $wire.entangle('receptionStreets'),
            initialized: false,
            init() {
                if (this.readonly) {
                    return;
                }

                this.$watch('address.street', value => {
                    // tracking changes of settlement, but skip first time
                    if (!this.initialized) {
                        this.initialized = true;

                        return; // at first time do nothing
                    }

                    // skip when selecting from dropdown
                    if (this.selecting) {
                        return;
                    }

                    if (!value || value.length < searchStartLength) {
                        this.showTo = false;
                        return;
                    }

                    $wire.call('updateStreet', 'receptionAddress', 'receptionStreets', value).then(() => this.showTo = true);
                });

                // when Livewire returned streets — decide to show dropdown or not
                this.$watch('streets', value => {
                    if (this.selecting) {
                        return;
                    }

                    this.showTo = Array.isArray(value) && value.length > 0;
                });
            }
        }"
         x-init="init()"
    >
        <input
            x-model.debounce.400ms="address.street"
            @keydown.escape="showTo = false"
            @change="showTo = false; streets = []"
            @blur="selecting = false"
            type="text"
            placeholder=" "
            id="addressRStreet"
            autocomplete="off"
            aria-describedby="@error('receptionAddress.street') addressRStreetErrorHelp @enderror"
            x-ref="streetInput"
            class="input pe-16! @error('receptionAddress.street') input-error border-red-500 focus:border-red-500 @enderror peer"
            :disabled="(!address.settlementType && !selecting) || readonly"
        />
        <span aria-hidden="true" class="selection-chevron selection-input-chevron"></span>

        <x-forms.listbox
            panel="div"
            x-cloak x-show="showTo"
            @click.away="showTo = false"

            x-transition
        >
            <x-slot:clear
                class="selection-input-clear"
                x-show="address.street && !readonly"
                @click="address.street = ''; clearStreet(); showTo = false; $refs.streetInput.focus()"
            ></x-slot:clear>

            <ul class="text-sm" aria-labelledby="dropdownHoverButton">
                <template x-for="street in streets" :key="street.id">
                    <li
                        x-on:mousedown.stop="
                            selecting = true;
                            showTo = false;

                            address.street = street.name.replace(/'/g, '\'');
                        "
                        class="selection-option"
                    >
                        <span x-text="street.name"></span>
                    </li>
                </template>

                <div x-show="!streets || (Array.isArray(streets) && streets.length === 0)" x-cloak>
                    <li class="cursor-default px-4 py-2">
                        {{ __('forms.nothing_found') }}
                    </li>
                </div>
            </ul>
        </x-forms.listbox>


        @error('receptionAddress.street')
            <p id="addressRStreetErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRStreet" class="label z-10">
            {{ __('forms.street') }}
        </label>
    </div>

    {{-- BUILDING --}}
    <div class="form-group group !z-[12]">
        <input
            x-model="address.building"
            type="text"
            placeholder=" "
            id="addressRBuilding"
            aria-describedby="@error('receptionAddress.building') addressRBuildingErrorHelp @enderror"
            class="input @error('receptionAddress.building') input-error border-red-500 focus:border-red-500 @enderror peer"
            :disabled="!address.street || readonly"
        />

        @error('receptionAddress.building')
            <p id="addressRBuildingErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRBuilding" class="label z-10">
            {{ __('forms.building') }}
        </label>
    </div>

    {{-- APARTMENT --}}
    <div class="form-group group !z-[11]">
        <input
            x-model="address.apartment"
            type="text"
            placeholder=" "
            id="addressRApartment"
            aria-describedby="@error('receptionAddress.apartment') addressRApartmentErrorHelp @enderror"
            class="input @error('receptionAddress.apartment') input-error border-red-500 focus:border-red-500 @enderror peer"
            :disabled="!address.street || readonly"
        />

        @error('receptionAddress.apartment')
            <p id="addressRApartmentErrorHelp" class="text-error">
                {{ $message}}
            </p>
        @enderror

        <label for="addressRApartment" class="label z-10">
            {{ __('forms.apartment') }}
        </label>
    </div>

    {{-- ZIP --}}
    <div class="form-group group">
        <input
            x-model="address.zip"
            type="text"
            x-mask="99999"
            placeholder=" "
            id="addressRZip"
            aria-describedby="@error('receptionAddress.zip') addressRZipErrorHelp @enderror"
            class="input @error('receptionAddress.zip') input-error border-red-500 focus:border-red-500 @enderror peer"
            :disabled="!address.street || readonly"
        />

        @error('receptionAddress.zip')
            <p id="addressRZipErrorHelp" class="text-error">
                {{ $message }}
            </p>
        @enderror

        <label for="addressRZip" class="label z-10">
            {{ __('forms.zip_code') }}
        </label>
    </div>
</div>
