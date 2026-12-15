<div class="relative">
    {{-- This required for table overflow scrolling --}}
    <fieldset
        class="fieldset mb-0! w-full min-w-0 max-w-none! rounded-2xl! shadow-none!"
        x-data="{
            openModal: false,
            searchSource: 'ehealth',
            currentRecordType: '',

            currentEncounterRecords() {
                const cancelled = $wire.cancelledRecords ?? {};

                const normalize = (records, type, codeKey, date, cancelledIds = []) =>
                    (records ?? [])
                        .filter(record =>
                            record.uuid &&
                            record[codeKey] &&
                            record.status !== 'entered_in_error' &&
                            record.verificationStatus !== 'entered_in_error' &&
                            !(type === 'procedure' && record.status === 'not_done') &&
                            !cancelledIds.includes(record.uuid)
                        )
                        .map(record => ({
                            uuid: record.uuid,
                            type,
                            code: record[codeKey],
                            ehealthInsertedAt: date(record) || $wire.form.encounter.periodDate || '',
                            description: $wire.dictionaries[record.codeSystem]?.[record[codeKey]] || ''
                        }));

                return [
                    ...normalize(
                        $wire.conditionForm.conditions,
                        'condition',
                        'codeCode',
                        record => record.assertedDate || record.onsetDate
                    ),
                    ...normalize(
                        $wire.observationForm.observations,
                        'observation',
                        'codeCode',
                        record => record.issuedDate,
                        cancelled.observations
                    ),
                    ...normalize(
                        $wire.diagnosticReportForm.diagnosticReports,
                        'diagnostic_report',
                        'codeValue',
                        record => record.issuedDate,
                        cancelled.diagnosticReports
                    ),
                    ...normalize(
                        $wire.procedureForm.procedures,
                        'procedure',
                        'codeValue',
                        record => record.performedDate || record.performedPeriodStartDate,
                        cancelled.procedures
                    )
                ].filter(record => !this.currentRecordType || record.type === this.currentRecordType);
            },

            referenceTypeLabel(type) {
                const labels = @js([
                    'condition' => __('conditions.condition_or_diagnosis'),
                    'observation' => __('observations.label'),
                    'diagnostic_report' => __('diagnostic-reports.label'),
                    'procedure' => __('procedures.label'),
                    'encounter' => __('encounters.label'),
                    'episode' => __('episodes.label'),
                    'episode_of_care' => __('episodes.label'),
                ]);

                return labels[type] || '—';
            },

            isSupportingInfoAdded(recordId) {
                return modalDeviceDispense.supportingInfo.some((supporting) => supporting.uuid === recordId);
            },

            addSupportingInfo(record) {
                if (this.isSupportingInfoAdded(record.uuid)) {
                    return;
                }

                modalDeviceDispense.supportingInfo = modalDeviceDispense.supportingInfo.concat(record);
            },
        }"
        @device-dispense-supporting-info-selected.window="addSupportingInfo($event.detail.record)"
    >
        <legend class="legend">
            <h2>{{ __('device-dispenses.supporting_medical_data') }}</h2>
        </legend>

        <div class="table-scroll block! overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
            <table class="table-input my-0! w-full">
                <thead class="thead-input">
                    <tr>
                        <th scope="col" class="th-input">
                            {{ __('forms.date') }}
                        </th>
                        <th scope="col" class="th-input">
                            {{ __('forms.type') }}
                        </th>
                        <th scope="col" class="th-input">
                            {{ __('device-dispenses.medical_record') }}
                        </th>

                        @unless ($isReadonly ?? false)
                            <th scope="col" class="th-input text-center">
                                {{ __('forms.action') }}
                            </th>
                        @endunless
                    </tr>
                </thead>

                <tbody>
                    <template
                        x-for="(supporting, index) in modalDeviceDispense.supportingInfo"
                        :key="supporting.type + '-' + supporting.uuid"
                    >
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <td
                                class="td-input whitespace-nowrap"
                                x-text="supporting.ehealthInsertedAt || '—'"
                            ></td>

                            <td
                                class="td-input"
                                x-text="referenceTypeLabel(supporting.type)"
                            ></td>

                            <td
                                class="td-input"
                                x-text="
                                    (() => {
                                        const dictName =
                                            $wire.dictionaries['eHealth/LOINC/observation_codes']?.[supporting.code] ||
                                            $wire.dictionaries['eHealth/ICF/classifiers']?.[supporting.code] ||
                                            $wire.dictionaries['eHealth/ICPC2/condition_codes']?.[supporting.code] ||
                                            supporting.description;

                                        if (dictName) {
                                            return `${supporting.code} - ${dictName}`;
                                        }

                                        const service = Object.values($store['custom/services'] ?? {}).find(
                                            (s) => s.id === supporting.code
                                        );

                                        return service
                                            ? `${service.code} / ${service.name}`
                                            : supporting.code || '—';
                                    })()
                                "
                            ></td>

                            @unless ($isReadonly ?? false)
                                <td class="td-input text-center">
                                    <button
                                        type="button"
                                        @click="modalDeviceDispense.supportingInfo.splice(index, 1)"
                                        class="cursor-pointer p-1 text-gray-400 transition-colors hover:text-red-500 dark:text-gray-500 dark:hover:text-red-400"
                                        aria-label="{{ __('forms.delete') }}"
                                        title="{{ __('forms.delete') }}"
                                    >
                                        @icon('delete', 'w-5 h-5')
                                    </button>
                                </td>
                            @endunless
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        @unless ($isReadonly ?? false)
            <div>
                {{-- Button to trigger the modal --}}
                <button
                    type="button"
                    @click.prevent="openModal = true"
                    class="item-add mt-6"
                >
                    {{ __('device-dispenses.add_medical_records') }}
                </button>

                {{-- Modal --}}
                <template x-teleport="body">
                    {{-- This moves the modal at the end of the body tag --}}
                    <div
                        x-show="openModal"
                        x-cloak
                        @keydown.escape.prevent.stop="openModal = false"
                        role="dialog"
                        aria-modal="true"
                        x-id="['modal-title']"
                        :aria-labelledby="$id('modal-title')"
                        class="modal"
                    >
                        {{-- Overlay --}}
                        <div x-show="openModal" x-transition.opacity class="fixed inset-0 bg-black/25"></div>

                        {{-- Panel --}}
                        <div
                            x-show="openModal"
                            x-transition
                            @click="openModal = false"
                            class="relative flex min-h-screen items-center justify-center p-4"
                        >
                            <div
                                @click.stop
                                x-trap.noscroll.inert="openModal"
                                class="modal-content h-fit w-full lg:max-w-4xl"
                            >
                                {{-- Title --}}
                                <h3 class="modal-header" :id="$id('modal-title')">{{ __('forms.add') }}</h3>

                                {{-- Content --}}
                                <fieldset class="fieldset mb-6! max-w-none! shadow-none!">
                                    <legend class="legend">
                                        {{ __('encounters.search_medical_records') }}
                                    </legend>

                                    <div class="flex flex-wrap items-center gap-6">
                                        <label class="flex cursor-pointer items-center gap-2">
                                            <input
                                                type="radio"
                                                name="device-dispense-search-source"
                                                value="current"
                                                x-model="searchSource"
                                                class="default-radio"
                                            />

                                            <span>{{ __('device-dispenses.current_encounter') }}</span>
                                        </label>

                                        <label class="flex cursor-pointer items-center gap-2">
                                            <input
                                                type="radio"
                                                name="device-dispense-search-source"
                                                value="ehealth"
                                                x-model="searchSource"
                                                class="default-radio"
                                            />

                                            <span>{{ __('device-dispenses.search_in_ehealth') }}</span>
                                        </label>
                                    </div>
                                </fieldset>

                                <div x-show="searchSource === 'ehealth'" x-cloak>
                                    <livewire:encounter-package.supporting-info-search
                                        :patient-uuid="$patientUuid"
                                        selection-event="device-dispense-supporting-info-selected"
                                        is-added-check="isSupportingInfoAdded"
                                        :record-types="['condition', 'observation', 'diagnosticReport', 'procedure', 'encounter', 'episodes']"
                                        :episodes="$episodes"
                                        :with-episode-filter="true"
                                        :key="'device-dispense-supporting-info-search'"
                                    />
                                </div>

                                <div x-show="searchSource === 'current'" x-cloak>
                                    <div class="mt-2 mb-4 flex items-center gap-1.5 pl-1 font-bold">
                                        @icon('search-outline', 'w-5 h-5')
                                        <span>{{ __('forms.search') }}</span>
                                    </div>

                                    <div class="form-row-2 mb-6">
                                        <div class="form-group group">
                                            <select
                                                id="device-dispense-current-record-type"
                                                x-model="currentRecordType"
                                                class="input-select peer"
                                            >
                                                <option value="">{{ __('forms.all') }}</option>
                                                <option value="condition">
                                                    {{ __('conditions.condition_or_diagnosis') }}
                                                </option>
                                                <option value="observation">
                                                    {{ __('observations.label') }}
                                                </option>
                                                <option value="diagnostic_report">
                                                    {{ __('diagnostic-reports.label') }}
                                                </option>
                                                <option value="procedure">
                                                    {{ __('procedures.label') }}
                                                </option>
                                            </select>

                                            <label
                                                for="device-dispense-current-record-type"
                                                class="label"
                                            >
                                                {{ __('forms.type') }}
                                            </label>
                                        </div>
                                    </div>

                                    <div class="table-scroll">
                                        <table class="table-input w-full">
                                            <thead class="thead-input">
                                                <tr>
                                                    <th class="th-input">{{ __('forms.date') }}</th>
                                                    <th class="th-input">{{ __('forms.type') }}</th>
                                                    <th class="th-input">
                                                        {{ __('device-dispenses.medical_record') }}
                                                    </th>
                                                    <th class="th-input text-center">
                                                        {{ __('forms.action') }}
                                                    </th>
                                                </tr>
                                            </thead>

                                            <tbody>
                                                <template
                                                    x-for="record in currentEncounterRecords()"
                                                    :key="record.type + '-' + record.uuid"
                                                >
                                                    <tr class="border-b border-gray-200 dark:border-gray-700">
                                                        <td
                                                            class="td-input whitespace-nowrap"
                                                            x-text="record.ehealthInsertedAt || '—'"
                                                        ></td>

                                                        <td
                                                            class="td-input"
                                                            x-text="referenceTypeLabel(record.type)"
                                                        ></td>

                                                        <td
                                                            class="td-input"
                                                            x-text="record.description
                                                                ? `${record.code} - ${record.description}`
                                                                : supportingInfoName(record)"
                                                        ></td>

                                                        <td class="td-input text-center">
                                                            <template x-if="!isSupportingInfoAdded(record.uuid)">
                                                                <button
                                                                    type="button"
                                                                    @click="addSupportingInfo(record)"
                                                                    class="inline-flex cursor-pointer items-center justify-center hover:text-blue-600 dark:hover:text-blue-400"
                                                                >
                                                                    @icon('plus', 'w-5 h-5')
                                                                </button>
                                                            </template>

                                                            <template x-if="isSupportingInfoAdded(record.uuid)">
                                                                <span class="inline-flex items-center text-green-600 dark:text-green-400">
                                                                    @icon('check-circle', 'w-5 h-5')
                                                                    {{ __('medical-events.added') }}
                                                                </span>
                                                            </template>
                                                        </td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>

                                    <div
                                        x-show="currentEncounterRecords().length === 0"
                                        class="py-8 text-center text-gray-500 dark:text-gray-400"
                                    >
                                        {{ __('forms.nothing_found') }}
                                    </div>
                                </div>

                                <div class="mt-6 flex justify-between space-x-2">
                                    <button type="button" @click="openModal = false" class="button-minor cursor-pointer">
                                        {{ __('forms.close') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        @endunless
    </fieldset>
</div>
