<x-forms.section outlined :title="__('compositions.wizard.additional')" wire:key="additional-{{ (int) $readonly }}">
    @foreach (['isAccident' => 'is_accident', 'isIntoxicated' => 'is_intoxicated', 'isForeignTreatment' => 'is_foreign_treatment', 'isForceRenew' => 'is_force_renew'] as $field => $key)
        @continue(!$readonly && !$form->allowsExtension($field))
        <label class="flex items-center gap-3 text-sm font-medium text-gray-800 dark:text-gray-200">
            @if ($readonly)
                <input
                    type="checkbox"
                    class="default-checkbox"
                    disabled
                    @checked($record ? $record->$field : $form->$field)
                />
            @else
                <input type="checkbox" class="default-checkbox" wire:model="form.{{ $field }}" />
            @endif
            {{ __('compositions.detail.flags.' . $key) }}
        </label>
    @endforeach
    @if ($readonly)
        <x-forms.readonly-field
            :label="__('compositions.detail.treatment_violation')"
            :value="$form::violationLabel($record, $form->treatmentViolation)"
        />
        <x-forms.readonly-field
            :label="__($labels . '.violation_date')"
            :value="$record ? $record->treatmentViolationDate?->format(config('app.date_format')) : $form->treatmentViolationDate"
        />
        @if ($form->needsErlnAcknowledgment())
            <p class="status-alert-yellow col-span-full">{{ __($labels . '.unidentified_erln_warning') }}</p>
        @endif
    @elseif ($form->allowsExtension('treatmentViolation'))
        <div class="form-group group">
            <select
                wire:model.live="form.treatmentViolation"
                name="form.treatmentViolation"
                id="form.treatmentViolation"
                class="input-select peer w-full"
            >
                <option value="">{{ __('forms.select') }} ...</option>
                @foreach ($form->violationOptions() as $code => $description)
                    <option value="{{ $code }}">{{ $description }}</option>
                @endforeach
            </select>
            <label
                for="form.treatmentViolation"
                class="label"
            >{{ __('compositions.detail.treatment_violation') }}</label>
            @error('form.treatmentViolation')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
        @if ($form->treatmentViolation)
            <div class="form-group group">
                <x-forms.date
                    wire:model="form.treatmentViolationDate"
                    name="form.treatmentViolationDate"
                    id="form.treatmentViolationDate"
                    class="w-full"
                    :label="__($labels . '.violation_date') . ' *'"
                    error="form.treatmentViolationDate"
                    datepicker-format="{{ frontendDateFormat() }}"
                    datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                />
            </div>
        @endif
        @if ($this->requiresUnidentifiedErlnWarning)
            <div class="status-alert-yellow col-span-full flex-col items-start">
                <p class="text-sm font-medium">{{ __($labels . '.unidentified_erln_warning') }}</p>
                <button type="button" wire:click="acknowledgeUnidentifiedErln" class="button-minor mt-3">
                    {{ __($labels . '.acknowledge') }}
                </button>
            </div>
        @endif
    @endif
</x-forms.section>
