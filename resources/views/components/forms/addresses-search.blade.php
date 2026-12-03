@php
    natcasesort($dictionaries['STREET_TYPE']);

    $addressTypes = dictionary()->basics()->byName('ADDRESS_TYPE') ?? [];
    $addressCountries = dictionary()->basics()->byName('COUNTRY') ?? [];
@endphp

<div
    x-data="{
        searchStartLength: 2,
        entangledAddress: $wire.entangle('{{ $property }}'),
        {{-- Livewire refreshes the data before it removes the element, so an address that is being deleted
             evaluates its expressions once more when it is already gone --}}
        get address() {
            return this.entangledAddress ?? {};
        },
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
                if (! this.selecting) {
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

                if (! this.selecting) {
                    return;
                }

                this.clearSettlement();
            });
            this.$watch('address.street', value => {
                if (! this.selecting) {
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
                @change="$wire.set('{{ $property }}.country', address.country)"
                required
                id="addressCountry{{ $uid }}"
                @blur="selecting = false"
                {{-- This need to properly set a Kyiv area --}}
                aria-describedby="@error($property . '.country') addressCountryErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error($property . '.country') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="readonly"
            >
                <option :value="address.country" hidden x-text="address.country"></option>

                @forelse ($addressCountries as $country)
                    <option value="{{ $country['code'] }}" @disabled($country['code'] !== 'UA' && !$enableCountry)>
                        {{ $country['description'] }}
                    </option>
                @empty
                @endforelse
            </select>
        </x-forms.listbox>

        @error($property . '.country')
            <p id="addressCountryErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressCountry{{ $uid }}" class="label z-10"> {{ __('forms.country') }} </label>
    </div>

    {{-- ADDRESS TYPE --}}
    <div class="form-group group">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.type"
                required
                id="addressType{{ $uid }}"
                @blur="selecting = false"
                {{-- This need to properly set a Kyiv area --}}
                aria-describedby="@error($property . '.type') addressTypeErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error($property . '.type') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="readonly"
            >
                <option :value="address.type" hidden x-text="address.type"></option>

                @forelse ($addressTypes as $type)
                    <option value="{{ $type['code'] }}" @disabled($type['code'] !== 'RESIDENCE' && !$enableType)>
                        {{ $type['description'] }}
                    </option>
                @empty
                @endforelse
            </select>
        </x-forms.listbox>

        @error($property . '.type')
            <p id="addressTypeErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressType{{ $uid }}" class="label z-10"> {{ __('forms.address_type') }} </label>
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

        @error($property . '.settlementId')
            <p id="addressSettlementIdErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressSettlementId{{ $uid }}" class="label z-10"> {{ __('forms.settlement_id') }} </label>
    </div>


    {{-- AREA --}}
    <div class="form-group group !z-[28]">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model.live="address.area"
                required
                id="addressArea{{ $uid }}"
                @blur="selecting = false"
                @change="address.settlement = null"
                {{-- This need to properly set a Kyiv area --}}
                aria-describedby="@error($property . '.area') addressAreaErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error($property . '.area') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="readonly"
            >
                <option value="_placeholder_" hidden>-- {{ __('forms.select') }} --</option>

                @forelse ($regions as $regionItem)
                    <option value="{{ $regionItem['name'] }}">{{ $regionItem['name'] }}</option>
                @empty
                @endforelse
            </select>
        </x-forms.listbox>

        @error($property . '.area')
            <p id="addressAreaErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressArea{{ $uid }}" class="label z-10"> {{ __('forms.area') }} </label>
    </div>

    {{-- REGION --}}
    <div
        class="form-group group !z-[27]"
        {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
        x-data="{
            showTo: false,
            districtsState: $wire.entangle('districts{{ $suggestionsSuffix }}'),
            {{-- The slot of an address that was just added holds nothing yet --}}
            get districts() {
                return this.districtsState ?? [];
            },
            set districts(value) {
                this.districtsState = value;
            },
            initialized: false,
            init() {
                if (this.readonly) {
                    return;
                }

                // tracking changes of region, but skip first time
                this.$watch('address.region', value => {
                    if (! this.initialized) {
                        this.initialized = true;

                        return; // do nothing at first time
                    }

                    if (this.selecting || address.area === 'М.КИЇВ') return;

                    if (! value || value.length < searchStartLength) {
                        this.showTo = false;
                        return;
                    }

                    $wire.call('updateRegion', '{{ $property }}', 'districts{{ $suggestionsSuffix }}', value).then(() => this.showTo = true);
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
            @blur="
                selecting = false;
                districts = [];
            "
            type="text"
            placeholder=" "
            id="addressRegion{{ $uid }}"
            autocomplete="off"
            aria-describedby="@error($property . '.region') addressRegionErrorHelp{{ $uid }} @enderror"
            x-ref="regionInput"
            class="input pe-16! @error($property . '.region') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- The registry holds no districts for Kyiv, so the field is filled by hand there instead of being closed --}}
            :disabled="! address.area || readonly"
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

                    <div x-show="! districts || (Array.isArray(districts) && districts.length === 0)" x-cloak>
                        <li class="cursor-default px-4 py-2">{{ __('forms.nothing_found') }}</li>
                    </div>
                </ul>
            </x-forms.listbox>
        </div>

        @error($property . '.region')
            <p id="addressRegionErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressRegion{{ $uid }}" class="label z-10"> {{ __('forms.region') }} </label>
    </div>

    {{-- TYPE --}}
    <div class="form-group group !z-[26]">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.settlementType"
                required
                @blur="selecting = false"
                id="addressSettlementType{{ $uid }}"
                aria-describedby="@error($property . '.settlementType') addressSettlementTypeErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error($property . '.settlementType') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="! address.area || readonly"
            >
                <option value="_placeholder_" selected hidden>-- {{ __('forms.select') }} --</option>

                @isset($dictionaries['SETTLEMENT_TYPE'])
                    @foreach ($dictionaries['SETTLEMENT_TYPE'] as $key => $type)
                        <option
                            class="normal-case"
                            {{ isset($address['settlementType']) && $address['settlementType'] === $key ? 'selected': '' }}
                            value="{{ $key }}"
                        >
                            {{ $type }}
                        </option>
                    @endforeach
                @endisset
            </select>
        </x-forms.listbox>

        @error($property . '.settlementType')
            <p id="addressSettlementTypeErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressSettlementType{{ $uid }}" class="label z-10"> {{ __('forms.settlement_type') }} </label>
    </div>

    {{-- SETTLEMENT --}}
    <div
        class="form-group group !z-[25] self-start"
        {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
        x-data="{
            showTo: false,
            settlementsState: $wire.entangle('settlements{{ $suggestionsSuffix }}'),
            get settlements() {
                return this.settlementsState ?? [];
            },
            set settlements(value) {
                this.settlementsState = value;
            },
            initialized: false,
            exactSearch: $wire.entangle('exactSettlementMatch'),
            init() {
                if (this.readonly) {
                    return;
                }

                this.$watch('address.settlement', value => {
                    // tracking changes of settlement, but skip first time
                    if (! this.initialized) {
                        this.initialized = true;

                        return; // do nothing at first time
                    }

                    if (this.selecting || address.area === 'М.КИЇВ') return;

                    if (! value || value.length < searchStartLength) {
                        this.showTo = false;
                        return;
                    }

                    $wire.call('updateSettlement', '{{ $property }}', 'settlements{{ $suggestionsSuffix }}', value).then(() =>  this.showTo = true);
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
                @change="
                    showTo = false;
                    settlements = [];
                "
                @blur="selecting = false"
                required
                type="text"
                placeholder=" "
                id="addressSettlement{{ $uid }}"
                autocomplete="off"
                aria-describedby="@error($property . '.settlement') addressSettlementErrorHelp{{ $uid }} @enderror"
                x-ref="settlementInput"
                class="input pe-16! @error($property . '.settlement') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="! address.settlementType || address.area === 'М.КИЇВ' || readonly"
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
                    @click.away="showTo = false"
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

                        <div x-show="! settlements || (Array.isArray(settlements) && settlements.length === 0)" x-cloak>
                            <li class="cursor-default px-4 py-2">{{ __('forms.nothing_found') }}</li>
                        </div>
                    </ul>
                </x-forms.listbox>
            </div>

            @error($property . '.settlement')
                <p id="addressSettlementErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
            @enderror

            <label for="addressSettlement{{ $uid }}" class="label z-10"> {{ __('forms.settlement') }} </label>
        </div>

        <div class="mt-2 flex items-center gap-2">
            <input
                type="checkbox"
                id="exactSettlementSearch{{ $uid }}"
                class="default-checkbox text-blue-500 focus:ring-blue-200"
                x-model="exactSearch"
                :checked="exactSearch"
                :disabled="! address.settlementType || address.area === 'М.КИЇВ' || readonly"
            />
            <label
                for="exactSettlementSearch{{ $uid }}"
                class="text-xs font-medium text-gray-500 dark:text-gray-300"
            >{{ __('Шукати по точному співпадінню назви') }}</label>
        </div>
    </div>

    {{-- STREET_TYPE --}}
    <div class="form-group group !z-[24]">
        <x-forms.listbox :is-clearable="true">
            <select
                x-model="address.streetType"
                id="addressStreetType{{ $uid }}"
                @blur="selecting = false"
                aria-describedby="@error($property . '.streetType') addressStreetTypeErrorHelp{{ $uid }} @enderror"
                class="input-select text-gray-800 @error($property . '.streetType') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :disabled="! address.settlement || readonly"
            >
                <option value="_placeholder_" selected hidden>-- {{ __('forms.select') }} --</option>

                @if ($dictionaries['STREET_TYPE'])
                    @foreach ($dictionaries['STREET_TYPE'] as $key => $type)
                        <option
                            class="normal-case"
                            {{ isset($address['streetType']) && $address['streetType'] === $key ? 'selected': '' }}
                            value="{{ $key }}"
                        >
                            {{ $type }}
                        </option>
                    @endforeach
                @endif
            </select>
        </x-forms.listbox>

        @error($property . '.streetType')
            <p id="addressStreetTypeErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressStreetType{{ $uid }}" class="label absolute z-20"> {{ __('forms.street_type') }} </label>
    </div>

    {{-- STREET --}}
    <div
        class="form-group group !z-[23] self-start"
        {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
        x-data="{
            showTo: false,
            streetsState: $wire.entangle('streets{{ $suggestionsSuffix }}'),
            get streets() {
                return this.streetsState ?? [];
            },
            set streets(value) {
                this.streetsState = value;
            },
            initialized: false,
            init() {
                if (this.readonly) {
                    return;
                }

                this.$watch('address.street', value => {
                    // tracking changes of settlement, but skip first time
                    if (! this.initialized) {
                        this.initialized = true;

                        return; // at first time do nothing
                    }

                    // skip when selecting from dropdown
                    if (this.selecting) {
                        return;
                    }

                    if (! value || value.length < searchStartLength) {
                        this.showTo = false;
                        return;
                    }

                    $wire.call('updateStreet', '{{ $property }}', 'streets{{ $suggestionsSuffix }}', value).then(() => this.showTo = true);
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
            @change="
                showTo = false;
                streets = [];
            "
            @blur="selecting = false"
            type="text"
            placeholder=" "
            id="addressStreet{{ $uid }}"
            autocomplete="off"
            aria-describedby="@error($property . '.street') addressStreetErrorHelp{{ $uid }} @enderror"
            x-ref="streetInput"
            class="input pe-16! @error($property . '.street') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            :disabled="(! address.settlementType && ! selecting) || readonly"
        />
        <span aria-hidden="true" class="selection-chevron selection-input-chevron"></span>

        <x-forms.listbox
            panel="div"
            x-cloak
            x-show="showTo"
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

                <div x-show="! streets || (Array.isArray(streets) && streets.length === 0)" x-cloak>
                    <li class="cursor-default px-4 py-2">{{ __('forms.nothing_found') }}</li>
                </div>
            </ul>
        </x-forms.listbox>

        @error($property . '.street')
            <p id="addressStreetErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressStreet{{ $uid }}" class="label z-10"> {{ __('forms.street') }} </label>
    </div>

    {{-- BUILDING --}}
    <div class="form-group group !z-[22]">
        <input
            x-model="address.building"
            type="text"
            placeholder=" "
            id="addressBuilding{{ $uid }}"
            aria-describedby="@error($property . '.building') addressBuildingErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.building') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            :disabled="! address.street || readonly"
        />

        @error($property . '.building')
            <p id="addressBuildingErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressBuilding{{ $uid }}" class="label z-10"> {{ __('forms.building') }} </label>
    </div>

    {{-- APARTMENT --}}
    <div class="form-group group !z-[21]">
        <input
            x-model="address.apartment"
            type="text"
            placeholder=" "
            id="addressApartment{{ $uid }}"
            aria-describedby="@error($property . '.apartment') addressApartmentErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.apartment') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            :disabled="! address.street || readonly"
        />

        @error($property . '.apartment')
            <p id="addressApartmentErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressApartment{{ $uid }}" class="label z-10"> {{ __('forms.apartment') }} </label>
    </div>

    {{-- ZIP --}}
    <div class="form-group group">
        <input
            x-model="address.zip"
            type="text"
            x-mask="99999"
            placeholder=" "
            id="addressZip{{ $uid }}"
            aria-describedby="@error($property . '.zip') addressZipErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.zip') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            :disabled="! address.street || readonly"
        />

        @error($property . '.zip')
            <p id="addressZipErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressZip{{ $uid }}" class="label z-10"> {{ __('forms.zip_code') }} </label>
    </div>
</div>
