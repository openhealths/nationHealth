@php
    natcasesort($dictionaries['STREET_TYPE']);

    $addressTypes = dictionary()->basics()->byName('ADDRESS_TYPE');
    $addressCountries = dictionary()->basics()->byName('COUNTRY');
    $exactSettlementMatchProperty = $searchResultsSuffix === ''
        ? 'exactSettlementMatch'
        : 'exactSettlementMatches' . $searchResultsSuffix;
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
        selectionArea: null,
        areas: @js(array_values($regions ?? [])),
        rememberArea(area) {
            if (area?.id && area.name) {
                this.areas = this.areas.filter(option => option.id !== area.id
                    && option.name.toLocaleLowerCase('uk-UA') !== area.name.toLocaleLowerCase('uk-UA'));
                this.areas.push({ id: area.id, name: area.name });
            }
        },
        selectedDistrict: null,
        // Keep the registry district separately from a manually entered name.
        selectedSettlement: null,
        // Keep the original UUID for district checks while editing the settlement name.
        settlementSearchId: null,
        settlementQuery: null,
        districtLookup: null,
        async resolveDistrictMode(retry = false) {
            const id = this.address.settlementId || this.settlementSearchId;
            const area = this.address.area;

            if (!id || (this.selectedSettlement?.id === id && this.selectedSettlement.area === area
                && (!retry || this.selectedSettlement.settlementType))) {
                return true;
            }

            // Focus can retry a failed lookup or missing type; input and blur reuse its result.
            if (this.districtLookup?.id !== id || this.districtLookup.area !== area
                || (retry && !this.districtLookup.pending)) {
                this.districtLookup = { id, area, pending: true, promise: $wire.call('getSettlementDetails', id).catch(() => null) };
            }

            const lookup = this.districtLookup;
            const details = await lookup.promise;
            lookup.pending = false;

            if (details?.id === id && (this.address.settlementId || this.settlementSearchId) === id && this.address.area === area) {
                this.selectedSettlement = { id, region: details.region, area, settlementType: details.settlementType };

                if (this.address.settlementId === id && details.settlementType) {
                    this.address.settlementType = details.settlementType;
                }

                const district = this.address.region;

                // Saved addresses keep the district name. Recover its UUID from the settlement details.
                if (details.districtId && district?.trim() && area?.trim()
                    && details.region?.trim().toLocaleLowerCase('uk-UA') === district.trim().toLocaleLowerCase('uk-UA')
                    && details.area?.trim().toLocaleLowerCase('uk-UA') === area.trim().toLocaleLowerCase('uk-UA')) {
                    this.selectedDistrict = { id: details.districtId, name: district, area };
                }

                return true;
            }

            return false;
        },
        get checkingSettlementType() {
            return this.districtLookup?.pending === true
                && this.districtLookup.id === this.address.settlementId
                && this.districtLookup.area === this.address.area;
        },
        get registeredSettlementType() {
            return this.address.settlementId && this.selectedSettlement?.id === this.address.settlementId
                && this.selectedSettlement.area === this.address.area
                ? this.selectedSettlement.settlementType ?? null
                : null;
        },
        get allowsCustomDistrict() {
            return this.selectedSettlement?.region === null
                && this.selectedSettlement.area === this.address.area
                && (!this.address.settlementId || this.selectedSettlement.id === this.address.settlementId);
        },
        get canSelectDistrict() {
            const { settlementId, area } = this.address;

            return !settlementId || (this.selectedSettlement?.id === settlementId && this.selectedSettlement.area === area);
        },
        get districtId() {
            if (this.selectedDistrict?.name === this.address.region && this.selectedDistrict?.area === this.address.area) {
                return this.selectedDistrict?.id ?? null;
            }

            return null;
        },
        finishStreetQuery(input) {
            if (!this.selecting) {
                input.value = input.value.trim();
                this.address.street = input.value;
            }

            this.selecting = false;
        },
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
            this.settlementQuery = null;
            this.selectedSettlement = null;
            this.settlementSearchId = null;
            this.districtLookup = null;
            this.address.settlementType = '';
            this.address.settlement = '';
            this.address.settlementId = '';
            this.clearSettlement();
        },
        clearArea() {
            this.selectedDistrict = null;
            this.address.region = '';
            this.clearRegion();
        },
        selectDistrict(district) {
            if (!this.canSelectDistrict) {
                return;
            }

            this.selecting = false;
            const keepSettlement = this.address.settlementId && this.address.settlement
                && district.area.trim().toLocaleLowerCase('uk-UA') === this.address.area?.trim().toLocaleLowerCase('uk-UA')
                && this.selectedSettlement.region?.trim().toLocaleLowerCase('uk-UA') === district.name.trim().toLocaleLowerCase('uk-UA');

            if (!keepSettlement && district.area !== this.address.area) {
                this.selectionArea = district.area;
                this.address.area = district.area;
            }

            this.address.region = district.name;
            this.selectedDistrict = { id: district.id, name: district.name, area: this.address.area };

            // Filling the current settlement's registry district leaves its address fields intact.
            if (!keepSettlement) {
                this.clearRegion();
            }
        },
        async selectSettlement(settlement) {
            const needsType = !settlement.settlementType;
            const sameArea = settlement.area?.trim().toLocaleLowerCase('uk-UA') === this.address.area?.trim().toLocaleLowerCase('uk-UA');
            const sameSettlement = settlement.id === this.address.settlementId && sameArea;
            const previousSettlementId = this.address.settlementId || this.settlementSearchId;
            const keepCustomDistrict = settlement.region === null
                && settlement.id === previousSettlementId && sameArea;
            this.selecting = false;
            this.settlementQuery = null;

            if (settlement.area !== this.address.area) {
                this.selectionArea = settlement.area;
                this.address.area = settlement.area;
            }

            if (!keepCustomDistrict) {
                this.address.region = settlement.region;
            }

            this.selectedSettlement = { id: settlement.id, region: settlement.region, area: settlement.area, settlementType: settlement.settlementType };
            this.settlementSearchId = null;
            this.districtLookup = null;
            this.selectedDistrict = settlement.districtId
                ? { id: settlement.districtId, name: settlement.region, area: settlement.area }
                : null;
            this.address.settlementType = settlement.settlementType ?? (sameSettlement ? (this.address.settlementType ?? '') : '');
            this.address.settlement = settlement.name;
            this.address.settlementId = settlement.id;

            if (!sameSettlement) {
                this.clearSettlement();
            }

            if (!needsType) {
                return;
            }

            await this.resolveDistrictMode(true);
        },
        setKyivSettlement() {
            this.address.settlementType = 'CITY';
            this.address.settlement = 'Київ';
            this.address.settlementId = 'adaa4abf-f530-461c-bcbf-a0ac210d955b';
            this.selectedSettlement = { id: this.address.settlementId, region: null, area: this.address.area, settlementType: 'CITY' };
        },
        init() {
            if (this.readonly) {
                return;
            }

            // Saved addresses keep the area name even when its registry UUID is unavailable.
            if (this.address.area && !this.areas.some(area => area.name.toLocaleLowerCase('uk-UA') === this.address.area.toLocaleLowerCase('uk-UA'))) {
                this.areas.push({ id: null, name: this.address.area });
            }

            // Older addresses may contain a dash saved as the district.
            if (this.address.region === '-') {
                this.address.region = null;
            }

            if (this.address.settlementId && this.address.area?.toLocaleUpperCase('uk-UA') === 'М.КИЇВ') {
                this.selectedSettlement = { id: this.address.settlementId, region: null, area: this.address.area, settlementType: 'CITY' };
            }

            this.$watch('address.area', value => {
                if (this.selectionArea !== null && this.selectionArea === value) {
                    this.selectionArea = null;

                    return;
                }

                this.clearArea();

                if (value?.toLocaleUpperCase('uk-UA') === 'М.КИЇВ') {
                    this.setKyivSettlement();
                }
            });
            this.$watch('address.region', value => {
                if (! this.selecting) {
                    return;
                }

                this.clearRegion();
            });
            this.$watch('address.settlement', value => {
                if (! this.selecting) {
                    return;
                }

                this.clearSettlement();
            });
            this.$watch('address.street', value => {
                if (!this.selecting && value?.trim()) {
                    return;
                }

                this.clearStreet();
            });
        }
    }"
    class="{{ $class }}"
