<fieldset class="fieldset">
    <legend class="legend">{{ __('forms.main_information') }}</legend>

    <div class="mb-4 flex gap-20 md:mb-5">
        <h2 class="default-p font-bold">{{ __('medical-events.information_source') }}</h2>
        <div class="flex items-center">
            <input
                @change="
                    modalObservation.primarySource = true;
                    @if ($isEncounterContext)
                        modalObservation.performerEmployeeId ||= $wire.form.encounter.performerId;
                    @endif
                "
                x-model.boolean="modalObservation.primarySource"
                id="observationSourcePerformer"
                type="radio"
                value="true"
                name="primarySource"
                class="default-radio"
                :checked="modalObservation.primarySource === true"
            />
            <label for="observationSourcePerformer" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                {{ __('medical-events.performer') }}
            </label>
        </div>

        @unless (auth()->user()->isAssistantOnly())
            <div class="flex items-center">
                <input
                    @change="
                        modalObservation.primarySource = false;
                        modalObservation.performerEmployeeId = '';
                    "
                    x-model.boolean="modalObservation.primarySource"
                    id="observationSourcePatient"
                    type="radio"
                    value="false"
                    name="primarySource"
                    class="default-radio"
                    :checked="modalObservation.primarySource === false"
                />
                <label for="observationSourcePatient" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                    {{ __('medical-events.other_source') }}
                </label>
            </div>
        @endunless
    </div>

    <div
        x-data="{
            loincCodeMap: $wire.entangle('observationLoincCodeMap'),
            customCodeMap: $wire.entangle('observationCustomCodeMap'),
            codeableConceptValues: $wire.entangle('codeableConceptValues'),
        }"
    >
        @if ($isEncounterContext)
            <div x-show="modalObservation.primarySource === true">
                <div class="form-row-modal">
                    <div>
                        <label for="observationPerformerEmployee" class="label-modal">
                            {{ __('medical-events.performer_employee') }}
                        </label>
                        <x-forms.listbox
                            x-model="modalObservation.performerEmployeeId"
                            id="observationPerformerEmployee"
                            options-expression="employeeListboxOptions($wire.employees)"
                            modal
                            :is-clearable="true"
                        />

                        <p class="text-error text-xs" x-show="! modalObservation.performerEmployeeId">
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>
            </div>
        @endif

        <div x-show="modalObservation.primarySource === false">
            <div class="form-row-modal">
                <div>
                    <label for="observationReportOrigin" class="label-modal">
                        {{ __('medical-events.source_link') }}
                    </label>
                    @if ($isEncounterContext)
                        <x-forms.listbox
                            x-model="modalObservation.reportOriginCode"
                            id="observationReportOrigin"
                            :options="$this->dictionaries['eHealth/report_origins']"
                            modal
                            :is-clearable="true"
                            required-when="true"
                        />
                    @else
                        <select
                            class="input-modal"
                            x-model="modalObservation.reportOriginCode"
                            id="observationReportOrigin"
                            type="text"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($this->dictionaries['eHealth/report_origins'] as $key => $reportOrigin)
                                <option value="{{ $key }}">{{ $reportOrigin }}</option>
                            @endforeach
                        </select>
                    @endif

                    <p
                        class="text-error text-xs"
                        x-show="
                            ! Object.keys($wire.dictionaries['eHealth/report_origins']).includes(
                                modalObservation.reportOriginCode,
                            )
                        "
                    >
                        {{ __('forms.field_empty') }}
                    </p>
                </div>
            </div>
        </div>

        <div class="form-row-modal">
            <div>
                <label for="performerCategories" class="label-modal"> {{ __('observations.category') }} </label>
                @if (($context ?? 'encounter') === 'encounter')
                    <div
                        x-listbox
                        x-data="{
                            optionsMounted: false,
                            get choices() { return (modalObservation.codingSystem === 'icf' ? $wire.dictionaries['eHealth/ICF/observation_categories'] : $wire.dictionaries['eHealth/observation_categories']) ?? {}; },

                            get choice() {
                                return modalObservation.categoryCode;
                            },

                            set choice(value) {
                                if (value === modalObservation.categoryCode) return;
                                modalObservation.categoryCode = value;
                                $nextTick(() => {
                                    {{ (int) $isEncounterContext }} && (modalObservation.codeCode = '')
                                });
                            }
                        }"
                        x-model="choice"
                        x-effect="if ($listbox.isOpen) optionsMounted = true"
                        class="encounter-listbox"
                        :class="{ 'z-50': $listbox.isOpen }"
                    >
                        <button
                            x-listbox:button
                            type="button"
                            :id="'performerCategories'"
                            :aria-labelledby="null"
                            class="input-modal peer has-clear"
                            x-text="choices[modalObservation.categoryCode] ?? @js(__('forms.select'))"
                        ></button>
                        <button
                            type="button"
                            x-cloak
                            x-show="modalObservation.categoryCode != null && modalObservation.categoryCode !== ''"
                            @click="choice = ''; $el.previousElementSibling.focus()"
                            aria-label="{{ __('forms.clear_selection') }}"
                            class="dropdown-clear"
                        >
                            @icon('close', 'size-4')
                        </button>
                        <ul x-listbox:options x-cloak :aria-labelledby="'performerCategories'" x-required-choice="true" class="dropdown-panel">
                            <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                {{ __('forms.select') }}
                            </li>
                            <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                            </template>
                        </ul>
                    </div>
                @else
                    <select
                        class="input-modal"
                        x-model="modalObservation.categoryCode"
                        id="performerCategories"
                        type="text"
                        required
                    >
                        <option value="" selected>{{ __('forms.select') }}</option>
                        <template
                            x-for="
                                (label, key) in modalObservation.codingSystem === 'icf'
                                    ? $wire.dictionaries['eHealth/ICF/observation_categories']
                                    : $wire.dictionaries['eHealth/observation_categories']
                            "
                            :key="key"
                        >
                            <option :value="key" :selected="key === modalObservation.categoryCode" x-text="label"></option>
                        </template>
                    </select>
                @endif

                <p
                    class="text-error text-xs"
                    x-show="
                        ! (
                            Object.keys(observationCategoriesDictionary).includes(modalObservation.categoryCode) ||
                            Object.keys(icfObservationCategoriesDictionary).includes(modalObservation.categoryCode)
                        )
                    "
                >
                    {{ __('forms.field_empty') }}
                </p>
            </div>

            <div>
                <label for="performerCode" class="label-modal"> {{ __('observations.code') }} </label>

                {{-- Show select2 when code is laboratory (loinc) --}}
                <template x-if="modalObservation.categoryCode === 'laboratory' && modalObservation.codingSystem === 'loinc'">
                    <x-select2
                        modelPath="modalObservation.codeCode"
                        dictionaryName="eHealth/LOINC/observation_codes"
                        id="performerCode"
                    />
                </template>

                {{-- Show select2 for ICF --}}
                <template
                    x-if="
                        modalObservation.codingSystem === 'icf' &&
                        ['functions', 'structures', 'activities', 'environmental'].includes(
                            modalObservation.categoryCode,
                        )
                    "
                >
                    <x-select2
                        modelPath="modalObservation.codeCode"
                        dictionaryName="eHealth/ICF/classifiers"
                        id="performerCode"
                    />
                </template>

                {{-- Show filtered select for custom dictionary --}}
                <template x-if="modalObservation.codingSystem === 'custom'">
                    @if (($context ?? 'encounter') === 'encounter')
                        <div
                            x-listbox
                            x-data="{ optionsMounted: false, get choices() { return (Object.fromEntries(Object.entries($wire.dictionaries['eHealth/custom/observation_codes'] ?? {}).filter(([key]) => (customCodeMap[modalObservation.categoryCode] ?? []).includes(key)))) ?? {}; } }"
                            x-model="modalObservation.codeCode"
                            x-effect="if ($listbox.isOpen) optionsMounted = true"
                            class="encounter-listbox"
                            :class="{ 'z-50': $listbox.isOpen }"
                        >
                            <button
                                x-listbox:button
                                type="button"
                                :id="'performerCode'"
                                :aria-labelledby="null"
                                class="input-modal peer has-clear"
                                x-text="choices[modalObservation.codeCode] ?? @js(__('forms.select'))"
                            ></button>
                            <button
                                type="button"
                                x-cloak
                                x-show="modalObservation.codeCode != null && modalObservation.codeCode !== ''"
                                @click="modalObservation.codeCode = ''; $el.previousElementSibling.focus()"
                                aria-label="{{ __('forms.clear_selection') }}"
                                class="dropdown-clear"
                            >
                                @icon('close', 'size-4')
                            </button>
                            <ul x-listbox:options x-cloak :aria-labelledby="'performerCode'" x-required-choice="true" class="dropdown-panel">
                                <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                    {{ __('forms.select') }}
                                </li>
                                <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                    <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                </template>
                            </ul>
                        </div>
                    @else
                        <select
                            class="input-modal"
                            x-model="modalObservation.codeCode"
                            id="performerCode"
                            type="text"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($this->dictionaries['eHealth/custom/observation_codes'] as $key => $code)
                                <template x-if="(customCodeMap[modalObservation.categoryCode] ?? []).includes('{{ $key }}')">
                                    <option value="{{ $key }}" :selected="modalObservation.codeCode === '{{ $key }}'">
                                        {{ $code }}
                                    </option>
                                </template>
                            @endforeach
                        </select>
                    @endif
                </template>

                <template x-if="modalObservation.categoryCode !== 'laboratory' && modalObservation.codingSystem === 'loinc'">
                    @if (($context ?? 'encounter') === 'encounter')
                        <div
                            x-listbox
                            x-data="{ optionsMounted: false, get choices() { return (Object.fromEntries((loincCodeMap[modalObservation.categoryCode] ?? []).map(code => [code, $wire.dictionaries['eHealth/LOINC/observation_codes'][code]]))) ?? {}; } }"
                            x-model="modalObservation.codeCode"
                            x-effect="if ($listbox.isOpen) optionsMounted = true"
                            class="encounter-listbox"
                            :class="{ 'z-50': $listbox.isOpen }"
                        >
                            <button
                                x-listbox:button
                                type="button"
                                :id="'performerCode'"
                                :aria-labelledby="null"
                                class="input-modal peer has-clear"
                                x-text="choices[modalObservation.codeCode] ?? @js(__('forms.select'))"
                            ></button>
                            <button
                                type="button"
                                x-cloak
                                x-show="modalObservation.codeCode != null && modalObservation.codeCode !== ''"
                                @click="modalObservation.codeCode = ''; $el.previousElementSibling.focus()"
                                aria-label="{{ __('forms.clear_selection') }}"
                                class="dropdown-clear"
                            >
                                @icon('close', 'size-4')
                            </button>
                            <ul x-listbox:options x-cloak :aria-labelledby="'performerCode'" x-required-choice="true" class="dropdown-panel">
                                <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                    {{ __('forms.select') }}
                                </li>
                                <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                    <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                </template>
                            </ul>
                        </div>
                    @else
                        <select
                            class="input-modal"
                            x-model="modalObservation.codeCode"
                            id="performerCode"
                            type="text"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            <template x-for="code in (loincCodeMap[modalObservation.categoryCode] ?? [])" :key="code">
                                <option
                                    :value="code"
                                    :selected="code === modalObservation.codeCode"
                                    x-text="$wire.dictionaries['eHealth/LOINC/observation_codes'][code]"
                                ></option>
                            </template>
                        </select>
                    @endif
                </template>

                <p
                    class="text-error text-xs"
                    x-show="
                        ! (
                            Object.keys(observationCodesDictionary).includes(modalObservation.codeCode) ||
                            Object.keys(icfObservationCodesDictionary).includes(modalObservation.codeCode) ||
                            Object.keys(customObservationCodesDictionary).includes(modalObservation.codeCode)
                        )
                    "
                >
                    {{ __('forms.field_empty') }}
                </p>
            </div>
        </div>

        {{-- value codeable concept --}}
        <template
            x-if="
                valueMap[modalObservation.codeCode] && valueMap[modalObservation.codeCode][1] === 'valueCodeableConcept'
            "
        >
            <div class="form-row-modal">
                <div>
                    <label for="valueCodeableConcept" class="label-modal"> {{ __('observations.value') }} </label>

                    @if (($context ?? 'encounter') === 'encounter')
                        <div
                            x-listbox
                            x-data="{ optionsMounted: false, get choices() { return (codeableConceptValues[valueMap[modalObservation.codeCode]?.[0]]) ?? {}; } }"
                            x-model="modalObservation.valueCodeableConcept"
                            x-effect="if ($listbox.isOpen) optionsMounted = true"
                            class="encounter-listbox"
                            :class="{ 'z-50': $listbox.isOpen }"
                        >
                            <button
                                x-listbox:button
                                type="button"
                                :id="'valueCodeableConcept'"
                                :aria-labelledby="null"
                                class="input-modal peer has-clear"
                                x-text="choices[modalObservation.valueCodeableConcept] ?? @js(__('forms.select'))"
                            ></button>
                            <button
                                type="button"
                                x-cloak
                                x-show="modalObservation.valueCodeableConcept != null && modalObservation.valueCodeableConcept !== ''"
                                @click="modalObservation.valueCodeableConcept = ''; $el.previousElementSibling.focus()"
                                aria-label="{{ __('forms.clear_selection') }}"
                                class="dropdown-clear"
                            >
                                @icon('close', 'size-4')
                            </button>
                            <ul x-listbox:options x-cloak :aria-labelledby="'valueCodeableConcept'" x-required-choice="true" class="dropdown-panel">
                                <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                    {{ __('forms.select') }}
                                </li>
                                <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                    <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                </template>
                            </ul>
                        </div>
                    @else
                        <select
                            class="input-modal"
                            x-model="modalObservation.valueCodeableConcept"
                            x-effect="
                                codeableConceptValues[valueMap[modalObservation.codeCode]?.[0]] &&
                                modalObservation.valueCodeableConcept &&
                                $nextTick(() => ($el.value = modalObservation.valueCodeableConcept))
                            "
                            id="valueCodeableConcept"
                            type="text"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            <template
                                :key="key"
                                x-for="(label, key) in codeableConceptValues[valueMap[modalObservation.codeCode]?.[0]]"
                            >
                                <option :value="key" x-text="label"></option>
                            </template>
                        </select>
                    @endif
                    <p x-show="!Object.keys(codeableConceptValues[valueMap[modalObservation.codeCode]?.[0]] ?? {}).length" role="alert">
                        {{ __('observations.validation.answer_list_unavailable') }}
                    </p>
                </div>
            </div>
        </template>

        {{-- value boolean --}}
        <template x-if="valueMap[modalObservation.codeCode] && valueMap[modalObservation.codeCode][1] === 'valueBoolean'">
            <div class="flex gap-20">
                <h3 class="default-p font-bold">{{ __('observations.value') }}</h3>

                <div>
                    <input
                        @change="modalObservation.valueBoolean = true"
                        id="valueBooleanYes"
                        type="radio"
                        value="yes"
                        name="valueBoolean"
                        class="default-radio"
                        :checked="modalObservation.valueBoolean === true"
                    />
                    <label for="valueBooleanYes" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                        {{ __('forms.yes') }}
                    </label>
                </div>

                <div>
                    <input
                        @change="modalObservation.valueBoolean = false"
                        id="valueBooleanNo"
                        type="radio"
                        value="no"
                        name="valueBoolean"
                        class="default-radio"
                        :checked="modalObservation.valueBoolean === false"
                    />
                    <label for="valueBooleanNo" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                        {{ __('forms.no') }}
                    </label>
                </div>

                <p class="text-error text-xs" x-show="modalObservation.valueBoolean === undefined">
                    {{ __('forms.field_empty') }}
                </p>
            </div>
        </template>

        {{-- value string --}}
        <template x-if="valueMap[modalObservation.codeCode] && valueMap[modalObservation.codeCode][1] === 'valueString'">
            <div class="form-row-modal">
                <div>
                    <label for="valueString" class="label-modal"> {{ __('observations.value') }} </label>
                    <input
                        x-model="modalObservation.valueString"
                        type="text"
                        name="valueString"
                        id="valueString"
                        class="input-modal"
                        autocomplete="off"
                    />

                    <p class="text-error text-xs" x-show="(modalObservation.valueString || '').trim().length === 0">
                        {{ __('forms.field_empty') }}
                    </p>
                </div>
            </div>
        </template>

        {{-- value quantity --}}
        <template x-if="valueMap[modalObservation.codeCode] && valueMap[modalObservation.codeCode][1] === 'valueQuantity'">
            <div class="form-row-modal">
                <form class="mx-auto max-w-xs">
                    <label for="valueQuantity" class="mb-2 block text-sm font-medium text-gray-900 dark:text-white">
                        {{ __('observations.value') }}
                        <span x-show="valueMap[modalObservation.codeCode]?.[2]">
                            ({{ __('observations.value_quantity_unit') }} "<span x-text="$wire.dictionaries['eHealth/ucum/units'][valueMap[modalObservation.codeCode][2]]"></span>")
                        </span>
                    </label>
                    <div
                        class="relative flex max-w-32 items-center"
                        x-data="{
                            get min() {
                                const range = this.valueMap[this.modalObservation.codeCode]?.[0]?.split('-');
                                return parseInt(range?.[0] || 0);
                            },

                            get max() {
                                const range = this.valueMap[this.modalObservation.codeCode]?.[0]?.split('-');
                                return parseInt(range?.[1] || 10000);
                            },

                            updateValueQuantity() {
                                const unit = this.valueMap[this.modalObservation.codeCode][2];

                                this.modalObservation.valueQuantityComparator = '=';
                                this.modalObservation.valueQuantityUnit = unit;
                                this.modalObservation.valueQuantitySystem = 'eHealth/ucum/units';
                                this.modalObservation.valueQuantityCode = unit;
                            },
                        }"
                    >
                        <button
                            type="button"
                            id="decrement-button"
                            :disabled="!!componentMap[modalObservation.codeCode]?.calculation"
                            @click="
                                modalObservation.valueQuantityValue = Math.max(
                                    min,
                                    (modalObservation.valueQuantityValue || 0) - 1,
                                );

                                if (! modalObservation.valueQuantityUnit) {
                                    updateValueQuantity();
                                }
                            "
                            class="h-11 rounded-s-lg border border-gray-300 bg-gray-100 p-3 hover:bg-gray-200 focus:ring-2 focus:ring-gray-100 focus:outline-none dark:border-gray-600 dark:bg-gray-700 dark:hover:bg-gray-600 dark:focus:ring-gray-700"
                        >
                            <svg
                                class="h-3 w-3 text-gray-900 dark:text-white"
                                aria-hidden="true"
                                xmlns="http://www.w3.org/2000/svg"
                                fill="none"
                                viewBox="0 0 18 2"
                            >
                                <path
                                    stroke="currentColor"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M1 1h16"
                                />
                            </svg>
                        </button>

                        <input
                            type="text"
                            id="valueQuantity"
                            aria-describedby="quantity"
                            class="block h-11 w-full border-x-0 border-gray-300 bg-gray-50 py-2.5 text-center text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder-gray-400 dark:focus:border-blue-500 dark:focus:ring-blue-500"
                            placeholder="1"
                            required
                            x-model.number="modalObservation.valueQuantityValue"
                            autocomplete="off"
                            :readonly="!!componentMap[modalObservation.codeCode]?.calculation"
                            :min="min"
                            :max="max"
                            @input="
                                if (modalObservation.valueQuantityValue < min)
                                    modalObservation.valueQuantityValue = min;
                                if (modalObservation.valueQuantityValue > max)
                                    modalObservation.valueQuantityValue = max;

                                updateValueQuantity();
                            "
                        />

                        <button
                            type="button"
                            id="increment-button"
                            :disabled="!!componentMap[modalObservation.codeCode]?.calculation"
                            @click="
                                modalObservation.valueQuantityValue = Math.min(
                                    max,
                                    (modalObservation.valueQuantityValue || 0) + 1,
                                );

                                if (! modalObservation.valueQuantityUnit) {
                                    updateValueQuantity();
                                }
                            "
                            class="h-11 rounded-e-lg border border-gray-300 bg-gray-100 p-3 hover:bg-gray-200 focus:ring-2 focus:ring-gray-100 focus:outline-none dark:border-gray-600 dark:bg-gray-700 dark:hover:bg-gray-600 dark:focus:ring-gray-700"
                        >
                            <svg
                                class="h-3 w-3 text-gray-900 dark:text-white"
                                aria-hidden="true"
                                xmlns="http://www.w3.org/2000/svg"
                                fill="none"
                                viewBox="0 0 18 18"
                            >
                                <path
                                    stroke="currentColor"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    stroke-width="2"
                                    d="M9 1v16M1 9h16"
                                />
                            </svg>
                        </button>
                    </div>

                    <p id="quantity" class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        <span
                            x-text="
                            modalObservation?.codeCode && valueMap[modalObservation.codeCode]?.[0] && valueMap[modalObservation.codeCode][0].includes('-') ?
                            '{{ __('forms.start') }} ' + valueMap[modalObservation.codeCode][0].split('-')[0] + ' {{ __('forms.end') }} ' + valueMap[modalObservation.codeCode][0].split('-')[1] :
                            ''
                        "
                        ></span>
                    </p>
                </form>
            </div>
        </template>

        {{-- value date time --}}
        <template x-if="valueMap[modalObservation.codeCode] && valueMap[modalObservation.codeCode][1] === 'valueDateTime'">
            <div class="form-row-3">
                <div>
                    <x-forms.date
                        modal
                        x-model="modalObservation.valueDate"
                        datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                        name="valueDate"
                        id="valueDate"
                        required
                        :label="__('observations.value_date')"
                    />

                    <p class="text-error text-xs" x-show="(modalObservation.valueDate || '').trim().length === 0">
                        {{ __('forms.field_empty') }}
                    </p>
                </div>

                <div class="w-1/2">
                    <x-forms.time
                        modal
                        x-model="modalObservation.valueTime"
                        name="valueTime"
                        id="valueTime"
                        required
                        :label="__('forms.time')"
                    />

                    <p class="text-error text-xs" x-show="(modalObservation.valueTime || '').trim().length === 0">
                        {{ __('forms.field_empty') }}
                    </p>
                </div>
            </div>
        </template>

        {{-- Components defined by the configuration of the observation code --}}
        <template x-if="componentMap[modalObservation.codeCode]">
            <div
                x-data="{
                    get config() {
                        return this.componentMap[this.modalObservation.codeCode];
                    },

                    syncComponents() {
                        if (! this.config) {
                            return;
                        }

                        const configuredCodes = this.config.components.map((configured) => configured.code);
                        const currentCodes = this.modalObservation.components.map((component) => component.codeCode);

                        if (currentCodes.join() === configuredCodes.join()) {
                            return;
                        }

                        this.modalObservation.components = this.config.components.map((configured) => {
                            const existing = this.modalObservation.components.find(
                                (component) => component.codeCode === configured.code,
                            );

                            return {
                                codeCode: configured.code,
                                codeSystem: configured.system,
                                valueCode: existing?.valueCode ?? '',
                                valueSystem: configured.binding ?? '',
                                valueQuantityValue: existing?.valueQuantityValue ?? '',
                                valueQuantityCode: configured.unit ?? '',
                                interpretationCode: '',
                            };
                        });
                    },

                    calculateValue() {
                        if (this.config?.calculation !== 'SUM') {
                            return;
                        }

                        const scores = this.config.scores;
                        const components = this.modalObservation.components;
                        const unit = this.valueMap[this.modalObservation.codeCode]?.[2] ?? '';
                        const isRequiredAnswered = this.config.components.every(
                            (configured, index) =>
                                ! configured.required ||
                                components[index]?.valueCode ||
                                (components[index]?.valueQuantityValue ?? '') !== '',
                        );

                        this.modalObservation.valueQuantityValue = isRequiredAnswered
                            ? components.reduce(
                                  (sum, component) => sum + (scores[component.valueSystem]?.[component.valueCode] ?? 0),
                                  0,
                              )
                            : '';
                        this.modalObservation.valueQuantityComparator = '=';
                        this.modalObservation.valueQuantityUnit = unit;
                        this.modalObservation.valueQuantitySystem = 'eHealth/ucum/units';
                        this.modalObservation.valueQuantityCode = unit;
                    },
                }"
                x-effect="
                    syncComponents();
                    calculateValue();
                "
            >
                <h3 class="default-p my-10 font-bold">{{ __('observations.components') }}</h3>

                <template x-for="(configured, index) in config.components" :key="configured.code">
                    <div class="form-row-modal">
                        <template x-if="modalObservation.components[index]?.codeCode === configured.code">
                            <div>
                                <label
                                    :for="`observationComponent${index}`"
                                    class="label-modal"
                                    x-text="$wire.dictionaries[configured.system]?.[configured.code]"
                                ></label>

                                <template x-if="configured.valueType === 'valueCodeableConcept'">
                                    @if (($context ?? 'encounter') === 'encounter')
                                        <div
                                            x-listbox
                                            x-data="{ optionsMounted: false, get choices() { return ($wire.dictionaries[configured.binding]) ?? {}; } }"
                                            x-model="modalObservation.components[index].valueCode"
                                            x-effect="if ($listbox.isOpen) optionsMounted = true"
                                            class="encounter-listbox"
                                            :class="{ 'z-50': $listbox.isOpen }"
                                        >
                                            <button
                                                x-listbox:button
                                                type="button"
                                                :id="`observationComponent${index}`"
                                                :aria-labelledby="null"
                                                class="input-modal peer has-clear"
                                                x-text="choices[modalObservation.components[index].valueCode] ?? @js(__('forms.select'))"
                                            ></button>
                                            <button
                                                type="button"
                                                x-cloak
                                                x-show="modalObservation.components[index].valueCode != null && modalObservation.components[index].valueCode !== ''"
                                                @click="modalObservation.components[index].valueCode = ''; $el.previousElementSibling.focus()"
                                                aria-label="{{ __('forms.clear_selection') }}"
                                                class="dropdown-clear"
                                            >
                                                @icon('close', 'size-4')
                                            </button>
                                            <ul x-listbox:options x-cloak :aria-labelledby="`observationComponent${index}`" class="dropdown-panel">
                                                <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                                    {{ __('forms.select') }}
                                                </li>
                                                <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                                    <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                                </template>
                                            </ul>
                                        </div>
                                    @else
                                        <select
                                            class="input-modal"
                                            :id="`observationComponent${index}`"
                                            x-model="modalObservation.components[index].valueCode"
                                        >
                                            <option value="" selected>{{ __('forms.select') }}</option>
                                            <template
                                                x-for="(label, key) in ($wire.dictionaries[configured.binding] ?? {})"
                                                :key="key"
                                            >
                                                <option
                                                    :value="key"
                                                    :selected="key === modalObservation.components[index].valueCode"
                                                    x-text="label"
                                                ></option>
                                            </template>
                                        </select>
                                    @endif
                                </template>

                                <p x-show="configured.valueType === 'valueCodeableConcept' && !Object.keys($wire.dictionaries[configured.binding] ?? {}).length" role="alert">
                                    {{ __('observations.validation.answer_list_unavailable') }}
                                </p>

                                <template x-if="configured.valueType === 'valueQuantity'">
                                    <div>
                                        <input
                                            type="number"
                                            class="input-modal"
                                            :id="`observationComponent${index}`"
                                            :min="configured.min"
                                            :max="configured.max"
                                            x-model.number="modalObservation.components[index].valueQuantityValue"
                                            autocomplete="off"
                                        />
                                        <p
                                            class="mt-2 text-sm text-gray-500 dark:text-gray-400"
                                            x-show="configured.min !== null && configured.max !== null"
                                            x-text="
                                                '{{ __('forms.start') }} ' + configured.min + ' {{ __('forms.end') }} ' + configured.max
                                            "
                                        ></p>
                                    </div>
                                </template>

                                <p
                                    class="text-error text-xs"
                                    x-show="
                                        configured.required &&
                                        ! modalObservation.components[index].valueCode &&
                                        modalObservation.components[index].valueQuantityValue === ''
                                    "
                                >
                                    {{ __('forms.field_empty') }}
                                </p>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </template>

        {{-- Функції організму (b) --}}
        <template x-if="modalObservation.codeCode.startsWith('b') && modalObservation.codingSystem === 'icf'">
            <div>
                <h3 class="default-p my-10 font-bold">{{ __('observations.components') }}</h3>

                <div class="form-row-modal">
                    <div>
                        <label for="extentCode" class="label-modal">
                            {{ __('observations.extent_or_magnitude_of_impairment') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment']) }"
                                x-model="modalObservation.components[0].valueCode"
                                x-init="
                                                                modalObservation.components[0].codeCode = 'extent_or_magnitude_of_impairment';
                                                                modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                                                if (! modalObservation.components[0].valueSystem) {
                                                                    modalObservation.components[0].valueSystem =
                                                                        'eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment';
                                                                }

                                                                if (! modalObservation.components[0].valueCode) {
                                                                    modalObservation.components[0].valueCode = '';
                                                                }"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'extentCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].valueCode != null && modalObservation.components[0].valueCode !== ''"
                                    @click="modalObservation.components[0].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'extentCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-init="
                                    modalObservation.components[0].codeCode = 'extent_or_magnitude_of_impairment';
                                    modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                    if (! modalObservation.components[0].valueSystem) {
                                        modalObservation.components[0].valueSystem =
                                            'eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment';
                                    }

                                    if (! modalObservation.components[0].valueCode) {
                                        modalObservation.components[0].valueCode = '';
                                    }
                                "
                                x-model="modalObservation.components[0].valueCode"
                                id="extentCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment'] as $key => $extentOrMagnitudeOfImpairment)
                                    <option value="{{ $key }}">{{ $extentOrMagnitudeOfImpairment }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(
                                    $wire.dictionaries['eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment'],
                                ).includes(modalObservation.components[0].valueCode)
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="extentInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[0].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'extentInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].interpretationCode != null && modalObservation.components[0].interpretationCode !== ''"
                                    @click="modalObservation.components[0].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'extentInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[0].interpretationCode"
                                id="extentInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $interpretation)
                                    <option value="{{ $key }}">{{ $interpretation }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[0].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>
            </div>
        </template>

        {{-- Структури організму (s) --}}
        <template x-if="modalObservation.codeCode.startsWith('s') && modalObservation.codingSystem === 'icf'">
            <div>
                <h3 class="default-p my-10 font-bold">{{ __('observations.components') }}</h3>

                <div class="form-row-modal">
                    <div>
                        <label for="extentCode" class="label-modal">
                            {{ __('observations.extent_or_magnitude_of_impairment') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment']) }"
                                x-model="modalObservation.components[0].valueCode"
                                x-init="
                                                                modalObservation.components[0].codeCode = 'extent_or_magnitude_of_impairment';
                                                                modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                                                if (! modalObservation.components[0].valueSystem) {
                                                                    modalObservation.components[0].valueSystem =
                                                                        'eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment';
                                                                }

                                                                if (! modalObservation.components[0].valueCode) {
                                                                    modalObservation.components[0].valueCode = '';
                                                                }"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'extentCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].valueCode != null && modalObservation.components[0].valueCode !== ''"
                                    @click="modalObservation.components[0].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'extentCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-init="
                                    modalObservation.components[0].codeCode = 'extent_or_magnitude_of_impairment';
                                    modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                    if (! modalObservation.components[0].valueSystem) {
                                        modalObservation.components[0].valueSystem =
                                            'eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment';
                                    }

                                    if (! modalObservation.components[0].valueCode) {
                                        modalObservation.components[0].valueCode = '';
                                    }
                                "
                                x-model="modalObservation.components[0].valueCode"
                                id="extentCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment'] as $key => $extentOrMagnitudeOfImpairment)
                                    <option value="{{ $key }}">{{ $extentOrMagnitudeOfImpairment }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(
                                    $wire.dictionaries['eHealth/ICF/qualifiers/extent_or_magnitude_of_impairment'],
                                ).includes(modalObservation.components[0].valueCode)
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="extentInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[0].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'extentInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].interpretationCode != null && modalObservation.components[0].interpretationCode !== ''"
                                    @click="modalObservation.components[0].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'extentInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[0].interpretationCode"
                                id="extentInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $code)
                                    <option value="{{ $key }}">{{ $code }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[0].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>

                <div class="form-row-modal">
                    <div
                        x-effect="
                            if (! modalObservation.components[1]) {
                                modalObservation.components[1] = {
                                    codeCode: 'nature_of_change_in_body_structure',
                                    codeSystem: 'eHealth/ICF/qualifiers',
                                    valueCode: '',
                                    valueSystem: 'eHealth/ICF/qualifiers/nature_of_change_in_body_structure',
                                    interpretationCode: '',
                                };
                            }
                        "
                    >
                        <label for="natureCode" class="label-modal">
                            {{ __('observations.nature_of_change_in_body_structure') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/nature_of_change_in_body_structure']) }"
                                x-model="modalObservation.components[1].valueCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'natureCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[1].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[1].valueCode != null && modalObservation.components[1].valueCode !== ''"
                                    @click="modalObservation.components[1].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'natureCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[1].valueCode"
                                id="natureCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/nature_of_change_in_body_structure'] as $key => $natureOfChangeInBodyStructure)
                                    <option value="{{ $key }}">{{ $natureOfChangeInBodyStructure }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(
                                    $wire.dictionaries['eHealth/ICF/qualifiers/nature_of_change_in_body_structure'],
                                ).includes(modalObservation.components[1].valueCode)
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="natureInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[1].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'natureInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[1].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[1].interpretationCode != null && modalObservation.components[1].interpretationCode !== ''"
                                    @click="modalObservation.components[1].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'natureInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[1].interpretationCode"
                                id="natureInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $code)
                                    <option value="{{ $key }}">{{ $code }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[1].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>

                <div class="form-row-modal">
                    <div
                        x-effect="
                            if (! modalObservation.components[2]) {
                                modalObservation.components[2] = {
                                    codeCode: 'anatomical_localization',
                                    codeSystem: 'eHealth/ICF/qualifiers',
                                    valueCode: '',
                                    valueSystem: 'eHealth/ICF/qualifiers/anatomical_localization',
                                    interpretationCode: '',
                                };
                            }
                        "
                    >
                        <label for="anatomicalCode" class="label-modal">
                            {{ __('observations.anatomical_localization') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/anatomical_localization']) }"
                                x-model="modalObservation.components[2].valueCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'anatomicalCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[2].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[2].valueCode != null && modalObservation.components[2].valueCode !== ''"
                                    @click="modalObservation.components[2].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'anatomicalCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[2].valueCode"
                                id="anatomicalCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/anatomical_localization'] as $key => $code)
                                    <option value="{{ $key }}">{{ $code }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(
                                    $wire.dictionaries['eHealth/ICF/qualifiers/anatomical_localization'],
                                ).includes(modalObservation.components[2].valueCode)
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="anatomicalInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[2].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'anatomicalInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[2].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[2].interpretationCode != null && modalObservation.components[2].interpretationCode !== ''"
                                    @click="modalObservation.components[2].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'anatomicalInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[2].interpretationCode"
                                id="anatomicalInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $code)
                                    <option value="{{ $key }}">{{ $code }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[2].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>
            </div>
        </template>

        {{-- Активність та Участь (d) --}}
        <template x-if="modalObservation.codeCode.startsWith('d') && modalObservation.codingSystem === 'icf'">
            <div>
                <h3 class="default-p my-10 font-bold">{{ __('observations.components') }}</h3>

                <div class="form-row-modal">
                    <div>
                        <label for="performanceCode" class="label-modal"> {{ __('observations.performance') }} </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/performance']) }"
                                x-model="modalObservation.components[0].valueCode"
                                x-init="
                                                                modalObservation.components[0].codeCode = 'performance';
                                                                modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                                                if (! modalObservation.components[0].valueSystem) {
                                                                    modalObservation.components[0].valueSystem = 'eHealth/ICF/qualifiers/performance';
                                                                }

                                                                if (! modalObservation.components[0].valueCode) {
                                                                    modalObservation.components[0].valueCode = '';
                                                                }"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'performanceCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].valueCode != null && modalObservation.components[0].valueCode !== ''"
                                    @click="modalObservation.components[0].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'performanceCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-init="
                                    modalObservation.components[0].codeCode = 'performance';
                                    modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                    if (! modalObservation.components[0].valueSystem) {
                                        modalObservation.components[0].valueSystem = 'eHealth/ICF/qualifiers/performance';
                                    }

                                    if (! modalObservation.components[0].valueCode) {
                                        modalObservation.components[0].valueCode = '';
                                    }
                                "
                                x-model="modalObservation.components[0].valueCode"
                                id="performanceCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/performance'] as $key => $performance)
                                    <option value="{{ $key }}">{{ $performance }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys($wire.dictionaries['eHealth/ICF/qualifiers/performance']).includes(
                                    modalObservation.components[0].valueCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="performanceInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[0].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'performanceInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].interpretationCode != null && modalObservation.components[0].interpretationCode !== ''"
                                    @click="modalObservation.components[0].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'performanceInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[0].interpretationCode"
                                id="performanceInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $code)
                                    <option value="{{ $key }}">{{ $code }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[0].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>

                <div class="form-row-modal">
                    <div
                        x-effect="
                            if (! modalObservation.components[1]) {
                                modalObservation.components[1] = {
                                    codeCode: 'capacity',
                                    codeSystem: 'eHealth/ICF/qualifiers',
                                    valueCode: '',
                                    valueSystem: 'eHealth/ICF/qualifiers/capacity',
                                    interpretationCode: '',
                                };
                            }
                        "
                    >
                        <label for="capacityCode" class="label-modal"> {{ __('observations.capacity') }} </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/capacity']) }"
                                x-model="modalObservation.components[1].valueCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'capacityCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[1].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[1].valueCode != null && modalObservation.components[1].valueCode !== ''"
                                    @click="modalObservation.components[1].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'capacityCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[1].valueCode"
                                id="capacityCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/capacity'] as $key => $capacity)
                                    <option value="{{ $key }}">{{ $capacity }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys($wire.dictionaries['eHealth/ICF/qualifiers/capacity']).includes(
                                    modalObservation.components[1].valueCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="capacityInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[1].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'capacityInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[1].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[1].interpretationCode != null && modalObservation.components[1].interpretationCode !== ''"
                                    @click="modalObservation.components[1].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'capacityInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[1].interpretationCode"
                                id="capacityInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $code)
                                    <option value="{{ $key }}">{{ $code }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[1].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>
            </div>
        </template>

        {{-- Фактори середовища (e) --}}
        <template x-if="modalObservation.codeCode.startsWith('e') && modalObservation.codingSystem === 'icf'">
            <div>
                <h3 class="default-p my-10 font-bold">{{ __('observations.components') }}</h3>

                <div class="form-row-modal">
                    <div>
                        <label for="barrierCode" class="label-modal">
                            {{ __('observations.barrier_or_facilitator') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/ICF/qualifiers/barrier_or_facilitator']) }"
                                x-model="modalObservation.components[0].valueCode"
                                x-init="
                                                                modalObservation.components[0].codeCode = 'barrier_or_facilitator';
                                                                modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                                                if (! modalObservation.components[0].valueSystem) {
                                                                    modalObservation.components[0].valueSystem =
                                                                        'eHealth/ICF/qualifiers/barrier_or_facilitator';
                                                                }

                                                                if (! modalObservation.components[0].valueCode) {
                                                                    modalObservation.components[0].valueCode = '';
                                                                }"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'barrierCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].valueCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].valueCode != null && modalObservation.components[0].valueCode !== ''"
                                    @click="modalObservation.components[0].valueCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'barrierCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-init="
                                    modalObservation.components[0].codeCode = 'barrier_or_facilitator';
                                    modalObservation.components[0].codeSystem = 'eHealth/ICF/qualifiers';

                                    if (! modalObservation.components[0].valueSystem) {
                                        modalObservation.components[0].valueSystem =
                                            'eHealth/ICF/qualifiers/barrier_or_facilitator';
                                    }

                                    if (! modalObservation.components[0].valueCode) {
                                        modalObservation.components[0].valueCode = '';
                                    }
                                "
                                x-model="modalObservation.components[0].valueCode"
                                id="barrierCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/ICF/qualifiers/barrier_or_facilitator'] as $key => $barrierOrFacilitator)
                                    <option value="{{ $key }}">{{ $barrierOrFacilitator }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(
                                    $wire.dictionaries['eHealth/ICF/qualifiers/barrier_or_facilitator'],
                                ).includes(modalObservation.components[0].valueCode)
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>

                    <div>
                        <label for="barrierInterpretationCode" class="label-modal">
                            {{ __('observations.interpretation') }}
                        </label>

                        @if (($context ?? 'encounter') === 'encounter')
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/observation_interpretations']) }"
                                x-model="modalObservation.components[0].interpretationCode"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'barrierInterpretationCode'"
                                    :aria-labelledby="null"
                                    class="input-modal peer has-clear"
                                    x-text="choices[modalObservation.components[0].interpretationCode] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalObservation.components[0].interpretationCode != null && modalObservation.components[0].interpretationCode !== ''"
                                    @click="modalObservation.components[0].interpretationCode = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'barrierInterpretationCode'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                        @else
                            <select
                                class="input-modal"
                                x-model="modalObservation.components[0].interpretationCode"
                                id="barrierInterpretationCode"
                                type="text"
                                required
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach ($this->dictionaries['eHealth/observation_interpretations'] as $key => $interpretation)
                                    <option value="{{ $key }}">{{ $interpretation }}</option>
                                @endforeach
                            </select>
                        @endif

                        <p
                            class="text-error text-xs"
                            x-show="
                                ! Object.keys(observationInterpretationsDictionary).includes(
                                    modalObservation.components[0].interpretationCode,
                                )
                            "
                        >
                            {{ __('forms.field_empty') }}
                        </p>
                    </div>
                </div>
            </div>
        </template>
    </div>
</fieldset>
