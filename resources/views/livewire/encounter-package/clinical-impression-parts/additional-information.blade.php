<fieldset class="fieldset">
    <legend class="legend">{{ __('forms.additional_info') }}</legend>

    {{-- Recorded by --}}
    <div class="form-row-2">
        <div class="form-group group">
            <input
                type="text"
                name="assessor"
                id="assessor"
                class="input-select peer"
                placeholder=" "
                autocomplete="off"
                disabled
                value="{{ $employeeFullName }}"
            />

            <label for="assessor" class="label"> {{ __('clinical-impressions.assessor') }} </label>
        </div>
    </div>

    {{-- Effective type: a moment or a period --}}
    <div class="form-row-3">
        <div class="form-group group">
            <div
                x-listbox
                x-data="{
                    choices: @js(['period' => __('clinical-impressions.effective_period'), 'date_time' => __('clinical-impressions.effective_date_time')]),

                    get choice() {
                        return modalClinicalImpression.effectiveType;
                    },

                    set choice(value) {
                        if (value === modalClinicalImpression.effectiveType) return;
                        modalClinicalImpression.effectiveType = value;
                        $nextTick(() => {
                            setEffectiveType(value)
                        });
                    }
                }"
                x-model="choice"
                class="encounter-listbox"
                :class="{ 'z-50': $listbox.isOpen }"
            >
                <button
                    x-listbox:button
                    type="button"
                    :id="'clinicalImpressionEffectiveType'"
                    :aria-labelledby="null"
                    class="input-select peer has-clear"
                    x-text="choices[modalClinicalImpression.effectiveType] ?? @js(__('forms.select'))"
                ></button>
                <button
                    type="button"
                    x-cloak
                    x-show="modalClinicalImpression.effectiveType != null && modalClinicalImpression.effectiveType !== ''"
                    @click="choice = ''; $el.previousElementSibling.focus()"
                    aria-label="{{ __('forms.clear_selection') }}"
                    class="dropdown-clear"
                >
                    @icon('close', 'size-4')
                </button>
                <ul x-listbox:options x-cloak :aria-labelledby="'clinicalImpressionEffectiveType'" x-required-choice="true" class="dropdown-panel">
                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                        {{ __('forms.select') }}
                    </li>
                    <template x-for="[key, text] in Object.entries(choices)" :key="key">
                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                    </template>
                </ul>
            </div>

            <label for="clinicalImpressionEffectiveType" class="label">
                {{ __('clinical-impressions.effective_type') }}
            </label>
        </div>
    </div>

    {{-- Effective date and time --}}
    <div class="form-row-3" x-show="modalClinicalImpression.effectiveType === 'date_time'" x-cloak>
        <div class="form-group group">
            <x-forms.date
                x-model="modalClinicalImpression.effectiveDate"
                datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                name="effectiveDate"
                id="clinicalImpressionEffectiveDate"
                x-bind:required="modalClinicalImpression.effectiveType === 'date_time'"
                :label="__('clinical-impressions.effective_date_time')"
            />
        </div>

        <div class="form-group group w-1/2!">
            <x-forms.time
                x-model="modalClinicalImpression.effectiveTime"
                name="effectiveTime"
                id="clinicalImpressionEffectiveTime"
                x-bind:required="modalClinicalImpression.effectiveType === 'date_time'"
                :label="__('forms.time')"
            />
        </div>
    </div>

    <div x-show="modalClinicalImpression.effectiveType === 'period'" x-cloak>
        {{-- Start effective period datetime --}}
        <div class="form-row-3">
            <div class="form-group group">
                <x-forms.date
                    x-model="modalClinicalImpression.effectivePeriodStartDate"
                    datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                    name="effectivePeriodStartDate"
                    id="effectivePeriodStartDate"
                    x-bind:required="modalClinicalImpression.effectiveType === 'period'"
                    :label="__('clinical-impressions.effective_period_start')"
                />
            </div>

            <div class="form-group group w-1/2!">
                <x-forms.time
                    x-model="modalClinicalImpression.effectivePeriodStartTime"
                    name="effectivePeriodStartTime"
                    id="effectivePeriodStartTime"
                    x-bind:required="modalClinicalImpression.effectiveType === 'period'"
                    :label="__('forms.time')"
                />
            </div>
        </div>

        {{-- End effective period datetime, left empty while the impression is ongoing --}}
        <div class="form-row-3">
            <div class="form-group group">
                <x-forms.date
                    x-model="modalClinicalImpression.effectivePeriodEndDate"
                    datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                    name="effectivePeriodEndDate"
                    id="effectivePeriodEndDate"
                    :label="__('clinical-impressions.effective_period_end')"
                />
            </div>

            <div class="form-group group w-1/2!">
                <x-forms.time
                    x-model="modalClinicalImpression.effectivePeriodEndTime"
                    name="effectivePeriodEndTime"
                    id="effectivePeriodEndTime"
                    :label="__('forms.time')"
                />
            </div>
        </div>
    </div>

    <div class="form-row">
        <div>
            <label for="note" class="label-modal"> {{ __('clinical-impressions.note') }} </label>
            <div>
                <textarea
                    rows="4"
                    x-model="modalClinicalImpression.note"
                    id="note"
                    name="note"
                    class="textarea"
                    placeholder="{{ __('forms.write_comment_here') }}"
                ></textarea>
            </div>
        </div>
    </div>

    <div class="form-row">
        <div>
            <label for="clinicalImpressionSummary" class="label-modal">
                {{ __('clinical-impressions.summary') }}
            </label>
            <div>
                <textarea
                    rows="4"
                    x-model="modalClinicalImpression.summary"
                    id="clinicalImpressionSummary"
                    name="summary"
                    class="textarea"
                    placeholder="{{ __('forms.write_comment_here') }}"
                ></textarea>
            </div>
        </div>
    </div>
</fieldset>
