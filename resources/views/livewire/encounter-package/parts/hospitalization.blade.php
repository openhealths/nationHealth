<div
    class="space-y-8"
    x-init="
        $wire.form.encounter.hospitalization = {
            admitSource: '',
            reAdmission: '',
            destination: '',
            dischargeDisposition: '',
            dischargeDepartment: '',
            ...$wire.form.encounter.hospitalization,
        }
    "
>
    <div class="form-row-2">
        <x-forms.listbox
            :options="$this->dictionaries['eHealth/encounter_admit_source']"
            bind="form.encounter.hospitalization.admitSource"
            :is-clearable="true"
        >
            <x-slot:label>
                {{ __('encounters.hospitalization.admit_source') }}<span x-cloak x-show="$wire.form.encounter.typeCode === 'discharge'" aria-hidden="true"> *</span>
            </x-slot:label>
        </x-forms.listbox>

        <x-forms.listbox
            :options="$this->dictionaries['eHealth/encounter_re_admission']"
            bind="form.encounter.hospitalization.reAdmission"
            :label="__('encounters.hospitalization.re_admission')"
            :is-clearable="true"
        />
    </div>

    <div class="form-row-2">
        <div class="form-group group">
            <div class="relative">
                <label
                    for="hospitalizationPreAdmissionIdentifier"
                    class="absolute inset-x-0 bottom-[calc(100%-0.1875rem)] text-[0.65625rem] leading-[0.9375rem] text-gray-500 group-focus-within:font-medium group-focus-within:text-blue-600 dark:text-gray-400 dark:group-focus-within:text-blue-500"
                >
                    {{ __('encounters.hospitalization.pre_admission_identifier') }}
                </label>
                <input
                    wire:model="form.encounter.hospitalization.preAdmissionIdentifier"
                    type="text"
                    id="hospitalizationPreAdmissionIdentifier"
                    class="input @error('form.encounter.hospitalization.preAdmissionIdentifier') input-error @enderror"
                />
            </div>
            @error('form.encounter.hospitalization.preAdmissionIdentifier')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <x-forms.listbox
            :options="$destinationLegalEntities"
            bind="form.encounter.hospitalization.destination"
            :is-clearable="true"
        >
            <x-slot:label>
                {{ __('encounters.hospitalization.destination') }}<span x-cloak x-show="$wire.form.encounter.hospitalization.dischargeDisposition === 'transfer_general'" aria-hidden="true"> *</span>
            </x-slot:label>
        </x-forms.listbox>
    </div>

    <div class="form-row-2">
        <x-forms.listbox
            :options="$this->dictionaries['eHealth/encounter_discharge_disposition']"
            bind="form.encounter.hospitalization.dischargeDisposition"
            :is-clearable="true"
        >
            <x-slot:label>
                {{ __('encounters.hospitalization.discharge_disposition') }}<span x-cloak x-show="$wire.form.encounter.typeCode === 'discharge'" aria-hidden="true"> *</span>
            </x-slot:label>
        </x-forms.listbox>

        <x-forms.listbox
            :options="$this->dictionaries['eHealth/encounter_discharge_department']"
            bind="form.encounter.hospitalization.dischargeDepartment"
            :is-clearable="true"
        >
            <x-slot:label>
                {{ __('encounters.hospitalization.discharge_department') }}<span x-cloak x-show="$wire.form.encounter.typeCode === 'discharge'" aria-hidden="true"> *</span>
            </x-slot:label>
        </x-forms.listbox>
    </div>
</div>
