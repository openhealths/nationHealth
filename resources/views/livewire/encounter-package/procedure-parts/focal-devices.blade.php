@php
    $procedureErrorPath = 'procedureForm.procedures.*';
@endphp

<div
    x-show="modalProcedure.status === 'completed'"
    x-effect="
        if (modalProcedure.status !== 'completed' && modalProcedure.focalDevice.length) {
            modalProcedure.focalDevice = [];
        }
    "
    x-cloak
>
    <fieldset class="fieldset">
        <legend class="legend">{{ __('procedures.associated_medical_device') }}</legend>

        <div class="space-y-4">
            <template x-for="(focalDevice, index) in modalProcedure.focalDevice" :key="index">
                <div class="flex items-start gap-3">
                    <div class="form-row-2 flex-1">
                        <div
                            class="form-group group relative"
                            x-data="{ open: false }"
                            :style="{ zIndex: open ? 100 : 0 }"
                            @click.outside="open = false"
                            @keydown.escape.window="open = false"
                        >
                            <button
                                type="button"
                                :id="`procedureFocalDevice${index}`"
                                @click="open = ! open"
                                class="input-select peer w-full appearance-none bg-none pe-16! text-left"
                            >
                                <span
                                    class="block truncate"
                                    x-text="focalDeviceById(focalDevice.manipulatedId)?.name || '{{ __('forms.select') }}'"
                                ></span>
                            </button>

                            <span aria-hidden="true" class="selection-chevron"></span>

                            <label :for="`procedureFocalDevice${index}`" class="label">
                                {{ __('procedures.medical_device') }} *
                            </label>

                            <x-forms.listbox
                                panel="div"
                                x-show="open"
                                x-cloak
                            >
                                <x-slot:clear
                                    x-show="focalDevice.manipulatedId"
                                    @click="focalDevice.manipulatedId = ''; open = false"
                                ></x-slot:clear>

                                <template x-if="focalDeviceOptions().length === 0">
                                    <div class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">
                                        {{ __('procedures.medical_devices_not_found') }}
                                    </div>
                                </template>

                                <template x-for="device in focalDeviceOptions()" :key="device.uuid">
                                    <button
                                        type="button"
                                        @click="
                                            focalDevice.manipulatedId = device.uuid;
                                            open = false;
                                        "
                                        class="selection-option"
                                        :class="{
                                            'bg-gray-100 dark:bg-gray-600': focalDevice.manipulatedId === device.uuid,
                                        }"
                                    >
                                        <span
                                            class="block text-sm font-medium text-gray-900 dark:text-white"
                                            x-text="device.name"
                                        ></span>

                                        <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">
                                            <span
                                                x-show="device.serialNumber"
                                                x-text="`SN: ${device.serialNumber}. `"
                                            ></span>
                                            <span>
                                                {{ __('forms.status.label') }}: {{ __('devices.status.active') }}
                                            </span>
                                        </span>
                                    </button>
                                </template>
                            </x-forms.listbox>

                            @error($procedureErrorPath . '.focalDevice.*.manipulatedId')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-group group">
                            <x-forms.listbox :is-clearable="true">
                                <select
                                    x-model="focalDevice.actionCode"
                                    :id="`procedureFocalDeviceAction${index}`"
                                    class="input-select peer"
                                >
                                    <option value="">{{ __('forms.select') }}</option>
                                    @foreach ($this->dictionaries['procedure_focal_device_actions'] as $code => $action)
                                        <option value="{{ $code }}">{{ $action }}</option>
                                    @endforeach
                                </select>
                            </x-forms.listbox>
                            <label :for="`procedureFocalDeviceAction${index}`" class="label">
                                {{ __('procedures.medical_device_action') }}
                            </label>
                            @error($procedureErrorPath . '.focalDevice.*.actionCode')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <button
                        type="button"
                        @click.prevent="removeFocalDevice(index)"
                        class="text-error shrink-0 hover:opacity-80"
                    >
                        @icon('delete', 'w-5 h-5')
                    </button>
                </div>
            </template>
        </div>

        <button type="button" @click.prevent="addFocalDevice()" class="item-add mt-4">
            {{ __('procedures.add_associated_medical_device') }}
        </button>
    </fieldset>
</div>
