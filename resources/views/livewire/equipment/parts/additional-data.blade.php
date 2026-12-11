@use('App\Enums\Equipment\AvailabilityStatus')

<fieldset class="fieldset form">
    <legend class="legend">{{ __('equipments.additional_data') }}</legend>

    <div class="form-row-2">
        <div class="form-group group">
            @if ($context === 'view')
                <input
                    value="{{ $this->equipment->division?->name }}"
                    type="text"
                    name="divisionId"
                    id="divisionId"
                    placeholder=" "
                    class="peer input"
                    disabled
                    readonly
                />
            @else
                <select wire:model="form.divisionId" name="divisionId" id="divisionId" class="peer input-select">
                    <option value="" selected>{{ __('forms.select') }}</option>
                    @foreach ($divisions as $key => $division)
                        <option value="{{ $division['uuid'] }}">{{ $division['name'] }}</option>
                    @endforeach
                </select>
            @endif
            <label for="divisionId" class="label peer-valid:text-blue-600 peer-focus:text-blue-600">
                {{ __('forms.division_name') }}
            </label>

            @error('form.divisionId')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="form-group group">
            <input
                value="{{ ($context === 'view' ? $this->equipment->availabilityStatus : AvailabilityStatus::from($form->availabilityStatus))->label() }}"
                type="text"
                name="availabilityStatus"
                id="availabilityStatus"
                placeholder=" "
                class="peer input"
                disabled
                readonly
            />
            <label for="availabilityStatus" class="label"> {{ __('equipments.availability_status.label') }} </label>

            @error('form.availabilityStatus')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="form-row-2">
        <div class="form-group group">
            <input
                wire:model="form.inventoryNumber"
                type="text"
                name="inventoryNumber"
                id="inventoryNumber"
                placeholder=" "
                class="peer input"
                @disabled($context === 'view')
            />
            <label for="inventoryNumber" class="label"> {{ __('equipments.inventory_number') }} </label>

            @error('form.inventoryNumber')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="form-group group">
            <input
                wire:model="form.manufacturer"
                type="text"
                name="manufacturer"
                id="manufacturer"
                placeholder=" "
                class="peer input"
                @disabled($context === 'view')
            />
            <label for="manufacturer" class="label"> {{ __('equipments.manufacturer') }} </label>

            @error('form.manufacturer')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="form-row-2">
        <div class="form-group datepicker-wrapper relative w-full">
            <input
                wire:model="form.manufactureDate"
                type="text"
                name="manufactureDate"
                id="manufactureDate"
                class="peer input datepicker-input pl-10"
                datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                placeholder=" "
                @disabled($context === 'view')
            />
            <label for="manufactureDate" class="wrapped-label">{{ __('equipments.manufacture_date') }}</label>

            @error('form.manufactureDate')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="form-group datepicker-wrapper relative w-full">
            <input
                wire:model="form.expirationDate"
                type="text"
                name="expirationDate"
                id="expirationDate"
                class="peer input datepicker-input pl-10"
                placeholder=" "
                @disabled($context === 'view')
            />
            <label for="expirationDate" class="wrapped-label">{{ __('equipments.expiration_date') }}</label>

            @error('form.expirationDate')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="form-row-2">
        <div class="form-group group">
            <input
                wire:model="form.modelNumber"
                type="text"
                name="modelNumber"
                id="modelNumber"
                placeholder=" "
                class="peer input"
                @disabled($context === 'view')
            />
            <label for="modelNumber" class="label"> {{ __('equipments.model_number') }} </label>

            @error('form.modelNumber')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="form-group group">
            <input
                wire:model="form.lotNumber"
                type="text"
                name="lotNumber"
                id="lotNumber"
                placeholder=" "
                class="peer input"
                @disabled($context === 'view')
            />
            <label for="lotNumber" class="label"> {{ __('equipments.lot_number') }} </label>

            @error('form.lotNumber')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="form-row-2">
        <div class="form-group group">
            @if ($context === 'view')
                <input
                    value="{{ $this->equipment->parent?->names->first()?->name }}"
                    type="text"
                    name="parentId"
                    id="parentId"
                    placeholder=" "
                    class="peer input"
                    disabled
                    readonly
                />
            @else
                <select wire:model="form.parentId" name="parentId" id="parentId" class="peer input-select">
                    <option value="">{{ __('forms.select') }}</option>

                    @foreach ($equipments as $equipment)
                        <option value="{{ $equipment['uuid'] }}">
                            {{ $equipment['name'] }} - {{ $equipment['type']->label() }} - {{ $equipment['status']->label() }} - {{ $equipment['availabilityStatus']->label() }}
                        </option>
                    @endforeach
                </select>
            @endif

            <label for="parentId" class="label peer-valid:text-blue-600 peer-focus:text-blue-600">
                {{ __('equipments.parent_id') }}
            </label>

            @error('form.parentId')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    @if ($context === 'view')
        <div class="form-group group">
            <input
                value="{{ data_get(collect($this->deviceDefinitions)->firstWhere('id', $form->deviceDefinitionId), 'name', $form->deviceDefinitionId) }}"
                type="text"
                name="deviceDefinitionId"
                id="deviceDefinitionId"
                placeholder=" "
                class="peer input"
                disabled
                readonly
            />

            <label for="deviceDefinitionId" class="label"> {{ __('devices.definition_full') }} </label>
        </div>
    @else
        <x-forms.combobox
            :options="$this->deviceDefinitions"
            bind="form.deviceDefinitionId"
            bindValue="id"
            bindParam="name"
            :label="__('devices.definition_full')"
            :is-clearable="true"
            wire:key="device-definition-{{ $form->type ?: 'all' }}"
        />
    @endif

    <div class="form-row">
        <div>
            <label for="note" class="label-modal">{{ __('forms.comment') }}</label>
            <textarea
                wire:model="form.note"
                rows="4"
                id="note"
                name="note"
                class="textarea"
                placeholder="{{ __('forms.write_comment_here') }}"
                @disabled($context === 'view')
            ></textarea>

            @error('form.note')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>
</fieldset>

@include('livewire.equipment.parts.properties', ['context' => $context])
