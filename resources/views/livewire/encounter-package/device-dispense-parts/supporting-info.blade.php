<div class="relative">
    {{-- This required for table overflow scrolling --}}
    <fieldset
        class="fieldset mb-0! w-full min-w-0 max-w-none! rounded-2xl! shadow-none!"
        x-data="{
            openModal: false,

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
                                <livewire:encounter-package.supporting-info-search
                                    :patient-uuid="$patientUuid"
                                    selection-event="device-dispense-supporting-info-selected"
                                    is-added-check="isSupportingInfoAdded"
                                    :record-types="['condition', 'observation', 'diagnosticReport', 'procedure', 'encounter', 'episodes']"
                                    :episodes="$episodes"
                                    :with-episode-filter="true"
                                    :key="'device-dispense-supporting-info-search'"
                                />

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
