@use('App\Enums\Composition\CompositionCategory')
<x-forms.readonly-field :label="__('compositions.wizard.patient')" :value="$patientFullName" />
<x-forms.readonly-field :label="__('compositions.columns.type') . ' *'" :value="__($labels . '.title') . ' (МВТН)'" />
<x-composition.history :url="$historyUrl" :label="__($labels . '.previous')" />
@if ($readonly)
    <x-forms.readonly-field
        :label="__('compositions.columns.category')"
        :value="$record ? $record->categoryLabel : CompositionCategory::tryFrom($form->category)?->label()"
    />
@else
    @include('livewire.composition.parts.disability-category')
@endif
<div>
    @php
        $focus = $record ? $record->reviewFocusUuid : $form->sectionFocusUuid;
    @endphp
    <x-forms.readonly-field
        :label="__('compositions.detail.focus')"
        :value="$focus === $form->subjectUuid ? $patientFullName : ($caregiverFullName ?: $focus)"
    />
    @if (!$readonly && $form->requiresCaregiver())
        <button type="button" wire:click="$set('showCounterpartSearch', true)" class="button-primary mt-3">
            {{ __($focus ? 'compositions.change_caregiver' : 'compositions.wizard.choose_caregiver') }}
        </button>
    @endif
    @error('form.sectionFocusUuid')
        <p class="text-error">{{ $message }}</p>
    @enderror
</div>
@if ($readonly)
    <x-forms.readonly-field
        :label="__('compositions.wizard.start')"
        :value="$record ? $record->eventPeriodStartDate : $form->eventPeriodStart"
    />
    <x-forms.readonly-field
        :label="__('compositions.wizard.end')"
        :value="$record ? $record->eventPeriodEndDate : $form->eventPeriodEnd"
    />
@else
    <div class="form-group group">
        <x-forms.date
            wire:model.live="form.eventPeriodStart"
            name="form.eventPeriodStart"
            id="form.eventPeriodStart"
            class="w-full"
            :label="__('compositions.wizard.start') . ' *'"
            error="form.eventPeriodStart"
            datepicker-format="{{ frontendDateFormat() }}"
        />
    </div>
    @if ($form->category === CompositionCategory::PREGNANCY->value)
        <div class="form-group group" wire:key="pregnancy-end-{{ $form->eventPeriodStart }}">
            <select
                wire:model="form.eventPeriodEnd"
                name="form.eventPeriodEnd"
                id="form.eventPeriodEnd"
                class="input-select peer w-full"
            >
                <option value="">{{ __('forms.select') }} ...</option>
                @foreach ($this->pregnancyPeriodOptions as $days => $endDate)
                    <option value="{{ $endDate }}">{{ $endDate }} ({{ $days }} {{ __($labels . '.days') }})</option>
                @endforeach
            </select>
            <label for="form.eventPeriodEnd" class="label">{{ __('compositions.wizard.end') }} *</label>
            @if ($form->hasPregnancyStart() && !$this->pregnancyPeriodOptions)
                <p class="text-error" role="alert">{{ __('compositions.errors.pregnancy_periods_unavailable') }}</p>
            @endif
            @error('form.eventPeriodEnd')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    @else
        <div class="form-group group">
            <x-forms.date
                wire:model="form.eventPeriodEnd"
                name="form.eventPeriodEnd"
                id="form.eventPeriodEnd"
                class="w-full"
                :label="__('compositions.wizard.end') . ' *'"
                error="form.eventPeriodEnd"
                datepicker-format="{{ frontendDateFormat() }}"
            />
        </div>
    @endif
@endif
