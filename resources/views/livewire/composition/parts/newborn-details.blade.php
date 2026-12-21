<x-forms.readonly-field :label="__($labels . '.newborn')" :value="$newbornFullName ?: $form->subjectUuid" />
@if ($readonly)
    @php
        $sex = $record ? $record->newbornSex : $form->newbornSex;
        $birthDate = $record ? $record->newbornBirthDate?->format(config('app.date_format')) : $form->newbornBirthDate;
    @endphp
    <x-forms.readonly-field :label="__('compositions.fields.newborn_sex')" :value="$this->genderOptions[$sex] ?? $sex" />
    <x-forms.readonly-field :label="__('compositions.fields.newborn_birth_date')" :value="$birthDate" />
@else
    <x-forms.listbox
        id="form.newbornSex"
        bind="form.newbornSex"
        :options="$this->genderOptions"
        :label="__('compositions.fields.newborn_sex')"
        :is-required="true"
    />
    <div class="form-group group">
        <x-forms.date
            wire:model.live="form.newbornBirthDate"
            name="form.newbornBirthDate"
            id="form.newbornBirthDate"
            class="w-full"
            :label="__('compositions.fields.newborn_birth_date') . ' *'"
            error="form.newbornBirthDate"
            datepicker-format="{{ frontendDateFormat() }}"
            datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
        />
    </div>
@endif
<x-forms.readonly-field :label="__('compositions.columns.type') . ' *'" :value="__($labels . '.title')" />
<x-forms.readonly-field
    :label="__('compositions.wizard.birth_start')"
    :value="$record ? $record->eventPeriodStartDate : $form->newbornBirthDate"
/>
<x-forms.readonly-field :label="__('compositions.columns.category') . ' *'" :value="__($labels . '.live_birth')" />
<x-composition.history :url="$historyUrl" :label="__($labels . '.previous')" />
@include('livewire.composition.parts.birth-patients')
