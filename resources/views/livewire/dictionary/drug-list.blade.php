<div>
    <x-header-navigation class="breadcrumb-form">
        <x-slot name="title">{{ __('dictionaries.drug_list.title') }}</x-slot>

        <x-slot name="navigation">
            <form wire:submit="search" class="flex flex-col gap-4" x-data="{ showFilter: false }">
                <div class="flex max-w-sm flex-col gap-4">
                    <div class="form-group group">
                        <label for="programSelect" class="default-label mb-2">
                            {{ __('dictionaries.program_label') }}
                        </label>
                        <select
                            wire:model="filterMedicalProgramId"
                            id="programSelect"
                            class="input-select @error('filterMedicalProgramId') input-error @enderror"
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($programs as $program)
                                <option value="{{ $program['id'] }}">{{ $program['name'] }}</option>
                            @endforeach
                        </select>

                        @error('filterMedicalProgramId')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="form-group group">
                        <label for="drugSearch" class="default-label mb-2">
                            {{ __('dictionaries.drug_list.search') }}
                        </label>

                        <div class="relative">
                            <div class="pointer-events-none absolute inset-y-0 inset-s-0 flex items-center ps-3">
                                @icon('search-outline', 'w-4 h-4 text-gray-500 dark:text-gray-400')
                            </div>
                            <input
                                type="text"
                                id="drugSearch"
                                class="input w-full ps-9"
                                placeholder="{{ __('dictionaries.drug_list.name') }}"
                                wire:model="filterInnmDosageName"
                                autocomplete="off"
                            />
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-buttons.search />

                    <button type="button" wire:click="resetFilters" class="button-primary-outline-red">
                        {{ __('forms.reset_all_filters') }}
                    </button>

                    <x-buttons.additional-filters @click="showFilter = ! showFilter" />
                </div>

                {{-- Additional filters --}}
                <div x-cloak x-show="showFilter" x-transition class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="form-group group">
                        <input
                            wire:model="filterInnmName"
                            type="text"
                            id="innmName"
                            class="peer input"
                            placeholder=" "
                            autocomplete="off"
                        />
                        <label for="innmName" class="label"> {{ __('dictionaries.drug_list.inn_name') }} </label>
                    </div>

                    <div class="form-group group">
                        <select wire:model="filterInnmDosageForm" id="innmDosageForm" class="peer input-select w-full">
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($this->dictionaries['MEDICATION_FORM'] as $key => $value)
                                <option value="{{ $key }}">{{ $value }}</option>
                            @endforeach
                        </select>
                        <label for="innmDosageForm" class="label">
                            {{ __('dictionaries.drug_list.dosage_form') }}
                        </label>
                    </div>

                    <div class="form-group group">
                        <select
                            wire:model="filterMedicationCodeAtc"
                            id="medicationCodeAtc"
                            class="peer input-select w-full"
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach (config('ehealth.medications_atc_code') as $code)
                                <option value="{{ $code }}">
                                    {{ preg_match('/\p{Cyrillic}/u', $code) ? __('dictionaries.drug_list.atc_code_in_cyrillic', ['code' => $code]) : $code }}
                                </option>
                            @endforeach
                        </select>
                        <label for="medicationCodeAtc" class="label">
                            {{ __('dictionaries.drug_list.medication_code_atc') }}
                        </label>
                    </div>

                    <div class="form-group group">
                        <select wire:model="filterMrBlankType" id="mrBlankType" class="peer input-select w-full">
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($this->dictionaries['MR_BLANK_TYPES'] as $key => $value)
                                <option value="{{ $key }}">{{ $value }}</option>
                            @endforeach
                        </select>
                        <label for="mrBlankType" class="label"> {{ __('dictionaries.mr_blank_type') }} </label>
                    </div>
                </div>
            </form>
        </x-slot>
    </x-header-navigation>

    {{-- The list belongs to the searched program, so another choice hides it until the next search --}}
    @if ($drugs?->isNotEmpty())
        <section
            class="shift-content mt-6 max-w-7xl pl-3.5"
            wire:key="drugs-{{ $appliedFilters['medical_program_id'] }}"
            data-program-id="{{ $appliedFilters['medical_program_id'] }}"
            x-show="$wire.filterMedicalProgramId === $el.dataset.programId"
        >
            @foreach ($drugs as $drug)
                <fieldset class="fieldset p-6 sm:p-8">
                    <legend class="legend">{{ mb_ucfirst($drug['name']) }}</legend>

                    <div class="space-y-2 text-gray-900 dark:text-gray-100">
                        <p class="font-semibold">
                            {{ __('dictionaries.mr_blank_type') }}:
                            <span>{{ $drug['mr_blank_type'] ? $this->dictionaries['MR_BLANK_TYPES'][$drug['mr_blank_type']] : '-' }}</span>
                        </p>
                        <p>
                            {{ __('dictionaries.drug_list.dosage_form_is_dosed') }}:
                            <span>{{ isset($drug['dosage_form_is_dosed']) ? ($drug['dosage_form_is_dosed'] ? __('forms.yes') : __('forms.no')) : '-' }}</span>
                        </p>

                        <p class="font-semibold">{{ __('dictionaries.drug_list.ingredient.label') }}:</p>
                        @foreach ($drug['ingredients'] as $ingredient)
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.ingredient.name') }}:
                                <span>{{ $ingredient['name'] }}</span>
                            </p>
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.ingredient.is_primary') }}:
                                <span>{{ $ingredient['is_primary'] ? __('forms.yes') : __('forms.no') }}</span>
                            </p>
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.ingredient.dosage.numerator_value') }}:
                                <span>{{ $ingredient['dosage']['numerator_value'] }}</span>
                            </p>
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.ingredient.dosage.numerator_unit') }}:
                                <span>{{ $this->getMedicationUnit($ingredient['dosage']['numerator_unit']) }}</span>
                            </p>
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.ingredient.dosage.denumerator_value') }}:
                                <span>{{ $ingredient['dosage']['denumerator_value'] }}</span>
                            </p>
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.ingredient.dosage.denumerator_unit') }}:
                                <span>{{ $this->getMedicationUnit($ingredient['dosage']['denumerator_unit']) }}</span>
                            </p>
                        @endforeach

                        @php
                            $unit = $drug['ingredients'][0]['dosage']['denumerator_unit'] ?? null;
                            $unitLabel = $unit ? $this->getMedicationUnit($unit) : '';
                            $packages = $drug['packages'] ?? [];

                            // The drug's own program limit comes first, its packages repeat it when the drug has none
                            $maxDailyDosage = collect($drug['program_medications'] ?? [])
                                ->concat(collect($packages)->pluck('program_medications')->collapse())
                                ->whereNotNull('max_daily_dosage')
                                ->value('max_daily_dosage');
                        @endphp

                        @if ($drug['daily_dosage'])
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.daily_dosage') }}:
                                <span>{{ $drug['daily_dosage'] }} {{ $unitLabel }}</span>
                            </p>
                        @endif

                        @if ($maxDailyDosage)
                            <p class="font-semibold">
                                {{ __('dictionaries.drug_list.max_daily_dosage') }}:
                                <span>{{ $maxDailyDosage }} {{ $unitLabel }}</span>
                            </p>
                        @endif

                        @if ($packages)
                            <p class="font-semibold">{{ __('dictionaries.drug_list.package.label') }}:</p>
                            @foreach ($packages as $package)
                                <p class="font-semibold">
                                    {{ __('dictionaries.drug_list.package.container_quantity') }}:
                                    <span>{{ $package['container_dosage']['numerator_value'] }}</span>
                                </p>
                                <p>
                                    {{ __('dictionaries.drug_list.package.container_quantity_unit') }}:
                                    <span>{{ $this->getMedicationUnit($package['container_dosage']['numerator_unit']) }}</span>
                                </p>
                                <p>
                                    {{ __('dictionaries.drug_list.package.primary_packages_count') }}:
                                    <span>{{ $package['container_dosage']['denumerator_value'] }}</span>
                                </p>
                                <p>
                                    {{ __('dictionaries.drug_list.package.primary_package_unit') }}:
                                    <span>{{ $this->getMedicationUnit($package['container_dosage']['denumerator_unit']) }}</span>
                                </p>
                                <p>
                                    {{ __('dictionaries.drug_list.package.min_sale_quantity') }}:
                                    <span>{{ $package['package_min_qty'] }} {{ $this->getMedicationUnit($package['container_dosage']['numerator_unit']) }}</span>
                                </p>
                                <p>
                                    {{ __('dictionaries.drug_list.package.package_quantity') }}:
                                    <span>{{ $package['package_qty'] }} {{ $this->getMedicationUnit($package['container_dosage']['numerator_unit']) }}</span>
                                </p>
                                @if ($package['max_request_dosage'])
                                    <p>
                                        {{ __('dictionaries.drug_list.package.max_request_quantity') }}:
                                        <span>{{ $package['max_request_dosage'] }} {{ $this->getMedicationUnit($package['container_dosage']['numerator_unit']) }}</span>
                                    </p>
                                @endif
                            @endforeach
                        @endif
                    </div>
                </fieldset>
            @endforeach

            <div class="pagination">{{ $drugs->links() }}</div>
        </section>
    @elseif ($drugs !== null && $appliedFilters !== [])
        <div
            class="shift-content mt-6 max-w-7xl pl-3.5"
            wire:key="drugs-empty-{{ $appliedFilters['medical_program_id'] }}"
            data-program-id="{{ $appliedFilters['medical_program_id'] }}"
            x-show="$wire.filterMedicalProgramId === $el.dataset.programId"
        >
            <x-nothing-found />
        </div>
    @endif

    <livewire:components.x-message :key="(string) str()->uuid()" />
</div>
