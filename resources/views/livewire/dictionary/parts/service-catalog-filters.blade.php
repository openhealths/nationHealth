@php
    $componentId = $this->getId();
    $categoryOptions = collect($this->dictionaries['SERVICE_CATEGORY'] ?? [])->only($allowedCategories ?: null)->all();
    $yesNo = ['1' => __('forms.yes'), '0' => __('forms.no')];
@endphp

<div class="-my-4 flex flex-col" x-data="{ showFilter: false }">
    <div class="mb-4 flex w-full flex-col">
        <div class="w-full lg:w-[48rem]">
            <label
                for="serviceSearchCode{{ $componentId }}"
                class="mb-2 block flex items-center gap-1 text-sm font-medium text-gray-900 dark:text-white"
            >
                @icon('search-outline', 'w-4.5 h-4.5')
                <span>{{ __('dictionaries.service_catalog.search_services') }}</span>
            </label>

            <div class="grid w-full grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="form-group group w-full">
                    <input
                        type="text"
                        id="serviceSearchCode{{ $componentId }}"
                        class="input peer w-full"
                        placeholder=" "
                        wire:model="filterCode"
                        wire:keydown.enter.prevent="search"
                    />

                    <label for="serviceSearchCode{{ $componentId }}" class="label">
                        {{ __('forms.code') }}
                    </label>
                </div>

                <div class="form-group group w-full">
                    <input
                        type="text"
                        id="serviceSearchName{{ $componentId }}"
                        class="input peer w-full"
                        placeholder=" "
                        wire:model="filterName"
                        wire:keydown.enter.prevent="search"
                    />

                    <label for="serviceSearchName{{ $componentId }}" class="label">
                        {{ __('forms.name') }}
                    </label>
                </div>
            </div>
        </div>
    </div>

    <p wire:dirty wire:target="filterCode, filterName" role="status" class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('dictionaries.service_catalog.search_pending') }}
    </p>

    <div class="mt-6 mb-4 flex w-full flex-col gap-2 sm:flex-row">
        <button type="button" wire:click="search" class="button-primary flex items-center gap-2">
            @icon('search', 'w-4 h-4')
            <span>{{ __('forms.search') }}</span>
        </button>

        <button type="button" wire:click="resetFilters" class="button-primary-outline-red me-0">
            {{ __('forms.reset_all_filters') }}
        </button>

        <button type="button" class="button-minor flex items-center gap-2" @click="showFilter = ! showFilter">
            @icon('adjustments', 'w-4 h-4')
            <span>{{ __('forms.additional_search_parameters') }}</span>
        </button>
    </div>

    <div
        x-cloak
        x-show="showFilter"
        x-transition
        class="mt-4 mb-9 grid w-full grid-cols-1 gap-4 sm:grid-cols-2 md:mb-5 md:gap-6"
    >
        @if ($selectionMode && $attributes->has('data-listbox-filters'))
            <x-forms.listbox
                bind="filterCategory"
                id="filterServiceCategory{{ $componentId }}"
                :label="__('dictionaries.service_catalog.service_category')"
                :options="$categoryOptions"
                :is-clearable="true"
            />

            <x-forms.listbox
                bind="filterGroupIsActive"
                id="filterServiceGroupActive{{ $componentId }}"
                :label="__('dictionaries.service_catalog.service_group_active')"
                :options="$yesNo"
                :is-clearable="true"
            />

            <x-forms.listbox
                bind="filterServiceIsActive"
                id="filterServiceActive{{ $componentId }}"
                :label="__('dictionaries.service_catalog.service_active')"
                :options="$yesNo"
                :is-clearable="true"
            />

            @unless ($requestAllowedOnly)
                <x-forms.listbox
                    bind="filterRequestAllowed"
                    id="filterAllowedForEn{{ $componentId }}"
                    :label="__('dictionaries.service_catalog.allowed_for_en')"
                    :options="$yesNo"
                    :is-clearable="true"
                />
            @endunless
        @else
            <div class="form-group group">
                <select
                    wire:model="filterCategory"
                    id="filterServiceCategory{{ $componentId }}"
                    class="peer input-select w-full"
                >
                    <option value="">
                        {{ __('forms.select') }}
                    </option>

                    @foreach ($categoryOptions as $value => $label)
                        <option value="{{ $value }}">
                            {{ $label }}
                        </option>
                    @endforeach
                </select>

                <label for="filterServiceCategory{{ $componentId }}" class="label">
                    {{ __('dictionaries.service_catalog.service_category') }}
                </label>
            </div>

            <div class="form-group group">
                <select
                    wire:model="filterGroupIsActive"
                    id="filterServiceGroupActive{{ $componentId }}"
                    class="peer input-select w-full"
                >
                    <option value="">
                        {{ __('forms.select') }}
                    </option>
                    @foreach ($yesNo as $value => $label)
                        <option value="{{ $value }}">
                            {{ $label }}
                        </option>
                    @endforeach
                </select>

                <label for="filterServiceGroupActive{{ $componentId }}" class="label">
                    {{ __('dictionaries.service_catalog.service_group_active') }}
                </label>
            </div>

            <div class="form-group group">
                <select
                    wire:model="filterServiceIsActive"
                    id="filterServiceActive{{ $componentId }}"
                    class="peer input-select w-full"
                >
                    <option value="">
                        {{ __('forms.select') }}
                    </option>
                    @foreach ($yesNo as $value => $label)
                        <option value="{{ $value }}">
                            {{ $label }}
                        </option>
                    @endforeach
                </select>

                <label for="filterServiceActive{{ $componentId }}" class="label">
                    {{ __('dictionaries.service_catalog.service_active') }}
                </label>
            </div>

            @unless ($requestAllowedOnly)
                <div class="form-group group">
                    <select
                        wire:model="filterRequestAllowed"
                        id="filterAllowedForEn{{ $componentId }}"
                        class="peer input-select w-full"
                    >
                        <option value="">
                            {{ __('forms.select') }}
                        </option>
                        @foreach ($yesNo as $value => $label)
                            <option value="{{ $value }}">
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>

                    <label for="filterAllowedForEn{{ $componentId }}" class="label">
                        {{ __('dictionaries.service_catalog.allowed_for_en') }}
                    </label>
                </div>
            @endunless
        @endif
    </div>
</div>
