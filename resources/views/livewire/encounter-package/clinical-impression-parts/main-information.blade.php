<fieldset class="fieldset">
    <legend class="legend">{{ __('forms.main_information') }}</legend>

    <div class="form-row-modal">
        <div class="form-group group">
            <label for="clinicalImpressionAssessorEmployee" class="sr-only">
                {{ __('medical-events.performer_employee') }}
            </label>
            <x-forms.listbox :is-clearable="true">
                <select
                    x-model="modalClinicalImpression.assessorEmployeeId"
                    id="clinicalImpressionAssessorEmployee"
                    class="input-select peer"
                    required
                >
                    <option value="" selected>
                        {{ __('forms.select') }} {{ mb_strtolower(__('medical-events.performer_employee')) }} *
                    </option>
                    @foreach ($assessorEmployees as $employee)
                        <option value="{{ $employee['uuid'] }}">
                            {{ $employee['name'] }} — {{ $this->dictionaries['POSITION'][$employee['position']] ?? $employee['position'] }}
                        </option>
                    @endforeach
                </select>
            </x-forms.listbox>
        </div>
    </div>

    {{-- Code --}}
    <div class="form-row-modal" x-data="{ openModal: false }">
        <div class="form-group group">
            <label for="code" class="sr-only">{{ __('clinical-impressions.code') }}</label>
            <x-forms.listbox :is-clearable="true">
                <select x-model="modalClinicalImpression.codeCode" id="code" class="input-select peer" type="text" required>
                    <option value="" selected>
                        {{ __('forms.select') }} {{ mb_strtolower(__('clinical-impressions.code')) }} *
                    </option>
                    @foreach ($this->dictionaries['eHealth/clinical_impression_patient_categories'] as $key => $clinicalImpressionPatientCategory)
                        <option value="{{ $key }}">{{ $clinicalImpressionPatientCategory }}</option>
                    @endforeach
                </select>
            </x-forms.listbox>
        </div>

        {{-- Rule engine rules --}}
        <div class="form-group group">
            <div class="flex items-start pt-[10px]">
                <a
                    @click.prevent="
                        if (modalClinicalImpression.codeCode) {
                            await $wire.loadClinicalImpressionRuleDetails();
                            openModal = true;
                        }
                    "
                    class="rule-engine-rules default-p"
                >
                    {{ __('clinical-impressions.set_of_rule_engines') }}
                </a>
            </div>
        </div>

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
                {{-- This associates the modal with unique ID --}}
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
                    <div @click.stop x-trap.noscroll.inert="openModal" class="modal-content h-fit w-full lg:max-w-5xl">
                        {{-- Title --}}
                        <h3 class="modal-header" :id="$id('modal-title')">
                            {{ __('clinical-impressions.set_of_rule_engines') }}
                        </h3>

                        {{-- Content --}}
                        <form>
                            <div class="space-y-2">
                                <p class="default-p">{{ __('forms.details') }}:</p>
                                <div class="space-y-4 rounded-md border-2 border-dashed border-white dark:border-white">
                                    <template
                                        x-for="
                                            (detail, index) in
                                            $wire.dictionaries['custom/rule_engine_details'][
                                                modalClinicalImpression.codeCode
                                            ]?.items
                                        "
                                        :key="index"
                                    >
                                        <div class="space-y-1">
                                            <p class="default-p font-semibold" x-text="detail.description"></p>
                                            <p
                                                class="text-sm text-gray-500 dark:text-gray-400"
                                                x-text="detail.value.string"
                                            ></p>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            {{-- Action button --}}
                            <div class="mt-6 flex justify-center space-x-2">
                                <button @click.prevent type="button" @click="openModal = false" class="button-minor">
                                    {{ __('forms.cancel') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </template>
    </div>

    {{-- Description --}}
    <div class="form-row-modal">
        <div class="form-group group">
            <input
                x-model="modalClinicalImpression.description"
                type="text"
                name="description"
                id="description"
                class="input peer"
                placeholder=" "
                autocomplete="off"
            />
            <label for="description" class="label"> {{ __('clinical-impressions.description') }} </label>
        </div>
    </div>

    @include('livewire.encounter-package.clinical-impression-parts.previous')
</fieldset>