>
    {{-- COUNTRY --}}
    <div class="form-group group">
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

        @error($property . '.country')
            <p id="addressCountryErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressCountry{{ $uid }}" class="label z-10"> {{ __('forms.country') }} </label>
    </div>

    {{-- ADDRESS TYPE --}}
    <div class="form-group group">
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
    <x-forms.combobox
        :options="array_values($regions ?? [])"
        :bind="$property . '.area'"
        alpine-model="address.area"
        search-action="searchAreas"
        x-on:combobox-selected.stop="rememberArea($event.detail)"
        case-insensitive
        show-unlisted-value
        bind-value="name"
        bind-param="name"
        :label="__('forms.area')"
        :is-required="true"
        :disabled="$readonly"
        select-only
        class="[&_input::placeholder]:text-gray-400 dark:[&_input::placeholder]:text-gray-500 {{ $errors->has($property . '.area') ? 'scroll-to-error' : '' }}"
        x-on:focusout="selecting = false"
    />

    {{-- REGION --}}
    <div
        class="form-group group !z-[27]"
        @focusout="if (!$el.contains($event.relatedTarget)) finishDistrictQuery()"
        {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
        x-id="['district-listbox', 'district-option']"
        x-data="{
            showTo: false,
            districtQuery: null,
            activeDistrictIndex: null,
            searchTimer: null,
            searchRequest: 0,
            backspaceStartValue: null,
            async updateDistrictQuery(input) {
                const query = input.value;
                this.selecting = false;
                this.districtQuery = query;
                this.scheduleDistrictSearch(input);

                if (this.backspaceStartValue === null) {
                    await this.resolveDistrictMode();
                }

                if (this.districtQuery === query && this.allowsCustomDistrict) {
                    this.selectedDistrict = null;
                    this.address.region = query.trim();
                }
            },
            resetDistrictSearch() {
                clearTimeout(this.searchTimer);
                this.searchRequest++;
                this.showTo = false;
                this.activeDistrictIndex = null;
            },
            moveDistrictOption(direction) {
                if (!this.showTo || this.districtOptions.length === 0) {
                    return;
                }

                const count = this.districtOptions.length;
                this.activeDistrictIndex = this.activeDistrictIndex === null
                    ? (direction > 0 ? 0 : count - 1)
                    : (this.activeDistrictIndex + direction + count) % count;
            },
            selectDistrictOption(district) {
                if (!district) {
                    return;
                }

                this.resetDistrictSearch();
                this.districtQuery = null;
                this.selectDistrict(district);
            },
            selectActiveDistrict() {
                if (this.showTo && this.activeDistrictIndex !== null) {
                    this.selectDistrictOption(this.districtOptions[this.activeDistrictIndex]);
                }
            },
            scheduleDistrictSearch(input) {
                this.resetDistrictSearch();

                if (this.backspaceStartValue !== null || input.value.trim().length < searchStartLength) {
                    return;
                }

                this.searchTimer = setTimeout(() => this.searchDistricts(input), 400);
            },
            finishDistrictBackspace(input) {
                const startValue = this.backspaceStartValue;
                this.backspaceStartValue = null;

                if (startValue !== null && input.value !== startValue) {
                    this.scheduleDistrictSearch(input);
                }
            },
            async finishDistrictQuery() {
                this.resetDistrictSearch();
                this.backspaceStartValue = null;
                this.selecting = false;
                this.districts = [];
                const query = this.districtQuery;

                if (query === null) {
                    return;
                }

                const clearDistrict = !this.address.settlementId && query.trim() === '';
                const districtModeKnown = !clearDistrict && await this.resolveDistrictMode();

                if (this.districtQuery === query) {
                    // A failed lookup keeps the saved district unless the user clears it with no settlement selected.
                    if (clearDistrict || (districtModeKnown && this.allowsCustomDistrict)) {
                        this.selectedDistrict = null;
                        this.address.region = clearDistrict ? '' : query.trim();
                    }

                    this.districtQuery = null;
                }
            },
            // Each address has its own list of district suggestions.
            districts: [],
            get districtOptions() {
                if (!this.canSelectDistrict) {
                    return [];
                }

                return (this.districts ?? []).flatMap(district => {
                    const area = this.areas.find(area => district.areaId && area.id === district.areaId)
                        ?? this.areas.find(area => area.name.toLocaleLowerCase('uk-UA') === district.area?.toLocaleLowerCase('uk-UA'));

                    const areaName = area?.name ?? district.area;

                    return areaName?.trim() ? [{ ...district, area: areaName }] : [];
                });
            },
            async searchDistricts(input, retry = false) {
                const query = this.districtQuery?.trim() ?? '';

                if (document.activeElement !== input || this.backspaceStartValue !== null || query.length < searchStartLength) {
                    return;
                }

                const request = ++this.searchRequest;
                const areaName = this.address.area;
                const settlementName = this.address.settlement;
                const settlementId = this.address.settlementId;

                if (!this.canSelectDistrict) {
                    await this.resolveDistrictMode(retry);
                }

                if (request !== this.searchRequest || document.activeElement !== input
                    || this.backspaceStartValue !== null || this.districtQuery?.trim() !== query
                    || this.address.area !== areaName || this.address.settlement !== settlementName || this.address.settlementId !== settlementId) {
                    return;
                }

                if (!this.canSelectDistrict) {
                    this.districts = [];
                    this.showTo = true;
                    return;
                }

                const area = this.areas.find(area => area.name.toLocaleLowerCase('uk-UA') === areaName?.toLocaleLowerCase('uk-UA'));

                const results = await $wire.call('updateRegion', '{{ $property }}', 'districts{{ $searchResultsSuffix }}', query, area?.id ?? null);

                if (request === this.searchRequest && document.activeElement === input && this.backspaceStartValue === null
                    && this.districtQuery?.trim() === query && this.address.area === areaName
                    && this.address.settlement === settlementName && this.address.settlementId === settlementId) {
                    this.districts = results ?? [];
                    this.showTo = true;
                }
            }
        }"
    >
        <input
            :value="districtQuery ?? (address.region === '-' ? '' : address.region ?? '')"
            :readonly="districtLookup?.pending === true && districtLookup.id === address.settlementId"
            @focus="resolveDistrictMode(true)"
            @input="updateDistrictQuery($el)"
            @keydown.backspace="backspaceStartValue ??= $el.value"
            @keyup.backspace="finishDistrictBackspace($el)"
            @keydown.down.prevent="moveDistrictOption(1)"
            @keydown.up.prevent="moveDistrictOption(-1)"
            @keydown.enter.prevent.stop="selectActiveDistrict()"
            role="combobox"
            aria-autocomplete="list"
            :aria-expanded="showTo"
            :aria-controls="$id('district-listbox')"
            :aria-activedescendant="showTo && activeDistrictIndex !== null ? $id('district-option', activeDistrictIndex) : null"
            @keydown.escape="resetDistrictSearch(); backspaceStartValue = null"
            x-ref="districtSearchInput"
            type="text"
            placeholder="-"
            id="addressRegion{{ $uid }}"
            autocomplete="off"
            aria-describedby="@error($property . '.region') addressRegionErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.region') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- Settlements without a registry district allow a manually entered district name. --}}
            {{-- :disabled="!address.area||readonly" --}}
            :disabled="readonly"
        />

        <div x-show="showTo" x-cloak>
            <div
                x-on:click.away="showTo = false"
                x-transition
                class="absolute top-full right-0 left-0 rounded-br-md rounded-bl-md border border-gray-300 bg-white shadow-lg dark:border-gray-500 dark:bg-gray-800"
            >
                <ul :id="$id('district-listbox')" role="listbox" :aria-labelledby="'addressRegion' + @js($uid)" class="py-2 text-sm text-gray-700 dark:text-gray-200">
                    <template x-for="(district, index) in districtOptions" :key="district.id">
                        <li
                            role="option"
                            :id="$id('district-option', index)"
                            :aria-selected="activeDistrictIndex === index"
                            :class="{ 'bg-gray-100 dark:bg-blue-800': activeDistrictIndex === index }"
                            @mousedown.prevent.stop="selectDistrictOption(district)"
                            class="cursor-pointer px-4 py-2 hover:bg-gray-100 dark:hover:bg-blue-800 dark:hover:text-gray-200"
                        >
                            <span class="block" x-text="district.name"></span>
                            <span class="block text-xs opacity-75" x-text="district.area"></span>
                        </li>
                    </template>

                    <li x-show="!canSelectDistrict" x-cloak class="px-4 py-2">
                        <span role="status">{{ __('forms.addresses.district_lookup_failed') }}</span>
                        <button
                            type="button"
                            class="block font-medium underline"
                            @click="$refs.districtSearchInput.focus(); searchDistricts($refs.districtSearchInput, true)"
                        >{{ __('forms.addresses.retry_district_lookup') }}</button>
                    </li>

                    <li x-show="canSelectDistrict && districtOptions.length === 0" x-cloak class="cursor-default px-4 py-2">
                        {{ __('forms.nothing_found') }}
                    </li>
                </ul>
            </div>
        </div>

        @error($property . '.region')
            <p id="addressRegionErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressRegion{{ $uid }}" class="label z-10 peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!"> {{ __('forms.region') }} </label>
    </div>

    {{-- TYPE --}}
    <div class="form-group group !z-[26]">
        <select
            x-model="address.settlementType"
            @required($settlementTypeRequired)
            @focus="resolveDistrictMode(true)"
            @blur="selecting = false"
            id="addressSettlementType{{ $uid }}"
            aria-describedby="@error($property . '.settlementType') addressSettlementTypeErrorHelp{{ $uid }} @enderror"
            class="input-select text-gray-800 @error($property . '.settlementType') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- :disabled="!address.area||readonly" --}}
            :disabled="readonly || checkingSettlementType"
        >
            <option
                value=""
                selected
                hidden
                x-text="address.settlementId ? '-' : @js('-- ' . __('forms.select') . ' --')"
            >-- {{ __('forms.select') }} --</option>

            @isset($dictionaries['SETTLEMENT_TYPE'])
                @foreach ($dictionaries['SETTLEMENT_TYPE'] as $key => $type)
                    <option
                        class="normal-case"
                        {{ isset($address['settlementType']) && $address['settlementType'] === $key ? 'selected': '' }}
                        value="{{ $key }}"
                        :disabled="!!registeredSettlementType && registeredSettlementType !== @js($key)"
                    >
                        {{ $type }}
                    </option>
                @endforeach
            @endisset
        </select>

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
            searchTimer: null,
            searchRequest: 0,
            backspaceStartValue: null,
            settlements: [],
            exactSearch: $wire.entangle('{{ $exactSettlementMatchProperty }}'),
            get needsDistrictLookup() {
                const district = this.address.region?.trim();

                return district && district !== '-' && !this.allowsCustomDistrict && !this.districtId;
            },
            get settlementOptions() {
                return this.settlements.flatMap(settlement => {
                    const area = this.areas.find(area => settlement.areaId && area.id === settlement.areaId)
                        ?? this.areas.find(area => area.name.toLocaleLowerCase('uk-UA') === settlement.area?.toLocaleLowerCase('uk-UA'));

                    const areaName = area?.name ?? settlement.area;

                    return areaName?.trim() ? [{ ...settlement, area: areaName }] : [];
                });
            },
            resetSettlementSearch() {
                clearTimeout(this.searchTimer);
                this.searchRequest++;
                this.showTo = false;
            },
            async updateSettlementQuery(input) {
                this.resetSettlementSearch();
                const request = this.searchRequest;
                const query = input.value;
                const area = this.address.area;
                this.settlementQuery = query;

                if (this.address.settlementId) {
                    this.settlementSearchId = this.address.settlementId;
                }

                const sourceId = this.settlementSearchId;
                const districtLookup = this.needsDistrictLookup ? this.resolveDistrictMode() : null;

                if (query.trim() === '') {
                    this.address.settlement = '';
                    this.address.settlementType = '';
                    this.address.settlementId = '';
                    this.clearSettlement();
                } else if (!this.address.settlementId) {
                    this.address.settlement = query;
                }

                await districtLookup;

                if (request === this.searchRequest && document.activeElement === input && input.value === query
                    && this.settlementQuery === query && this.address.area === area && this.settlementSearchId === sourceId) {
                    this.scheduleSettlementSearch(input);
                }
            },
            finishSettlementQuery() {
                this.resetSettlementSearch();
                this.backspaceStartValue = null;
                this.selecting = false;
                this.settlements = [];

                if (this.address.settlementId) {
                    this.settlementQuery = null;
                }
            },
            scheduleSettlementSearch(input) {
                this.resetSettlementSearch();
                const query = input.value.trim();

                if (this.backspaceStartValue !== null || query.length < this.searchStartLength) {
                    return;
                }

                this.searchTimer = setTimeout(() => this.searchSettlements(input, query), 400);
            },
            finishSettlementBackspace(input) {
                const startValue = this.backspaceStartValue;
                this.backspaceStartValue = null;

                if (startValue !== null && input.value !== startValue) {
                    this.scheduleSettlementSearch(input);
                }
            },
            async searchSettlements(input, query) {
                if (document.activeElement !== input || this.backspaceStartValue !== null || input.value.trim() !== query
                    || this.settlementQuery?.trim() !== query) {
                    return;
                }

                const request = ++this.searchRequest;
                const { area, region } = this.address;
                const sourceId = this.settlementSearchId;

                if (this.needsDistrictLookup) {
                    await this.resolveDistrictMode();
                }

                if (request !== this.searchRequest || document.activeElement !== input
                    || this.backspaceStartValue !== null || input.value.trim() !== query
                    || this.settlementQuery?.trim() !== query
                    || this.settlementSearchId !== sourceId || this.address.area !== area || this.address.region !== region) {
                    return;
                }

                const districtId = this.districtId;
                const results = await $wire.call('updateSettlement', '{{ $property }}', 'settlements{{ $searchResultsSuffix }}', query, districtId, this.allowsCustomDistrict);

                if (request === this.searchRequest && document.activeElement === input
                    && this.backspaceStartValue === null
                    && input.value.trim() === query
                    && this.settlementQuery?.trim() === query
                    && this.address.area === area
                    && this.address.region === region
                    && this.districtId === districtId) {
                    this.settlements = results ?? [];
                    this.showTo = true;
                }
            }
        }"
    >
        <x-forms.settlement-details :settlement-types="$dictionaries['SETTLEMENT_TYPE'] ?? []">
            <input
                :value="settlementQuery ?? address.settlement ?? ''"
                @focus="needsDistrictLookup && resolveDistrictMode(true)"
                @input="
                    closeSettlementDetails();
                    selecting = false;
                    await updateSettlementQuery($el);
                "
                @keydown.backspace="backspaceStartValue ??= $el.value"
                @keyup.backspace="finishSettlementBackspace($el)"
                @keydown.escape="finishSettlementQuery()"
                @change="
                    showTo = false;
                    settlements = [];
                "
                @blur="finishSettlementQuery()"
                required
                type="text"
                placeholder=" "
                id="addressSettlement{{ $uid }}"
                autocomplete="off"
                aria-describedby="@error($property . '.settlement') addressSettlementErrorHelp{{ $uid }} @enderror"
                class="input @error($property . '.settlement') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
                :class="{ 'pe-12!': address.settlementId }"
                :disabled="readonly"
            />

            <div x-show="showTo" x-cloak>
                <div
                    @click.away="showTo = false"
                    x-transition
                    class="absolute top-full right-0 left-0 !z-[25] origin-top rounded-br-md rounded-bl-md border border-gray-300 bg-white shadow-lg dark:border-gray-500 dark:bg-gray-800"
                >
                    <ul class="py-2 text-sm text-gray-700 dark:text-gray-200" aria-labelledby="dropdownHoverButton">
                        <template x-for="settlement in settlementOptions" :key="settlement.id">
                            <li
                                @mousedown.prevent
                                @click.stop="
                                    showTo = false;
                                    selectSettlement(settlement);
                                "
                                class="cursor-pointer px-4 py-2 hover:bg-gray-100 dark:hover:bg-blue-800 dark:hover:text-gray-200"
                            >
                                <span class="block" x-text="settlement.name"></span>
                                <span class="block text-xs opacity-75" x-text="settlement.area + ', ' + (settlement.region ?? '-')"></span>
                            </li>
                        </template>

                        <div x-show="settlementOptions.length === 0" x-cloak>
                            <li class="cursor-default px-4 py-2">{{ __('forms.nothing_found') }}</li>
                        </div>
                    </ul>
                </div>
            </div>

            @error($property . '.settlement')
                <p id="addressSettlementErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
            @enderror

            <label for="addressSettlement{{ $uid }}" class="label z-10"> {{ __('forms.settlement') }} </label>
        </x-forms.settlement-details>

        <div class="mt-2 flex items-center gap-2">
            <input
                type="checkbox"
                id="exactSettlementSearch{{ $uid }}"
                class="default-checkbox text-blue-500 focus:ring-blue-200"
                x-model="exactSearch"
                :checked="exactSearch"
                {{-- :disabled="!address.settlementType||address.area==='М.КИЇВ'||readonly" --}}
                :disabled="readonly"
            />
            <label
                for="exactSettlementSearch{{ $uid }}"
                class="text-xs font-medium text-gray-500 dark:text-gray-300"
            >{{ __('Шукати по точному співпадінню назви') }}</label>
        </div>
    </div>

    {{-- STREET_TYPE --}}
    <div class="form-group group !z-[24]">
        <select
            x-model.fill="address.streetType"
            x-ref="streetType"
            id="addressStreetType{{ $uid }}"
            @blur="selecting = false"
            aria-describedby="@error($property . '.streetType') addressStreetTypeErrorHelp{{ $uid }} @enderror"
            class="input-select text-gray-800 @error($property . '.streetType') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- :disabled="! address.settlement || readonly" --}}
            :disabled="!address.settlementId || readonly"

        >
            <option value="">-</option>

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

        @error($property . '.streetType')
            <p id="addressStreetTypeErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressStreetType{{ $uid }}" class="label absolute z-20"> {{ __('forms.street_type') }} </label>
    </div>

    {{-- STREET --}}
    <div
        class="form-group group !z-[23] self-start"
        {{-- @mouseleave="timeout = setTimeout(() => { showTo = false }, 800)" --}}
        @focusout.document="
            if ($event.target === $refs.streetType && $event.relatedTarget !== $refs.streetInput) {
                resetStreetSearch();
            }
        "
        x-data="{
            showTo: false,
            streetsState: $wire.entangle('streets{{ $searchResultsSuffix }}'),
            get streets() {
                return this.streetsState ?? [];
            },
            set streets(value) {
                this.streetsState = value;
            },
            streetTypes: @js($dictionaries['STREET_TYPE']),
            streetOptions: [],
            streetRequest: 0,
            searchTimer: null,
            backspaceStartValue: null,
            get hasStreetFocus() {
                const focused = document.activeElement;

                return focused === this.$refs.streetInput || focused === this.$refs.streetType;
            },
            init() {
                if (this.readonly) {
                    return;
                }

                this.$watch('address.streetType', () => this.searchStreets());
                this.$watch('address.settlementId', () => this.resetStreetSearch());
            },
            resetStreetSearch() {
                clearTimeout(this.searchTimer);
                this.streetRequest++;
                this.showTo = false;
                this.streetOptions = [];
            },
            scheduleStreetSearch(input) {
                this.resetStreetSearch();
                const query = input.value.trim();

                if (this.backspaceStartValue !== null || !query) {
                    return;
                }

                this.searchTimer = setTimeout(() => {
                    if (query === this.address.street?.trim()) {
                        this.searchStreets();
                    }
                }, 400);
            },
            finishStreetBackspace(input) {
                const startValue = this.backspaceStartValue;
                this.backspaceStartValue = null;

                if (startValue !== null && input.value !== startValue) {
                    this.scheduleStreetSearch(input);
                }
            },
            async searchStreets() {
                this.resetStreetSearch();
                const request = this.streetRequest;

                if (!this.hasStreetFocus || this.selecting || this.backspaceStartValue !== null) {
                    return;
                }

                const query = this.address.street?.trim() ?? '';
                const type = this.address.streetType?.trim() ?? '';
                const settlementId = this.address.settlementId;

                if (!settlementId || (query.length < searchStartLength && !type)) {
                    return;
                }

                await $wire.call('updateStreet', '{{ $property }}', 'streets{{ $searchResultsSuffix }}', query);

                if (!this.hasStreetFocus || request !== this.streetRequest
                    || this.selecting || this.backspaceStartValue !== null
                    || query !== (this.address.street?.trim() ?? '')
                    || type !== (this.address.streetType?.trim() ?? '')
                    || settlementId !== this.address.settlementId) {
                    return;
                }

                this.streetOptions = this.streets ?? [];
                this.showTo = true;
            }
        }"
    >
        <input
            x-model="address.street"
            x-ref="streetInput"
            @input="scheduleStreetSearch($el)"
            @keydown.backspace="backspaceStartValue ??= $el.value"
            @keyup.backspace="finishStreetBackspace($el)"
            @keydown.escape="resetStreetSearch()"
            @keydown.enter="finishStreetQuery($el)"
            @change="
                showTo = false;
                streets = [];
            "
            @blur="
                resetStreetSearch();
                backspaceStartValue = null;
                finishStreetQuery($el);
            "
            type="text"
            placeholder="-"
            id="addressStreet{{ $uid }}"
            autocomplete="off"
            aria-describedby="@error($property . '.street') addressStreetErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.street') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- :disabled="(! address.settlementType && ! selecting) || readonly" --}}
            :disabled="!address.settlementId || readonly"
        />

        <div
            x-cloak
            x-show="showTo"
            @click.away="showTo = false"
            x-transition
            class="absolute top-full right-0 left-0 origin-top rounded-br-md rounded-bl-md border border-gray-300 bg-white shadow-lg dark:border-gray-500 dark:bg-gray-800"
        >
            <ul class="py-2 text-sm text-gray-700 dark:text-gray-200" aria-labelledby="dropdownHoverButton">
                <template x-for="street in streetOptions" :key="street.id">
                    <li
                        x-on:mousedown.stop="
                            selecting = true;
                            showTo = false;
                            address.street = street.name;
                            address.streetType = street.streetType ?? '';
                        "
                        class="cursor-pointer px-4 py-2 hover:bg-gray-100 dark:hover:bg-blue-800 dark:hover:text-gray-200"
                    >
                        <span class="block" x-text="street.name"></span>
                        <span class="block text-xs opacity-75" x-text="streetTypes[street.streetType] ?? street.streetType ?? '-'"></span>
                    </li>
                </template>

                <div x-show="streetOptions.length === 0" x-cloak>
                    <li class="cursor-default px-4 py-2">{{ __('forms.nothing_found') }}</li>
                </div>
            </ul>
        </div>

        @error($property . '.street')
            <p id="addressStreetErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressStreet{{ $uid }}" class="label z-10 peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!"> {{ __('forms.street') }} </label>
    </div>

    {{-- BUILDING --}}
    <div class="form-group group !z-[22]">
        <input
            x-model="address.building"
            type="text"
            placeholder="-"
            id="addressBuilding{{ $uid }}"
            aria-describedby="@error($property . '.building') addressBuildingErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.building') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- :disabled="! address.street || readonly" --}}
            :disabled="!address.street?.trim() || readonly"
        />

        @error($property . '.building')
            <p id="addressBuildingErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressBuilding{{ $uid }}" class="label z-10 peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!"> {{ __('forms.building') }} </label>
    </div>

    {{-- APARTMENT --}}
    <div class="form-group group !z-[21]">
        <input
            x-model="address.apartment"
            type="text"
            placeholder="-"
            id="addressApartment{{ $uid }}"
            aria-describedby="@error($property . '.apartment') addressApartmentErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.apartment') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- :disabled="! address.street || readonly" --}}
            :disabled="!address.street?.trim() || readonly"
        />

        @error($property . '.apartment')
            <p id="addressApartmentErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressApartment{{ $uid }}" class="label z-10 peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!"> {{ __('forms.apartment') }} </label>
    </div>

    {{-- ZIP --}}
    <div class="form-group group">
        <input
            x-model="address.zip"
            type="text"
            x-mask="99999"
            placeholder="-"
            id="addressZip{{ $uid }}"
            aria-describedby="@error($property . '.zip') addressZipErrorHelp{{ $uid }} @enderror"
            class="input @error($property . '.zip') input-error border-red-500 focus:border-red-500 scroll-to-error @enderror peer"
            {{-- :disabled="! address.street || readonly" --}}
            :disabled="!address.street?.trim() || readonly"
        />

        @error($property . '.zip')
            <p id="addressZipErrorHelp{{ $uid }}" class="text-error">{{ $message }}</p>
        @enderror

        <label for="addressZip{{ $uid }}" class="label z-10 peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!"> {{ __('forms.zip_code') }} </label>
    </div>

    {{ $slot }}
</div>
