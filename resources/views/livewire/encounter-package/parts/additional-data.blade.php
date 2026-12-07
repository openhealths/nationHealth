<div
    class="space-y-6 p-5"
    data-condition-label="{{ __('conditions.condition_or_diagnosis') }}"
    data-observation-label="{{ __('observations.medical_label') }}"
    data-diagnostic-report-label="{{ __('diagnostic-reports.label') }}"
    x-data="{
        showReferencesDrawer: false,
        selectedReferences: $wire.entangle('form.encounter.supportingInfo'),

        init() {
            this.$wire.form.encounter.divisionId ??= '';
            this.selectedReferences = (this.selectedReferences ?? [])
                .filter((reference) => reference?.uuid && reference?.type)
                .map((reference) => ({
                    ...reference,
                    typeLabel: reference.typeLabel || this.referenceTypeLabel(reference.type),
                    name: reference.name || this.referenceName(reference.code),
                }));
        },

        openReferencesDrawer() {
            this.showReferencesDrawer = true;
        },

        isReferenceAdded(recordId) {
            return this.selectedReferences.some((reference) => reference.uuid === recordId);
        },

        referenceTypeLabel(type) {
            const labels = {
                condition: this.$root.dataset.conditionLabel,
                observation: this.$root.dataset.observationLabel,
                diagnostic_report: this.$root.dataset.diagnosticReportLabel,
            };

            return labels[type] || type;
        },

        referenceName(code, description = '') {
            const dictionaries = $wire.dictionaries;

            return (
                dictionaries['eHealth/ICPC2/condition_codes']?.[code] ||
                dictionaries['eHealth/ICD10_AM/condition_codes']?.[code] ||
                dictionaries['eHealth/LOINC/observation_codes']?.[code] ||
                dictionaries['eHealth/custom/observation_codes']?.[code] ||
                dictionaries['eHealth/ICF/classifiers']?.[code] ||
                description ||
                ''
            );
        },

        addReference(record) {
            if (! this.isReferenceAdded(record.uuid)) {
                this.selectedReferences = [
                    ...this.selectedReferences,
                    {
                        uuid: record.uuid,
                        type: record.type,
                        typeLabel: this.referenceTypeLabel(record.type),
                        code: record.code,
                        name: this.referenceName(record.code, record.description),
                        date: record.ehealthInsertedAt,
                    },
                ];
            }

            this.showReferencesDrawer = false;
        },

        cancelSelection() {
            this.showReferencesDrawer = false;
        },

        removeReference(uuid, type) {
            this.selectedReferences = this.selectedReferences.filter(
                (reference) => ! (reference.uuid === uuid && reference.type === type),
            );
        },
    }"
    @encounter-supporting-info-selected.window="addReference($event.detail.record)"
