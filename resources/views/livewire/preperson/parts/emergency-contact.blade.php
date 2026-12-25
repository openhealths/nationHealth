<fieldset
    class="fieldset"
    x-data="{
        showContactPerson: {{ ($showContactPersonOpen ?? false) ? 'true' : 'false' }},
        contactErrors: $wire.$errors.messages(),

        init() {
            // The fields below are added by Alpine, so Livewire does not update the errors rendered in them
            this.$wire.$hook('morphed', () => {
                this.contactErrors = this.$wire.$errors.messages();
            });
        },
    }"
    x-effect="if (reason === 'NEWBORN_WITHOUT_CERTIFICATE') showContactPerson = true;"
>
    <legend class="legend flex items-baseline gap-2">
        <input
            type="checkbox"
            class="default-checkbox mb-2"
            x-model="showContactPerson"
            :disabled="reason === 'NEWBORN_WITHOUT_CERTIFICATE'"
            @change="
                if (! $event.target.checked)
                    $wire.set('form.person.emergencyContact', { phones: [{ type: null, number: null }] }, false);
            "
            id="showContactPerson"
        />
        <label for="showContactPerson" class="cursor-pointer select-none">
            <span x-show="reason === 'NEWBORN_WITHOUT_CERTIFICATE'">{{ __('preperson.emergency_contact') }}</span>
            <span x-show="reason !== 'NEWBORN_WITHOUT_CERTIFICATE'">{{ __('preperson.contact_person') }}</span>
        </label>
    </legend>

    <template x-if="showContactPerson">
        <div>
            <div class="form-row-3">
                <div class="form-group group">
                    <div class="relative w-full">
                        <input
                            wire:model="form.person.emergencyContact.firstName"
                            type="text"
                            name="emergencyContactFirstName"
                            id="prepersonEmergencyContactFirstName"
                            class="peer input"
                            :class="{ 'input-error': contactErrors['form.person.emergencyContact.firstName'] }"
                            placeholder=" "
                            :required="showContactPerson"
                            autocomplete="off"
                        />
                        <label for="prepersonEmergencyContactFirstName" class="label">
                            {{ __('forms.first_name') }}
                        </label>
                        <button
                            type="button"
                            class="absolute inset-y-0 end-0 flex items-center pe-3 text-gray-400 hover:text-gray-600"
                            x-show="$wire.form.person.emergencyContact.firstName"
                            @click="$wire.set('form.person.emergencyContact.firstName', '')"
                        >
                            @icon('close', 'w-4 h-4')
                        </button>
                    </div>
                    <p
                        x-show="contactErrors['form.person.emergencyContact.firstName']"
                        x-text="contactErrors['form.person.emergencyContact.firstName']?.[0]"
                        class="text-error"
                    ></p>
                </div>

                <div class="form-group group">
                    <div class="relative w-full">
                        <input
                            wire:model="form.person.emergencyContact.lastName"
                            type="text"
                            name="emergencyContactLastName"
                            id="prepersonEmergencyContactLastName"
                            class="peer input"
                            :class="{ 'input-error': contactErrors['form.person.emergencyContact.lastName'] }"
                            placeholder=" "
                            :required="showContactPerson"
                            autocomplete="off"
                        />
                        <label for="prepersonEmergencyContactLastName" class="label">
                            {{ __('forms.last_name') }}
                        </label>
                        <button
                            type="button"
                            class="absolute inset-y-0 end-0 flex items-center pe-3 text-gray-400 hover:text-gray-600"
                            x-show="$wire.form.person.emergencyContact.lastName"
                            @click="$wire.set('form.person.emergencyContact.lastName', '')"
                        >
                            @icon('close', 'w-4 h-4')
                        </button>
                    </div>
                    <p
                        x-show="contactErrors['form.person.emergencyContact.lastName']"
                        x-text="contactErrors['form.person.emergencyContact.lastName']?.[0]"
                        class="text-error"
                    ></p>
                </div>

                <div class="form-group group">
                    <div class="relative w-full">
                        <input
                            wire:model="form.person.emergencyContact.secondName"
                            type="text"
                            name="emergencyContactSecondName"
                            id="prepersonEmergencyContactSecondName"
                            class="peer input"
                            :class="{ 'input-error': contactErrors['form.person.emergencyContact.secondName'] }"
                            placeholder=" "
                            autocomplete="off"
                        />
                        <label for="prepersonEmergencyContactSecondName" class="label">
                            {{ __('forms.second_name') }}
                        </label>
                        <button
                            type="button"
                            class="absolute inset-y-0 end-0 flex items-center pe-3 text-gray-400 hover:text-gray-600"
                            x-show="$wire.form.person.emergencyContact.secondName"
                            @click="$wire.set('form.person.emergencyContact.secondName', '')"
                        >
                            @icon('close', 'w-4 h-4')
                        </button>
                    </div>
                    <p
                        x-show="contactErrors['form.person.emergencyContact.secondName']"
                        x-text="contactErrors['form.person.emergencyContact.secondName']?.[0]"
                        class="text-error"
                    ></p>
                </div>
            </div>

            <div class="form-row-3">
                <div class="form-group">
                    <select
                        wire:model="form.person.emergencyContact.phones.0.type"
                        name="emergencyContactPhoneType"
                        id="emergencyContactPhoneType"
                        class="input-select peer"
                        :class="{ 'input-error': contactErrors['form.person.emergencyContact.phones.0.type'] }"
                        :required="showContactPerson"
                    >
                        <option value="" selected>{{ __('forms.select') }} *</option>
                        @foreach ($this->dictionaries['PHONE_TYPE'] as $key => $phoneType)
                            <option value="{{ $key }}">{{ $phoneType }}</option>
                        @endforeach
                    </select>
                    <label for="emergencyContactPhoneType" class="label"> {{ __('forms.phone_type') }} </label>
                    <p
                        x-show="contactErrors['form.person.emergencyContact.phones.0.type']"
                        x-text="contactErrors['form.person.emergencyContact.phones.0.type']?.[0]"
                        class="text-error"
                    ></p>
                </div>

                <div class="form-group group">
                    <div class="phone-wrapper">
                        <input
                            wire:model="form.person.emergencyContact.phones.0.number"
                            x-mask="+380999999999"
                            type="tel"
                            name="emergencyContactPhone"
                            id="emergencyContactPhone"
                            class="with-leading-icon peer input"
                            :class="{ 'input-error': contactErrors['form.person.emergencyContact.phones.0.number'] }"
                            placeholder=" "
                            :required="showContactPerson"
                        />
                        <label for="emergencyContactPhone" class="wrapped-label"> {{ __('forms.phone') }} </label>
                    </div>
                    <p
                        x-show="contactErrors['form.person.emergencyContact.phones.0.number']"
                        x-text="contactErrors['form.person.emergencyContact.phones.0.number']?.[0]"
                        class="text-error"
                    ></p>
                </div>
            </div>
        </div>
    </template>
</fieldset>
