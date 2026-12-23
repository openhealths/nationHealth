<form wire:submit.prevent="validateEncounterEPrescription" class="space-y-6">
    <fieldset class="fieldset-card p-6 sm:p-8">
        <legend class="legend">{{ __('care-plan.medication') }}</legend>
        <div class="form-row-2 mt-6">
            <div class="form-group group md:col-span-2">
                <label for="encounterEPrescriptionProgram" class="label">
                    {{ __('device-requests.medical_program') }}
                </label>
                <select
                    id="encounterEPrescriptionProgram"
                    class="input-select peer w-full"
                    wire:model.live="encounterEPrescriptionForm.program_id"
                >
                    <option value="">{{ __('care-plan.prescription_medication') }}</option>
                    @foreach ($encounterEPrescriptionPrograms as $program)
                        <option value="{{ $program['id'] }}">{{ $program['name'] }}</option>
                    @endforeach
                </select>
                @if ($encounterEPrescriptionPrograms === [])
                    <p class="mt-1 text-xs text-gray-500">
                        {{ __('encounters.messages.medication_programs_unavailable') }}
                    </p>
                @endif
                @error('encounterEPrescriptionForm.program_id')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div x-data="{ showFilter: false }" class="md:col-span-2">
                <div class="form-group group">
                    <label for="encounterEPrescriptionSearch" class="label">
                        {{ __('encounters.eprescription.medication_search') }} *
                    </label>
                    <div class="flex items-center gap-4">
                        <input
                            type="text"
                            id="encounterEPrescriptionSearch"
                            class="peer input w-full"
                            placeholder="{{ __('encounters.eprescription.medication_search_placeholder') }}"
                            wire:model="encounterEPrescriptionSearchQuery"
                            wire:keydown.enter.prevent="searchEncounterEPrescriptionMedications"
                        />
                        <button
                            type="button"
                            class="button-primary shrink-0"
                            wire:click="searchEncounterEPrescriptionMedications"
                            wire:loading.attr="disabled"
                            wire:target="searchEncounterEPrescriptionMedications"
                        >
                            {{ __('forms.search') }}
                        </button>
                    </div>
                </div>

                <div class="mt-4 flex flex-wrap gap-2">
                    <button
                        type="button"
                        class="button-primary-outline-red"
                        wire:click="resetEncounterEPrescriptionSearch"
                    >
                        {{ __('forms.reset_all_filters') }}
                    </button>
                    <x-buttons.additional-filters @click="showFilter = ! showFilter" />
                </div>

                <div x-cloak x-show="showFilter" x-transition class="form-row-2 mt-6">
                    <div class="form-group group">
                        <label for="encounterEPrescriptionFilterInnmName" class="label">
                            {{ __('dictionaries.drug_list.inn_name') }}
                        </label>
                        <input
                            type="text"
                            id="encounterEPrescriptionFilterInnmName"
                            class="peer input w-full"
                            autocomplete="off"
                            wire:model="encounterEPrescriptionFilters.innm_name"
                            wire:keydown.enter.prevent="searchEncounterEPrescriptionMedications"
                        />
                    </div>
                    <div class="form-group group">
                        <label for="encounterEPrescriptionFilterForm" class="label">
                            {{ __('dictionaries.drug_list.dosage_form') }}
                        </label>
                        <select
                            id="encounterEPrescriptionFilterForm"
                            class="input-select peer w-full"
                            wire:model="encounterEPrescriptionFilters.innm_dosage_form"
                        >
                            <option value="">{{ __('forms.select') }}</option>
                            @foreach ($this->encounterEPrescriptionFilterOptions['MEDICATION_FORM'] ?? [] as $code => $name)
                                <option value="{{ $code }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group group">
                        <label for="encounterEPrescriptionFilterAtcCode" class="label">
                            {{ __('dictionaries.drug_list.medication_code_atc') }}
                        </label>
                        <select
                            id="encounterEPrescriptionFilterAtcCode"
                            class="input-select peer w-full"
                            wire:model="encounterEPrescriptionFilters.medication_code_atc"
                        >
                            <option value="">{{ __('forms.select') }}</option>
                            @foreach (config('ehealth.medications_atc_code') as $code)
                                <option value="{{ $code }}">
                                    {{ preg_match('/\p{Cyrillic}/u', $code) ? __('dictionaries.drug_list.atc_code_in_cyrillic', ['code' => $code]) : $code }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group group">
                        <label for="encounterEPrescriptionFilterBlankType" class="label">
                            {{ __('dictionaries.mr_blank_type') }}
                        </label>
                        <select
                            id="encounterEPrescriptionFilterBlankType"
                            class="input-select peer w-full"
                            wire:model="encounterEPrescriptionFilters.mr_blank_type"
                        >
                            <option value="">{{ __('forms.select') }}</option>
                            @foreach ($this->encounterEPrescriptionFilterOptions['MR_BLANK_TYPES'] ?? [] as $code => $name)
                                <option value="{{ $code }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>
            @if ($encounterEPrescriptionSearchResults !== [])
                <div class="space-y-3 md:col-span-2">
                    <div
                        class="max-h-96 space-y-2 overflow-y-auto rounded-lg border border-gray-200 p-3 dark:border-gray-600 dark:bg-gray-900/40"
                        wire:key="eprescription-search-page-{{ $encounterEPrescriptionSearchPage }}"
                    >
                        @foreach ($encounterEPrescriptionSearchResults as $drug)
                            <div
                                class="rounded-md border border-gray-200 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800"
                                wire:key="eprescription-drug-{{ $drug['id'] }}"
                            >
                                <p class="mb-2 font-medium text-gray-900 dark:text-gray-100">{{ $drug['name'] }}</p>
                                @include('livewire.encounter-package.parts.encounter-eprescription-drug-details')
                                <button
                                    type="button"
                                    class="button-primary mt-3"
                                    wire:click="selectEncounterEPrescriptionMedication('{{ $drug['id'] }}')"
                                >
                                    {{ __('forms.select') }}
                                </button>
                            </div>
                        @endforeach
                    </div>

                    @if ($encounterEPrescriptionSearchTotalPages > 1)
                        <div class="flex flex-wrap items-center justify-center gap-2">
                            <button
                                type="button"
                                class="button-minor text-sm"
                                wire:click="goToEncounterEPrescriptionSearchPage({{ $encounterEPrescriptionSearchPage - 1 }})"
                                @disabled($encounterEPrescriptionSearchPage <= 1)
                            >
                                {{ __('pagination.previous') }}
                            </button>
                            <span class="text-sm text-gray-600 dark:text-gray-300">
                                {{ $encounterEPrescriptionSearchPage }} / {{ $encounterEPrescriptionSearchTotalPages }}
                            </span>
                            <button
                                type="button"
                                class="button-minor text-sm"
                                wire:click="goToEncounterEPrescriptionSearchPage({{ $encounterEPrescriptionSearchPage + 1 }})"
                                @disabled($encounterEPrescriptionSearchPage >= $encounterEPrescriptionSearchTotalPages)
                            >
                                {{ __('pagination.next') }}
                            </button>
                        </div>
                    @endif
                </div>
            @elseif ($encounterEPrescriptionNothingFound)
                <p class="text-sm text-gray-500 md:col-span-2 dark:text-gray-400">{{ __('forms.nothing_found') }}</p>
            @endif
            <div class="form-group group md:col-span-2">
                <label for="encounterEPrescriptionMedication" class="label">
                    {{ __('encounters.eprescription.selected_medication') }}
                </label>
                <input
                    type="text"
                    id="encounterEPrescriptionMedication"
                    class="peer input w-full"
                    value="{{ $encounterEPrescriptionSelectedMedication['name'] ?? '' }}"
                    placeholder="{{ __('encounters.eprescription.medication_not_selected') }}"
                    readonly
                />
                @error('encounterEPrescriptionForm.medication_id')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-group group">
                <label for="encounterEPrescriptionCategory" class="label">{{ __('forms.category') }}</label>
                <select
                    id="encounterEPrescriptionCategory"
                    class="input-select peer w-full"
                    wire:model="encounterEPrescriptionForm.category"
                >
                    @foreach ($this->encounterEPrescriptionCategories as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
                @if ($this->encounterEPrescriptionCategories === [])
                    <p class="text-error">{{ __('medication-requests.category_dictionary_unavailable') }}</p>
                @endif
                @error('encounterEPrescriptionForm.category')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-group group">
                <label for="encounterEPrescriptionQuantity" class="label">{{ __('care-plan.quantity') }} *</label>
                <input
                    type="number"
                    id="encounterEPrescriptionQuantity"
                    min="0.01"
                    step="any"
                    class="peer input w-full"
                    wire:model="encounterEPrescriptionForm.medication_qty"
                />
                @error('encounterEPrescriptionForm.medication_qty')
                    <p class="text-error">{{ $message }}</p>
                @enderror
                @if (!empty($encounterEPrescriptionSelectedMedication))
                    <p class="mt-1 text-xs text-gray-500">
                        {{ __('encounters.eprescription.quantity_packaging_hint') }}
                    </p>
                @endif
            </div>
            <div class="form-group group">
                <label for="encounterEPrescriptionUnit" class="label">{{ __('encounters.eprescription.unit') }}</label>
                <input
                    type="text"
                    id="encounterEPrescriptionUnit"
                    class="peer input w-full"
                    value="{{ $this->encounterEPrescriptionUnitLabel }}"
                    readonly
                />
            </div>
        </div>
    </fieldset>

    <fieldset class="fieldset-card p-6 sm:p-8">
        <legend class="legend">{{ __('encounters.eprescription.dosage') }}</legend>
        <div class="form-row-2 mt-6">
            <div class="form-group group md:col-span-2">
                <label for="encounterEPrescriptionSignature" class="label"
                    >{{ __('medication-requests.signatura') }} *</label>
                <input
                    type="text"
                    id="encounterEPrescriptionSignature"
                    class="peer input w-full"
                    wire:model="encounterEPrescriptionForm.signature_text"
                />
                @error('encounterEPrescriptionForm.signature_text')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-group group">
                <label for="encounterEPrescriptionMaxDosePerAdministration" class="label">
                    {{ __('encounters.eprescription.max_dose_per_administration') }} *
                    @if ($this->encounterEPrescriptionUnitLabel !== '')
                        ({{ $this->encounterEPrescriptionUnitLabel }})
                    @endif
                </label>
                <input
                    type="number"
                    id="encounterEPrescriptionMaxDosePerAdministration"
                    min="0.01"
                    step="any"
                    class="peer input w-full"
                    wire:model="encounterEPrescriptionForm.max_dose_per_administration"
                />
                @error('encounterEPrescriptionForm.max_dose_per_administration')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-group group">
                <label for="encounterEPrescriptionMaxDosePerPeriod" class="label">
                    {{ __('encounters.eprescription.max_dose_per_period') }} *
                    @if ($this->encounterEPrescriptionUnitLabel !== '')
                        ({{ $this->encounterEPrescriptionUnitLabel }})
                    @endif
                </label>
                <input
                    type="number"
                    id="encounterEPrescriptionMaxDosePerPeriod"
                    min="0.01"
                    step="any"
                    class="peer input w-full"
                    wire:model="encounterEPrescriptionForm.max_dose_per_period"
                />
                @error('encounterEPrescriptionForm.max_dose_per_period')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="form-group">
                <x-forms.date
                    wire:model="encounterEPrescriptionForm.started_at"
                    name="encounterEPrescriptionStartedAt"
                    id="encounterEPrescriptionStartedAt"
                    required
                    :label="__('encounters.eprescription.course_start')"
                    error="encounterEPrescriptionForm.started_at"
                />
            </div>
            <div class="form-group">
                <x-forms.date
                    wire:model="encounterEPrescriptionForm.ended_at"
                    name="encounterEPrescriptionEndedAt"
                    id="encounterEPrescriptionEndedAt"
                    required
                    :label="__('encounters.eprescription.course_end')"
                    error="encounterEPrescriptionForm.ended_at"
                />
            </div>
        </div>
    </fieldset>

    <fieldset class="fieldset-card p-6 sm:p-8">
        <legend class="legend">{{ __('forms.authentication') }}</legend>
        <div class="form-group group">
            <label for="encounterEPrescriptionInformWith" class="label">
                {{ __('encounters.eprescription.patient_authentication') }} *
            </label>
            <select
                id="encounterEPrescriptionInformWith"
                class="input-select peer w-full"
                wire:model="encounterEPrescriptionForm.inform_with"
            >
                <option value="">{{ __('encounters.eprescription.select_authentication') }}</option>
                @foreach ($encounterEPrescriptionAuthMethods as $method)
                    <option value="{{ $method['value'] ?? $method['uuid'] }}">{{ $method['label'] }}</option>
                @endforeach
            </select>
            @error('encounterEPrescriptionForm.inform_with')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </fieldset>

    @if ($encounterEPrescriptionWarningMessage !== '')
        <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
            {{ $encounterEPrescriptionWarningMessage }}
        </div>
    @endif

    @if ($encounterEPrescriptionRequestIdToSign !== null)
        <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
            {{ __('medication-requests.pending_signing_note') }}
        </p>
    @endif

    <div class="mt-8 flex w-full justify-start gap-4">
        <a href="{{ $encounterReturnUrl }}" class="button-minor">{{ __('forms.back') }}</a>
        <button type="submit" class="button-primary">
            {{ $encounterEPrescriptionRequestIdToSign !== null ? __('medication-requests.resume_signing') : __('forms.create_and_sign') }}
        </button>
    </div>
</form>
