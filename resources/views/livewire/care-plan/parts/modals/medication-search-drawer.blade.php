<x-dialog-drawer
    id="medication-search-drawer-right"
    x-data="{ showFilter: false }"
    x-model="showMedicationSearchDrawer"
    :stopClickPropagation="true"
    maxWidth="4/5"
    zIndex="48"
    customWidth="w-full sm:w-[calc(80%-30px)]"
    overlayWidth="80%"
    onCloseClick="showMedicationSearchDrawer = false"
>
    <x-slot name="title">{{ __('care-plan.new_medication_prescription') }}</x-slot>

    {{-- Search Input --}}
    <form wire:submit="searchMedications">
        <div class="mb-4">
            <div class="relative">
                <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3">
                    @icon('search-outline', 'w-5 h-5 text-gray-500')
                </div>
                <input
                    type="text"
                    class="peer input w-full ps-10"
                    placeholder="{{ __('care-plan.medication_search_placeholder') }}"
                    wire:model="searchQuery"
                />
            </div>
        </div>

        {{-- Action Buttons --}}
        <div class="mb-6 flex flex-wrap gap-2">
            <x-buttons.search />
            <button type="button" wire:click="resetMedicationSearch" class="button-primary-outline-red">
                {{ __('forms.reset_all_filters') }}
            </button>
            <x-buttons.additional-filters @click="showFilter = ! showFilter" />
        </div>

        {{-- Filters --}}
        <div x-show="showFilter" x-cloak x-transition class="mb-6 grid grid-cols-1 gap-4 md:grid-cols-2">
            <div class="form-group group">
                <input
                    type="text"
                    id="medicationFilterInnmName"
                    class="peer input w-full"
                    placeholder=" "
                    autocomplete="off"
                    wire:model="medicationFilters.innm_name"
                />
                <label for="medicationFilterInnmName" class="label">{{ __('care-plan.inn_name') }}</label>
            </div>
            <div class="form-group group">
                <select
                    id="medicationFilterAtcCode"
                    class="input-select peer w-full"
                    wire:model="medicationFilters.medication_code_atc"
                >
                    <option value="">{{ __('forms.select') }}</option>
                    @foreach (config('ehealth.medications_atc_code') as $code)
                        <option value="{{ $code }}">
                            {{ preg_match('/\p{Cyrillic}/u', $code) ? __('dictionaries.drug_list.atc_code_in_cyrillic', ['code' => $code]) : $code }}
                        </option>
                    @endforeach
                </select>
                <label for="medicationFilterAtcCode" class="label">{{ __('care-plan.atc_code') }}</label>
            </div>
            <div class="form-group group">
                <select
                    id="medicationFilterForm"
                    class="input-select peer w-full"
                    wire:model="medicationFilters.innm_dosage_form"
                >
                    <option value="">{{ __('forms.select') }}</option>
                    @foreach ($dictionaries['MEDICATION_FORM'] ?? [] as $code => $name)
                        <option value="{{ $code }}">{{ $name }}</option>
                    @endforeach
                </select>
                <label for="medicationFilterForm" class="label">{{ __('care-plan.release_form') }}</label>
            </div>
            <div class="form-group group">
                <select
                    id="medicationFilterBlankType"
                    class="input-select peer w-full"
                    wire:model="medicationFilters.mr_blank_type"
                >
                    <option value="">{{ __('forms.select') }}</option>
                    @foreach ($dictionaries['MR_BLANK_TYPES'] ?? [] as $code => $name)
                        <option value="{{ $code }}">{{ $name }}</option>
                    @endforeach
                </select>
                <label
                    for="medicationFilterBlankType"
                    class="label"
                >{{ __('care-plan.prescription_form_type') }}</label>
            </div>
        </div>
    </form>

    {{-- Results --}}
    <div class="mb-6 space-y-4">
        @forelse (array_filter($searchResults, static fn(array $result): bool => isset($result['ingredients'])) as $drug)
            @php
                $units = $dictionaries['MEDICATION_UNIT'] ?? [];
                $ingredients = collect($drug['ingredients'])->sortByDesc('is_primary');
                $unit = $ingredients->first()['dosage']['denumerator_unit'];
                $form = $drug['form'] ?? '';
                $blankType = $drug['mr_blank_type'] ?? '';
                $packages = $drug['packages'] ?? [];

                // The drug's own program limit comes first, its packages repeat it when the drug has none
                $maxDailyDosage = collect($drug['program_medications'] ?? [])
                    ->concat(collect($packages)->pluck('program_medications')->collapse())
                    ->whereNotNull('max_daily_dosage')
                    ->value('max_daily_dosage');
            @endphp
            <fieldset class="fieldset" wire:key="medication-search-{{ $drug['id'] }}">
                <legend class="legend">{{ $drug['name'] }}</legend>

                <div class="mb-4 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    <div>
                        <span class="text-gray-500">{{ __('care-plan.inn_name') }}:</span>
                        <ul>
                            @foreach ($ingredients as $ingredient)
                                @php
                                    $dosage = $ingredient['dosage'];
                                    $strength = $dosage['numerator_value'] . ' ' . ($units[$dosage['numerator_unit']] ?? $dosage['numerator_unit']);
                                    $perUnit = $dosage['denumerator_value'] . ' ' . ($units[$dosage['denumerator_unit']] ?? $dosage['denumerator_unit']);
                                @endphp
                                <li>
                                    {{ $ingredient['name'] }}, {{ $strength }} / {{ $perUnit }}
                                    @if ($ingredient['is_primary'])
                                        ({{ __('care-plan.primary_ingredient') }})
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    <p>
                        <span class="text-gray-500">{{ __('care-plan.release_form') }}:</span>
                        {{ ($dictionaries['MEDICATION_FORM'][$form] ?? $form) ?: '-' }}
                    </p>
                    <p>
                        <span class="text-gray-500">{{ __('care-plan.prescription_form_type') }}:</span>
                        {{ ($dictionaries['MR_BLANK_TYPES'][$blankType] ?? $blankType) ?: '-' }}
                    </p>
                    <p>
                        <span class="text-gray-500">{{ __('dictionaries.drug_list.dosage_form_is_dosed') }}:</span>
                        {{ isset($drug['dosage_form_is_dosed']) ? ($drug['dosage_form_is_dosed'] ? __('forms.yes') : __('forms.no')) : '-' }}
                    </p>
                    <p>
                        <span class="text-gray-500">{{ __('care-plan.medication_unit') }}:</span>
                        {{ $units[$unit] ?? $unit }}
                    </p>
                    @if (!empty($drug['daily_dosage']))
                        <p>
                            <span class="text-gray-500">{{ __('dictionaries.drug_list.daily_dosage') }}:</span>
                            {{ $drug['daily_dosage'] }} {{ $units[$unit] }}
                        </p>
                    @endif
                    @if ($maxDailyDosage)
                        <p>
                            <span class="text-gray-500">{{ __('dictionaries.drug_list.max_daily_dosage') }}:</span>
                            {{ $maxDailyDosage }} {{ $units[$unit] }}
                        </p>
                    @endif
                    @if ($packages)
                        <div>
                            <span class="text-gray-500">{{ __('dictionaries.drug_list.package.label') }}:</span>
                            <ul class="space-y-2">
                                @foreach ($packages as $package)
                                    @php
                                        $container = $package['container_dosage'];
                                        $containerUnit = $units[$container['numerator_unit']];
                                    @endphp
                                    <li class="pl-4">
                                        <p>
                                            {{ __('dictionaries.drug_list.package.container_quantity') }}: {{ $container['numerator_value'] }} {{ $containerUnit }}
                                        </p>
                                        <p>
                                            {{ __('dictionaries.drug_list.package.primary_packages_count') }}: {{ $container['denumerator_value'] }} {{ $units[$container['denumerator_unit']] }}
                                        </p>
                                        <p>
                                            {{ __('dictionaries.drug_list.package.min_sale_quantity') }}: {{ $package['package_min_qty'] }} {{ $containerUnit }}
                                        </p>
                                        <p>
                                            {{ __('dictionaries.drug_list.package.package_quantity') }}: {{ $package['package_qty'] }} {{ $containerUnit }}
                                        </p>
                                        @if (!empty($package['max_request_dosage']))
                                            <p>
                                                {{ __('dictionaries.drug_list.package.max_request_quantity') }}: {{ $package['max_request_dosage'] }} {{ $containerUnit }}
                                            </p>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>

                <button
                    type="button"
                    wire:click="selectProduct({{ json_encode($drug) }}, 'medication_request')"
                    class="button-primary"
                >
                    Обрати для призначення
                </button>
            </fieldset>
        @empty
            <div class="py-8 text-center text-gray-400 italic">
                @if (blank($searchQuery) && array_filter($medicationFilters) === [])
                    {{ __('care-plan.medication_search_prompt') }}
                @else
                    {{ __('care-plan.medication_search_no_results') }}
                @endif
            </div>
        @endforelse
    </div>

    <div class="mt-6">
        <button
            type="button"
            class="button-minor"
            aria-controls="medication-search-drawer-right"
            @click="showMedicationSearchDrawer = false"
        >
            {{ __('forms.cancel') }}
        </button>
    </div>
</x-dialog-drawer>
