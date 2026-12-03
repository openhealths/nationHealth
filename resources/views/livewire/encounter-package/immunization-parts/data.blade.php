<fieldset class="fieldset">
    <legend class="legend">{{ __('immunizations.data') }}</legend>

    <div class="form-row-3">
        {{-- Fix autofocus that was on date --}}
        <button class="sr-only" autofocus tabindex="-1"></button>
        <div>
            <x-forms.date
                modal
                x-model="modalImmunization.date"
                datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                name="immunizationDate"
                id="immunizationDate"
                required
                :label="__('immunizations.date')"
            />

            <p class="text-error text-xs" x-show="modalImmunization.date.trim() === ''">
                {{ __('forms.field_empty') }}
            </p>
        </div>

        <div class="w-1/2">
            <x-forms.time
                modal
                x-model="modalImmunization.time"
                name="immunizationTime"
                id="immunizationTime"
                required
                :label="__('forms.time')"
            />

            <p class="text-error text-xs" x-show="modalImmunization.time.trim() === ''">
                {{ __('forms.field_empty') }}
            </p>
        </div>
    </div>

    <div class="mt-12">
        <div class="mb-4 flex gap-20 md:mb-5">
            <h2 class="default-p font-bold">{{ __('immunizations.was_performed') }}</h2>
            <div class="flex items-center">
                <input
                    x-model="modalImmunization.notGiven"
                    @change="
                        modalImmunization.notGiven = false;
                        if (modalImmunization.reasons.length === 0) modalImmunization.reasons = [{ code: '' }];
                    "
                    id="yes"
                    type="radio"
                    value="false"
                    name="notGiven"
                    class="default-radio"
                    :checked="modalImmunization.notGiven === false"
                />
                <label for="yes" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                    {{ __('forms.yes') }}
                </label>
            </div>

            <div class="flex items-center">
                <input
                    x-model="modalImmunization.notGiven"
                    @change="
                        modalImmunization.notGiven = true;
                        modalImmunization.primarySource = true;
                        modalImmunization.performerEmployeeId ||= $wire.form.encounter.performerId;
                    "
                    id="no"
                    type="radio"
                    value="true"
                    name="notGiven"
                    class="default-radio"
                    :checked="modalImmunization.notGiven === true"
                />
                <label for="no" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                    {{ __('forms.no') }}
                </label>
            </div>
        </div>

        <div>
            <div x-show="modalImmunization.notGiven === false" class="form-group group">
                <template x-for="(reason, index) in modalImmunization.reasons" :key="index">
                    <div class="form-row-modal md:mb-0">
                        <div class="form-group group">
                            <label :for="'reasonExplanation-' + index" class="label-modal">
                                {{ __('immunizations.reasons') }}
                            </label>
                            <x-forms.listbox :is-clearable="true">
                                <select
                                    x-model="modalImmunization.reasons[index].code"
                                    :id="'reasonExplanation-' + index"
                                    class="input-modal"
                                    required
                                >
                                    <option value="" selected>{{ __('forms.select') }}</option>
                                    @foreach ($this->dictionaries['eHealth/reason_explanations'] as $key => $reasonExplanation)
                                        <option value="{{ $key }}">{{ $reasonExplanation }}</option>
                                    @endforeach
                                </select>
                            </x-forms.listbox>

                            <p
                                class="text-error text-xs"
                                x-show="
                                    ! Object.keys(reasonExplanationsDictionary).includes(
                                        modalImmunization.reasons[index]?.code,
                                    )
                                "
                            >
                                {{ __('forms.field_empty') }}
                            </p>
                        </div>

                        <!-- Remove Button -->
                        <template x-if="(index == modalImmunization.reasons.length - 1) & (index != 0)">
                            <button
                                type="button"
                                @click="(modalImmunization.reasons.pop(), index--)"
                                class="item-remove"
                            >
                                {{ __('forms.delete') }}
                            </button>
                        </template>
                        <!-- Add Button -->
                        <template x-if="index === modalImmunization.reasons.length - 1">
                            <button
                                type="button"
                                @click="modalImmunization.reasons.push({ code: '' })"
                                class="item-add lg:justify-self-start"
                                :class="{ 'lg:justify-self-start': index > 0 }"
                            >
                                {{ __('forms.add') }}
                            </button>
                        </template>
                    </div>
                </template>
            </div>

            <div x-show="modalImmunization.notGiven === true" class="form-group group w-1/2!">
                <label for="reasonsNotGiven" class="label-modal"> {{ __('immunizations.reasons') }} </label>
                <x-forms.listbox :is-clearable="true">
                    <select
                        type="text"
                        x-model="modalImmunization.reasonNotGivenCode"
                        id="reasonsNotGiven"
                        class="input-modal"
                        required
                    >
                        <option value="" selected>{{ __('forms.select') }}</option>
                        @foreach ($this->dictionaries['eHealth/reason_not_given_explanations'] as $key => $reasonNotGivenExplanation)
                            <option value="{{ $key }}">{{ $reasonNotGivenExplanation }}</option>
                        @endforeach
                    </select>
                </x-forms.listbox>

                <p
                    class="text-error text-xs"
                    x-show="
                        ! Object.keys(reasonNotGivenExplanationsDictionary).includes(
                            modalImmunization.reasonNotGivenCode,
                        )
                    "
                >
                    {{ __('forms.field_empty') }}
                </p>
            </div>
        </div>
    </div>

    <div class="mt-12" x-show="modalImmunization.notGiven === false">
        <div class="mb-4 flex gap-20 md:mb-5">
            <h2 class="default-p font-bold">{{ __('medical-events.information_source') }}</h2>
            <div class="flex items-center">
                <input
                    x-model.boolean="modalImmunization.primarySource"
                    @change="modalImmunization.performerEmployeeId ||= $wire.form.encounter.performerId"
                    id="immunizationSourcePerformer"
                    type="radio"
                    value="true"
                    name="primarySource"
                    class="default-radio"
                    :checked="modalImmunization.primarySource === true"
                />
                <label
                    for="immunizationSourcePerformer"
                    class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300"
                >
                    {{ __('medical-events.performer') }}
                </label>
            </div>

            <div class="flex items-center">
                <input
                    x-model.boolean="modalImmunization.primarySource"
                    @change="modalImmunization.performerEmployeeId = ''"
                    id="immunizationSourcePatient"
                    type="radio"
                    value="false"
                    name="primarySource"
                    class="default-radio"
                    :checked="modalImmunization.primarySource === false"
                />
                <label
                    for="immunizationSourcePatient"
                    class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300"
                >
                    {{ __('forms.patient') }}
                </label>
            </div>
        </div>

        <div x-show="modalImmunization.primarySource === false" x-transition>
            <div class="form-row-modal">
                <div>
                    <label for="immunizationReportOrigin" class="label-modal">
                        {{ __('medical-events.source_link') }}
                    </label>
                    <x-forms.listbox :is-clearable="true">
                        <select
                            class="input-modal"
                            x-model="modalImmunization.reportOriginCode"
                            id="immunizationReportOrigin"
                            type="text"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($this->dictionaries['eHealth/immunization_report_origins'] as $key => $reportOrigin)
                                <option value="{{ $key }}">{{ $reportOrigin }}</option>
                            @endforeach
                        </select>
                    </x-forms.listbox>
                </div>
            </div>

            <div class="form-row-modal">
                <div class="form-group group">
                    <label for="immunizationReportOriginText" class="label-modal">
                        {{ __('forms.additional_info') }}
                    </label>
                    <textarea
                        class="textarea"
                        x-model="modalImmunization.reportOriginText"
                        id="immunizationReportOriginText"
                        name="doctorComment"
                        rows="4"
                        placeholder="{{ __('forms.write_comment_here') }}"
                    ></textarea>
                </div>
            </div>
        </div>
    </div>

    <div x-show="modalImmunization.primarySource === true">
        <div class="form-row-modal">
            <div>
                <label for="immunizationPerformerEmployee" class="label-modal">
                    {{ __('medical-events.performer_employee') }}
                </label>
                <x-forms.listbox :is-clearable="true">
                    <select
                        class="input-modal"
                        x-model="modalImmunization.performerEmployeeId"
                        id="immunizationPerformerEmployee"
                    >
                        <option value="" selected>{{ __('forms.select') }}</option>
                        @foreach ($employees as $employee)
                            <option value="{{ $employee['uuid'] }}">
                                {{ $employee['name'] }} — {{ $this->dictionaries['POSITION'][$employee['position']] ?? $employee['position'] }}
                            </option>
                        @endforeach
                    </select>
                </x-forms.listbox>

                <p class="text-error text-xs" x-show="! modalImmunization.performerEmployeeId">
                    {{ __('forms.field_empty') }}
                </p>
            </div>
        </div>
    </div>
</fieldset>
