@use('App\Enums\Equipment\{Status, Type}')
@use('App\Models\Equipment')

<section class="section-form">
    <x-header-navigation
        class="breadcrumb-form"
        :title="$this->equipment->names->first()->name"
        :breadcrumbs="[
            ['label' => __('forms.home'), 'url' => route('dashboard', [legalEntity()])],
            ['label' => __('equipments.label'), 'url' => route('equipment.index', [legalEntity()])],
            ['label' => $this->equipment->names->first()->name],
        ]"
    >
        <x-slot name="titleMarker">
            <x-ehealth-marker scope="mixed" />
        </x-slot>

        <x-slot name="actions">
            @can('sync', Equipment::class)
                @if ($this->equipment->uuid)
                    <x-buttons.sync wire:click="sync" wire:loading.attr="disabled" wire:target="sync" />
                @endif
            @endcan
        </x-slot>
    </x-header-navigation>

    <div class="form shift-content">
        <fieldset class="fieldset form">
            <legend class="legend">{{ __('forms.main_information') }}</legend>

            @foreach ($this->equipment->names as $key => $name)
                <div class="form-row-2">
                    <div class="form-group group">
                        <input
                            wire:model="form.names.{{ $key }}.name"
                            type="text"
                            name="equipmentName"
                            id="equipmentName"
                            placeholder=" "
                            required
                            class="peer input"
                            disabled
                        />
                        <label for="equipmentName" class="label" title="{{ __('ehealth-marking.label') }}">
                            {{ __('equipments.name_medical_product') }}
                        </label>
                    </div>

                    <div class="form-group group">
                        <select
                            wire:model="form.names.{{ $key }}.type"
                            name="typeName"
                            id="typeName"
                            required
                            class="peer input-select"
                            disabled
                        >
                            <option value="">{{ __('forms.select') }}</option>
                            @foreach (Type::options() as $key => $nameType)
                                <option value="{{ $key }}">{{ $nameType }}</option>
                            @endforeach
                        </select>
                        <label for="typeName" class="label" title="{{ __('ehealth-marking.label') }}">
                            {{ __('equipments.name_type') }}
                        </label>
                    </div>
                </div>
            @endforeach

            <div class="form-row-2 items-end">
                <x-forms.listbox
                    :options="[$form->type => $this->dictionaryLabels['device_definition_classification_type'][$form->type] ?? $form->type]"
                    bind="form.type"
                    :label="__('equipments.type_medical_device')"
                    is-disabled="true"
                    title="{{ __('ehealth-marking.label') }}"
                />

                <div class="form-group group">
                    <input
                        wire:model="form.serialNumber"
                        type="text"
                        name="serialNumber"
                        id="serialNumber"
                        placeholder=" "
                        class="peer input"
                        disabled
                    />
                    <label for="serialNumber" class="label" title="{{ __('ehealth-marking.label') }}">
                        {{ __('equipments.serial_number') }}
                    </label>
                </div>
            </div>

            <div class="form-row-2">
                <div class="form-group group">
                    <input
                        value="{{ $this->equipment->status->label() }}"
                        type="text"
                        name="status"
                        id="status"
                        placeholder=" "
                        class="peer input"
                        disabled
                        readonly
                    />
                    <label for="status" class="label" title="{{ ($this->equipment->status !== Status::DRAFT) ? __('ehealth-marking.label') : '' }}">
                        {{ __('forms.status.label') }}
                    </label>
                </div>

                <div class="form-group group">
                    <input
                        type="text"
                        value="{{ $this->equipment->errorReason ? ($this->dictionaryLabels['equipment_status_reasons'][$this->equipment->errorReason] ?? $this->equipment->errorReason) : '' }}"
                        name="errorReason"
                        id="errorReason"
                        placeholder=" "
                        class="peer input"
                        disabled
                        readonly
                    />
                    <label for="errorReason" class="label" title="{{ ($this->equipment->status !== Status::DRAFT) ? __('ehealth-marking.label') : '' }}">
                        {{ __('equipments.reason_for_status_change') }}
                    </label>
                </div>
            </div>

            <div class="form-row-2">
                <div class="form-group group">
                    <input
                        value="{{ $form->uuid }}"
                        type="text"
                        name="uuid"
                        id="uuid"
                        placeholder=" "
                        class="peer input"
                        disabled
                        readonly
                    />
                    <label for="uuid" class="label" title="{{ __('ehealth-marking.label') }}">
                        {{ __('equipments.id') }}
                    </label>
                </div>

                <div class="form-group datepicker-wrapper relative w-full">
                    <input
                        type="text"
                        value="{{ $this->equipment->ehealthInsertedAt?->format(config('app.date_format')) ?? $this->equipment->createdAt->format(config('app.date_format')) }}"
                        name="insertedAt"
                        id="insertedAt"
                        placeholder=" "
                        class="peer input pl-10"
                        disabled
                        readonly
                    />
                    <label for="insertedAt" class="wrapped-label" title="{{ ((bool) $this->equipment->ehealthInsertedAt) ? __('ehealth-marking.label') : '' }}">
                        {{ __('equipments.inserted_at') }}
                    </label>
                </div>
            </div>

            <div class="form-row-2">
                <div class="form-group group">
                    <input
                        value="{{ $recorderFullName }}"
                        type="text"
                        name="recorder"
                        id="recorder"
                        placeholder=" "
                        class="peer input"
                        disabled
                    />
                    <label for="recorder" class="label" title="{{ __('ehealth-marking.label') }}">
                        {{ __('equipments.recorded_by') }}
                    </label>
                </div>
            </div>
        </fieldset>

        @include('livewire.equipment.parts.additional-data', ['context' => 'view'])

        <div class="mt-6 flex flex-row items-center gap-4 pt-6">
            <div class="flex items-center space-x-3">
                <a href="{{ route('equipment.index', legalEntity()) }}" class="button-minor">
                    {{ __('forms.back') }}
                </a>

                @can('updateStatus', $this->equipment)
                    @if ($this->equipment->status !== Status::ENTERED_IN_ERROR)
                        <button
                            type="button"
                            data-uuid="{{ $this->equipment->uuid }}"
                            data-name="{{ $this->equipment->names->first()->name }}"
                            data-status="{{ $this->equipment->status }}"
                            @click.prevent="
                                $dispatch('open-update-status-modal', {
                                    uuid: $el.dataset.uuid,
                                    name: $el.dataset.name,
                                    status: $el.dataset.status,
                                })
                            "
                            class="button-primary"
                        >
                            {{ __('equipments.update_status') }}
                        </button>
                    @endif
                @endcan

                @can('updateAvailabilityStatus', $this->equipment)
                    @if ($this->equipment->status === Status::ACTIVE)
                        <button
                            type="button"
                            data-uuid="{{ $this->equipment->uuid }}"
                            data-name="{{ $this->equipment->names->first()->name }}"
                            data-status="{{ $this->equipment->availabilityStatus }}"
                            @click.prevent="
                                $dispatch('open-update-availability-status-modal', {
                                    uuid: $el.dataset.uuid,
                                    name: $el.dataset.name,
                                    status: $el.dataset.status,
                                })
                            "
                            class="button-primary"
                        >
                            {{ __('equipments.update_availability_status') }}
                        </button>
                    @endif
                @endcan
            </div>
        </div>
    </div>

    @include('livewire.equipment.modals.update-status-modal')
    @include('livewire.equipment.modals.update-availability-modal')

    <livewire:components.x-message :key="time()" />
</section>