>
    <div class="grid grid-cols-1 gap-6 md:grid-cols-3">
        <div class="form-group group">
            <x-forms.date
                wire:model="form.encounter.periodDate"
                datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                datepicker-autoselect-today
                name="date"
                id="date"
                required
                :label="__('encounters.period_date')"
                error="form.encounter.periodDate"
            />
        </div>

        <div class="form-group group">
            <x-forms.time
                wire:model="form.encounter.periodStart"
                name="periodStart"
                id="periodStart"
                required
                :label="__('encounters.period_start')"
                error="form.encounter.periodStart"
            />
        </div>

        <div class="form-group group">
            <x-forms.time
                wire:model="form.encounter.periodEnd"
                name="periodEnd"
                id="periodEnd"
                required
                :label="__('encounters.period_end')"
                error="form.encounter.periodEnd"
            />
        </div>
    </div>

    <div
        x-data="{
            isPerformerAllowed(index) {
                const classCode = $wire.form.encounter.classCode;
                const typeCode = $wire.form.encounter.typeCode;
                const employee = $wire.performerEmployees[index];

                return (
                    (! classCode || employee.encounterClasses.includes(classCode)) &&
                    (! typeCode || employee.encounterTypes.includes(typeCode))
                );
            },

            syncPerformerParticipant() {
                const performer = $wire.performerEmployees.find(
                    (employee) => employee.uuid === $wire.form.encounter.performerId,
                );

                syncLocalEncounterParticipants('performer', performer ? [performer] : []);
            },
        }"
        x-init="syncPerformerParticipant()"
        x-effect="
            const selectedIndex = $wire.performerEmployees.findIndex(
                (employee) => employee.uuid === $wire.form.encounter.performerId,
            );

            if (selectedIndex !== -1 && ! isPerformerAllowed(selectedIndex)) {
                $wire.set('form.encounter.performerId', '', false);
                syncPerformerParticipant();
            }
        "
    >
        <div class="form-group group">
            <div
                x-listbox
                x-data="{
                    optionsMounted: false,
                    get choices() { return (Object.fromEntries($wire.performerEmployees.flatMap((employee, at) => isPerformerAllowed(at) ? [[employee.uuid, employee.name + ' (' + ($wire.dictionaries.POSITION[employee.position] ?? employee.position) + ')']] : []))) ?? {}; },

                    get choice() {
                        return $wire.form.encounter.performerId;
                    },

                    set choice(value) {
                        if (value === $wire.form.encounter.performerId) return;
                        $wire.form.encounter.performerId = value;
                        $nextTick(() => {
                            syncPerformerParticipant()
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
                    :id="'encounterPerformer'"
                    :aria-labelledby="null"
                    :aria-invalid="@js($errors->has('form.encounter.performerId'))"
                    class="input-select peer has-clear @error('form.encounter.performerId') input-error @enderror"
                    x-text="choices[$wire.form.encounter.performerId] ?? @js(__('forms.select'))"
                ></button>
                <button
                    type="button"
                    x-cloak
                    x-show="$wire.form.encounter.performerId != null && $wire.form.encounter.performerId !== ''"
                    @click="choice = ''; $el.previousElementSibling.focus()"
                    aria-label="{{ __('forms.clear_selection') }}"
                    class="dropdown-clear"
                >
                    @icon('close', 'size-4')
                </button>
                <ul x-listbox:options x-cloak :aria-labelledby="'encounterPerformer'" data-package-choice x-required-choice="true" class="dropdown-panel">
                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                        {{ __('forms.select') }}
                    </li>
                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                    </template>
                </ul>
            </div>
            <label for="encounterPerformer" class="label required"> {{ __('medical-events.performer') }} </label>

            @error('form.encounter.performerId')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <x-forms.listbox
        :options="array_column($divisions, 'name', 'uuid')"
        bind="form.encounter.divisionId"
        :label="__('forms.division_name')"
        :is-clearable="true"
        :placeholder="__('forms.select') . ' ' . mb_strtolower(__('forms.division_name'))"
    />

    <div class="form-group group">
        <select
            wire:model="form.encounter.priorityCode"
            id="priority"
            class="input-select peer @error('form.encounter.priorityCode') input-error @enderror"
        >
            <option value="" selected>{{ __('forms.select') }} {{ mb_strtolower(__('encounters.priority')) }}</option>
            @foreach ($this->dictionaries['eHealth/encounter_priority'] as $key => $encounterPriority)
                <option value="{{ $key }}">{{ $encounterPriority }}</option>
            @endforeach
        </select>
        <label for="priority" class="label"> {{ __('encounters.priority') }} </label>
        @error('form.encounter.priorityCode')
            <p class="text-error">{{ $message }}</p>
        @enderror
    </div>

    <div class="space-y-2">
        <label for="encounterPrescriptions" class="ml-1 text-[13px] font-medium text-gray-500 dark:text-gray-400">
            {{ __('encounters.assignments') }}
        </label>
        <textarea
            wire:model="form.encounter.prescriptions"
            id="encounterPrescriptions"
            class="w-full min-h-30 p-4 text-[15px] text-gray-900 dark:text-white bg-gray-50/50 dark:bg-gray-800/50 border border-gray-200 dark:border-gray-700 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition-all outline-none resize-none @error('form.encounter.prescriptions') input-error @enderror"
            placeholder="{{ __('encounters.write_assignments_here') }}"
        ></textarea>
    </div>

    <div
        x-data="{
            services: $wire.entangle('form.encounter.actionReferences'),
            serviceOptions: [],
            serviceSearches: [],
            serviceDropdowns: [],
            serviceFilteredOptions: [],
            openServiceCatalog: false,
            selectedServiceIndex: null,

            init() {
                this.serviceOptions = Object.entries($store['custom/services'] ?? {})
                    .map(([key, service]) => ({
                        id: String(typeof service === 'object' ? (service.id ?? key) : key),
                        code: String(typeof service === 'object' ? (service.code ?? '') : ''),
                        name: String(typeof service === 'object' ? (service.name ?? '') : service),
                        category: String(typeof service === 'object' ? (service.category ?? '') : ''),
                        searchText: (
                            String(typeof service === 'object' ? (service.name ?? '') : service) +
                            ' ' +
                            String(typeof service === 'object' ? (service.code ?? '') : '')
                        ).toLowerCase(),
                    }))
                    .filter((service) => service.id && service.category);

                this.services = Array.isArray(this.services) && this.services.length ? this.services : [{ uuid: '' }];
                this.coAuthors = Array.isArray(this.coAuthors) ? this.coAuthors : [];

                this.serviceSearches = this.services.map((service) => {
                    if (! service.uuid) {
                        return '';
                    }
                    const option = this.serviceOptions.find((opt) => opt.id === service.uuid);
                    return option ? this.serviceLabel(option) : '';
                });
                this.serviceDropdowns = this.services.map(() => false);
                this.serviceFilteredOptions = this.services.map(() => []);
            },

            addService() {
                this.services = [...(Array.isArray(this.services) ? this.services : []), { uuid: '' }];
                this.serviceSearches = [...this.serviceSearches, ''];
                this.serviceDropdowns = [...this.serviceDropdowns, false];
                this.serviceFilteredOptions = [...this.serviceFilteredOptions, []];
            },

            removeService(index) {
                this.services = this.services.filter((_, rowIndex) => rowIndex !== index);
                this.serviceSearches = this.serviceSearches.filter((_, rowIndex) => rowIndex !== index);
                this.serviceDropdowns = this.serviceDropdowns.filter((_, rowIndex) => rowIndex !== index);
                this.serviceFilteredOptions = this.serviceFilteredOptions.filter((_, rowIndex) => rowIndex !== index);

                if (! this.services.length) {
                    this.services = [{ uuid: '' }];
                    this.serviceSearches = [''];
                    this.serviceDropdowns = [false];
                    this.serviceFilteredOptions = [[]];
                }
            },

            serviceLabel(service) {
                return [service.code, service.name].filter(Boolean).join(' / ');
            },

            areServicesProhibited() {
                return $wire.form.encounter.classCode === 'PHC' || $wire.form.encounter.typeCode === 'concilium';
            },

            updateFilteredOptions(index) {
                const query = String(this.serviceSearches[index] ?? '')
                    .toLowerCase()
                    .trim();
                const MAX = 200;
                const results = [];
                const onlyCounselling = $wire.form.encounter.classCode === 'AMB';

                if (query) {
                    for (const service of this.serviceOptions) {
                        if (results.length >= MAX) break;
                        if (onlyCounselling && service.category !== 'counselling') continue;
                        if (service.searchText.includes(query)) {
                            results.push(service);
                        }
                    }
                }

                const updated = [...this.serviceFilteredOptions];
                updated[index] = results;
                this.serviceFilteredOptions = updated;
            },

            selectService(index, service) {
                this.services[index] = { uuid: service.id };
                this.serviceSearches[index] = this.serviceLabel(service);
                this.serviceDropdowns[index] = false;
            },

            openServiceDictionary(index) {
                this.selectedServiceIndex = index;
                this.openServiceCatalog = true;
            },

            selectServiceFromCatalog(service) {
                if (this.selectedServiceIndex === null) {
                    return;
                }

                this.selectService(this.selectedServiceIndex, service);
                this.openServiceCatalog = false;
                this.selectedServiceIndex = null;
            },

            clearService(index) {
                this.services[index] = { uuid: '' };
                this.serviceSearches[index] = '';
                this.serviceDropdowns[index] = true;
                this.updateFilteredOptions(index);
            },

            isCoAuthorAlreadySelected(employeeUuid, currentIndex) {
                if (! employeeUuid) {
                    return false;
                }

                return (Array.isArray(this.coAuthors) ? this.coAuthors : []).some(
                    (coAuthor, index) =>
                        index !== currentIndex && coAuthor?.uuid && String(coAuthor.uuid) === String(employeeUuid),
                );
            },

            validateCoAuthorSelection(index) {
                const selectedUuid = this.coAuthors[index]?.uuid;

                if (selectedUuid && this.isCoAuthorAlreadySelected(selectedUuid, index)) {
                    this.coAuthors[index].uuid = '';
                }
            },

            addCoAuthor() {
                this.coAuthors = [
                    ...(Array.isArray(this.coAuthors) ? this.coAuthors : []),
                    {
                        uuid: '',
                        name: '',
                        locked: false,
                        manual: true,
                        sources: [],
                    },
                ];
            },

            removeCoAuthor(index) {
                if (this.coAuthors[index]?.locked) {
                    return;
                }

                this.coAuthors = this.coAuthors.filter((_, rowIndex) => rowIndex !== index);
            },
        }"
        @encounter-service-selected.window="selectServiceFromCatalog($event.detail.service)"
        class="space-y-6"
    >
        <div
            class="space-y-3"
            x-show="! areServicesProhibited()"
            x-effect="
                if (areServicesProhibited() && services.some((service) => service.uuid)) {
                    services = [{ uuid: '' }];
                    serviceSearches = [''];
                    serviceDropdowns = [false];
                    serviceFilteredOptions = [[]];
                }
            "
        >
            <template x-for="(service, index) in services" :key="index">
                <div class="relative pr-10" :class="{ 'z-30': serviceDropdowns[index] }">
                    <div class="flex items-center gap-6">
                        <div class="form-group group relative flex-1" @click.away="serviceDropdowns[index] = false">
                            <input
                                type="text"
                                class="input peer @error('form.encounter.actionReferences.0') input-error @enderror"
                                :id="'service_' + index"
                                x-model="serviceSearches[index]"
                                @input.debounce.150ms="
                                    services[index] = { uuid: '' };
                                    serviceDropdowns[index] = true;
                                    updateFilteredOptions(index);
                                "
                                placeholder=" "
                                autocomplete="off"
                            />
                            <label :for="'service_' + index" class="label">{{ __('encounters.services') }}</label>

                            <div
                                x-show="serviceDropdowns[index]"
                                x-cloak
                                class="absolute z-50 mt-1 max-h-60 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg dark:border-gray-700 dark:bg-gray-800"
                            >
                                <template x-if="! serviceSearches[index]">
                                    <div class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                                        {{ __('forms.type_to_search') }}
                                    </div>
                                </template>

                                <template x-if="serviceSearches[index] && (serviceFilteredOptions[index] || []).length === 0">
                                    <div class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                                        {{ __('forms.nothing_found') }}
                                    </div>
                                </template>

                                <template
                                    x-for="serviceOption in (serviceFilteredOptions[index] || [])"
                                    :key="serviceOption.id"
                                >
                                    <button
                                        type="button"
                                        class="block w-full cursor-pointer px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700"
                                        @click="selectService(index, serviceOption)"
                                    >
                                        <span x-text="serviceLabel(serviceOption)"></span>
                                    </button>
                                </template>
                            </div>
                        </div>

                        <button
                            type="button"
                            @click.prevent="openServiceDictionary(index)"
                            class="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300"
                        >
                            <svg class="h-5 w-5 shrink-0" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                <path
                                    d="M8 4.667C8 3.96 7.719 3.281 7.219 2.781 6.719 2.281 6.041 2 5.333 2H1.333V12H6c.53 0 1.039.21 1.414.586.375.375.586.884.586 1.414M8 4.667V14m0-9.333c0-.707.281-1.386.781-1.886.5-.5 1.179-.781 1.886-.781h4V12h-4.667c-.53 0-1.039.21-1.414.586-.375.375-.586.884-.586 1.414"
                                    stroke="currentColor"
                                    stroke-width="1.2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                />
                            </svg>

                            <span>{{ __('dictionaries.service_catalog.choose_from_catalog') }}</span>
                        </button>
                    </div>

                    <button
                        type="button"
                        x-show="index > 0"
                        x-cloak
                        @click="removeService(index)"
                        class="absolute top-3 right-0 cursor-pointer text-gray-400 transition-colors hover:text-red-500 dark:text-gray-500 dark:hover:text-red-400"
                    >
                        @icon('delete', 'w-6 h-6')
                    </button>
                </div>
            </template>

            <button
                type="button"
                @click="addService()"
                class="ml-1 flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 transition-colors hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
            >
                @icon('plus', 'w-4 h-4')
                <span>{{ __('encounters.add_service') }}</span>
            </button>
            @error('form.encounter.actionReferences.0')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        @unless ($isReadonly)
            <x-dialog-drawer
                x-model="openServiceCatalog"
                onCloseClick="openServiceCatalog = false"
                maxWidth="4/5"
                overlayWidth="100%"
                zIndex="50"
            >
                <livewire:dictionary.service-catalog
                    lazy
                    :legal-entity="legalEntity()"
                    :selection-mode="true"
                    selection-event="encounter-service-selected"
                    :allowed-categories="$this->form->encounter['classCode'] === 'AMB' ? ['counselling'] : []"
                    :key="'encounter-service-catalog'"
                />

                <div class="mt-8">
                    <button type="button" @click="openServiceCatalog = false" class="button-minor">
                        {{ __('forms.cancel') }}
                    </button>
                </div>
            </x-dialog-drawer>
        @endunless

        <div class="space-y-3">
            <template x-for="(coAuthor, index) in coAuthors" :key="`${coAuthor.uuid || 'manual'}-${index}`">
                <div class="relative pr-10">
                    <template x-if="coAuthor.locked || {{ $isReadonly ? 'true' : 'false' }}">
                        <div class="form-group group">
                            <input
                                type="text"
                                class="input peer"
                                :id="'coAuthor_' + index"
                                :value="participantName(coAuthor)"
                                disabled
                                placeholder=" "
                            />
                            <label :for="'coAuthor_' + index" class="label" x-text="participantLabel(coAuthor)"></label>
                        </div>
                    </template>

                    <template x-if="! coAuthor.locked && ! {{ $isReadonly ? 'true' : 'false' }}">
                        <div class="form-group group">
                            <div
                                x-listbox
                                x-data="{
                                    optionsMounted: false,
                                    choices: @js(array_column($this->employees, 'name', 'uuid')),

                                    get choice() {
                                        return coAuthors[index].uuid;
                                    },

                                    set choice(value) {
                                        if (value === coAuthors[index].uuid) return;
                                        coAuthors[index].uuid = value;
                                        $nextTick(() => {
                                            validateCoAuthorSelection(index)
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
                                    :id="'coAuthor_' + index"
                                    :aria-labelledby="null"
                                    :aria-invalid="@js($errors->has('form.encounter.participant.0'))"
                                    class="input-select peer has-clear @error('form.encounter.participant.0') input-error @enderror"
                                    x-text="choices[coAuthors[index].uuid] ?? @js(__('encounters.find_doctor'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="coAuthors[index].uuid != null && coAuthors[index].uuid !== ''"
                                    @click="choice = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'coAuthor_' + index" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('encounters.find_doctor') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="JSON.stringify([key, isCoAuthorAlreadySelected(key, index)])">
                                        <li
                                            x-listbox:option
                                            :value="key"
                                            :disabled="isCoAuthorAlreadySelected(key, index)"
                                            :aria-disabled="isCoAuthorAlreadySelected(key, index)"
                                            :class="{ active: $listboxOption.isActive }"
                                            x-text="text"
                                        ></li>
                                    </template>
                                </ul>
                            </div>

                            <label :for="'coAuthor_' + index" class="label"> {{ __('encounters.coauthor') }} </label>
                        </div>
                    </template>

                    <button
                        type="button"
                        x-show="! coAuthor.locked && ! {{ $isReadonly ? 'true' : 'false' }}"
                        x-cloak
                        @click="removeCoAuthor(index)"
                        class="absolute top-3 right-0 cursor-pointer text-gray-400 transition-colors hover:text-red-500 dark:text-gray-500 dark:hover:text-red-400"
                    >
                        @icon('delete', 'w-6 h-6')
                    </button>
                </div>
            </template>

            @unless ($isReadonly)
                <button
                    type="button"
                    @click="addCoAuthor()"
                    class="ml-1 flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 transition-colors hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
                >
                    @icon('plus', 'w-4 h-4')
                    <span>{{ __('encounters.add_coauthor') }}</span>
                </button>
            @endunless
            @error('form.encounter.participant.0')
                <p class="text-error">{{ $message }}</p>
            @enderror
            @error('form.encounter.participant')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="space-y-4 border-t border-gray-100 pt-4 dark:border-gray-700">
        <h3 class="text-[15px] font-bold text-gray-900 dark:text-white">
            {{ __('encounters.search_medical_records') }}
        </h3>

        <div x-show="selectedReferences.length > 0" x-cloak class="my-3 overflow-x-auto">
            <table class="table-input w-inherit">
                <thead class="thead-input">
                    <tr>
                        <th scope="col" class="th-input w-[15%] uppercase">{{ mb_strtoupper(__('forms.date')) }}</th>
                        <th scope="col" class="th-input w-[75%] uppercase">{{ mb_strtoupper(__('forms.name')) }}</th>
                        <th scope="col" class="th-input w-[10%] pr-8 text-right uppercase">
                            {{ mb_strtoupper(__('forms.actions')) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="ref in selectedReferences" :key="ref.type + '-' + ref.uuid">
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <td
                                class="td-input text-[14px] text-gray-900 dark:text-gray-300"
                                x-text="ref.date || '—'"
                            ></td>
                            <td
                                class="td-input text-[14px] text-gray-900 dark:text-white"
                                x-text="
                                    (() => {
                                        const dictName =
                                            $wire.dictionaries['eHealth/LOINC/observation_codes'][ref.code] ||
                                            $wire.dictionaries['eHealth/ICF/classifiers'][ref.code] ||
                                            $wire.dictionaries['eHealth/ICPC2/condition_codes'][ref.code];

                                        const codeName = dictName
                                            ? `${ref.code} - ${dictName}`
                                            : (() => {
                                                  const serviceOption = Object.values($store['custom/services']).find(
                                                      (serviceOption) => serviceOption.id === ref.code,
                                                  );
                                                  return serviceOption
                                                      ? `${serviceOption.code} / ${serviceOption.name}`
                                                      : ref.name || ref.code || '—';
                                              })();

                                        return [ref.typeLabel, codeName].filter(Boolean).join(' ');
                                    })()
                                "
                            ></td>
                            <td class="td-input pr-8 text-right">
                                <button
                                    type="button"
                                    @click="removeReference(ref.uuid, ref.type)"
                                    class="cursor-pointer p-1 text-gray-400 transition-colors hover:text-red-500 dark:text-gray-500 dark:hover:text-red-400"
                                >
                                    @icon('delete', 'w-5 h-5')
                                </button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <button
            type="button"
            @click="openReferencesDrawer()"
            class="block flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 transition-colors hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
        >
            @icon('plus', 'w-4 h-4')
            <span>{{ __('encounters.add_observations_reports_conditions') }}</span>
        </button>

        @error('form.encounter.supportingInfo.0.uuid')
            <p class="text-error">{{ $message }}</p>
        @enderror
        @error('form.encounter.supportingInfo.0.type')
            <p class="text-error">{{ $message }}</p>
        @enderror
    </div>

    @include('livewire.encounter-package.parts.references-drawer')
</div>
