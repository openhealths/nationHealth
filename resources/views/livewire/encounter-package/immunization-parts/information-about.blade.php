<fieldset class="fieldset">
    <legend class="legend">{{ __('immunizations.vaccine_information') }}</legend>

    <div class="form-row-modal">
        <div class="form-group group">
            <label for="manufacturer" class="label-modal"> {{ __('immunizations.manufacturer') }} </label>
            <input
                x-model="modalImmunization.manufacturer"
                type="text"
                name="manufacturer"
                id="manufacturer"
                class="input-modal"
                autocomplete="off"
                :required="modalImmunization.primarySource && ! modalImmunization.notGiven"
            />

            <p
                class="text-error text-xs"
                x-show="
                    (modalImmunization.manufacturer?.trim() || '').length < 1 &&
                    modalImmunization.primarySource === true &&
                    modalImmunization.notGiven === false
                "
            >
                {{ __('forms.field_empty') }}
            </p>
        </div>
    </div>

    <div class="form-row-modal">
        <div class="form-group group">
            <label for="lotNumber" class="label-modal"> {{ __('immunizations.lot_number') }} </label>
            <input
                x-model="modalImmunization.lotNumber"
                type="text"
                name="lotNumber"
                id="lotNumber"
                class="input-modal"
                autocomplete="off"
                :required="modalImmunization.primarySource && ! modalImmunization.notGiven"
            />

            <p
                class="text-error text-xs"
                x-show="
                    (modalImmunization.lotNumber?.trim() || '').length < 1 &&
                    modalImmunization.primarySource === true &&
                    modalImmunization.notGiven === false
                "
            >
                {{ __('forms.field_empty') }}
            </p>
        </div>
    </div>

    <div class="form-row-3">
        <div class="form-group group">
            <x-forms.date
                modal
                x-model="modalImmunization.expirationDate"
                name="expirationDate"
                id="expirationDate"
                x-bind:required="modalImmunization.primarySource && ! modalImmunization.notGiven"
                :label="__('immunizations.expiration_date')"
            />

            <p
                class="text-error text-xs"
                x-show="
                    (modalImmunization.expirationDate?.trim() || '').length < 1 &&
                    modalImmunization.primarySource === true &&
                    modalImmunization.notGiven === false
                "
            >
                {{ __('forms.field_empty') }}
            </p>
        </div>
    </div>

    <div class="form-row-3">
        <div class="form-row-modal">
            <div class="form-group group">
                <label for="amountOfInjected" class="label-modal"> {{ __('immunizations.amount_of_injected') }} </label>
                <input
                    x-model.number="modalImmunization.doseQuantityValue"
                    type="number"
                    name="amountOfInjected"
                    id="amountOfInjected"
                    class="input-modal"
                    autocomplete="off"
                    required
                />

                <p
                    class="text-error text-xs"
                    x-show="! modalImmunization.doseQuantityValue && modalImmunization.notGiven === false"
                >
                    {{ __('forms.field_empty') }}
                </p>
            </div>

            <div class="form-group group">
                <label for="measurementUnits" class="label-modal"> {{ __('immunizations.measurement_units') }} </label>
                <x-forms.listbox :is-clearable="true">
                    <select
                        type="text"
                        x-model="modalImmunization.doseQuantityCode"
                        @change="modalImmunization.doseQuantityUnit = modalImmunization.doseQuantityCode"
                        name="measurementUnits"
                        id="measurementUnits"
                        class="input-modal"
                        autocomplete="off"
                        required
                    >
                        <option value="" selected>{{ __('forms.select') }}</option>
                        @foreach ($this->dictionaries['eHealth/immunization_dosage_units'] as $key => $immunizationDosageUnit)
                            <option value="{{ $key }}">{{ $immunizationDosageUnit }}</option>
                        @endforeach
                    </select>
                </x-forms.listbox>

                <p
                    class="text-error text-xs"
                    x-show="
                        modalImmunization.notGiven === false &&
                        (modalImmunization.primarySource === true || modalImmunization.primarySource === false) &&
                        (! modalImmunization.doseQuantityUnit || modalImmunization.doseQuantityUnit.trim() === '')
                    "
                >
                    {{ __('forms.field_empty') }}
                </p>
            </div>
        </div>
    </div>

    <div class="form-row-3">
        <div class="form-group group">
            <label for="inputRoute" class="label-modal"> {{ __('immunizations.input_route') }} </label>
            <x-forms.listbox :is-clearable="true">
                <select
                    type="text"
                    x-model="modalImmunization.routeCode"
                    name="inputRoute"
                    id="inputRoute"
                    class="input-modal"
                    autocomplete="off"
                    required
                >
                    <option value="" selected>{{ __('forms.select') }}</option>
                    @foreach ($this->dictionaries['eHealth/vaccination_routes'] as $key => $vaccinationRoute)
                        <option value="{{ $key }}">{{ $vaccinationRoute }}</option>
                    @endforeach
                </select>
            </x-forms.listbox>

            <p
                class="text-error text-xs"
                x-show="
                    ! Object.keys($wire.dictionaries['eHealth/vaccination_routes']).includes(
                        modalImmunization.routeCode,
                    ) &&
                    modalImmunization.primarySource === true &&
                    modalImmunization.notGiven === false
                "
            >
                {{ __('forms.field_empty') }}
            </p>
        </div>
    </div>

    <div class="form-row-3">
        <div class="form-group group">
            <label for="bodyPart" class="label-modal"> {{ __('immunizations.site') }} </label>
            <x-forms.listbox :is-clearable="true">
                <select
                    type="text"
                    x-model="modalImmunization.siteCode"
                    name="bodyPart"
                    id="bodyPart"
                    class="input-modal"
                    autocomplete="off"
                    required
                >
                    <option value="" selected>{{ __('forms.select') }}</option>
                    @foreach ($this->dictionaries['eHealth/immunization_body_sites'] as $key => $immunizationBodySite)
                        <option value="{{ $key }}">{{ $immunizationBodySite }}</option>
                    @endforeach
                </select>
            </x-forms.listbox>

            <p
                class="text-error text-xs"
                x-show="
                    ! Object.keys($wire.dictionaries['eHealth/immunization_body_sites']).includes(
                        modalImmunization.siteCode,
                    ) &&
                    modalImmunization.primarySource === true &&
                    modalImmunization.notGiven === false
                "
            >
                {{ __('forms.field_empty') }}
            </p>
        </div>
    </div>
</fieldset>
