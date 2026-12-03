@use('App\Models\Employee\EmployeeRequest')

<fieldset class="fieldset">
    <legend class="legend">
        <h2>{{ __('forms.position') }}</h2>
    </legend>

    @php
        $positionOptions = $this->employeeTypePosition[$this->form->employeeType] ?? [];
        $customPositionAllowed = in_array(
            $this->form->employeeType,
            config('ehealth.employee_type_custom_position_allowed', []),
            true
        );
    @endphp

    <div class="form-row-3">
        {{-- 1. Employee Type: Locked based on component state --}}
        <div class="form-group">
            <x-forms.listbox :is-clearable="true">
                <select
                    name="employeeType"
                    id="employeeType"
                    class="peer input appearance-none bg-white text-gray-500 dark:bg-gray-800 dark:text-gray-400"
                    required
                    wire:model.live="form.employeeType"
                    :disabled="$wire.isPositionDataLocked || $wire.isCorePositionDataLocked"
                >
                    <option value="" disabled selected hidden>{{ __('forms.role_choose') }}</option>

                    @foreach ($this->dictionaries['EMPLOYEE_TYPE'] as $employeeTypes => $employeeTypeOption)
                        @if ($employeeTypes === 'OWNER')
                            @continue
                        @endif

                        <option value="{{ $employeeTypes }}">{{ $employeeTypeOption }}</option>
                    @endforeach
                </select>
            </x-forms.listbox>
            <label for="employeeType" class="label">{{ __('forms.role') }}</label>
            @error('form.employeeType')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        {{-- 2. Position: dictionary options are server-rendered so the selected code matches the label. --}}
        <div class="flex min-w-0 items-start gap-3">
            <div class="form-group min-w-0 flex-1">
                @if ($this->isPositionDataLocked)
                    <input
                        type="text"
                        id="position"
                        class="peer input text-gray-500 dark:text-gray-400"
                        value="{{ $this->positionDisplayLabel() }}"
                        disabled
                        placeholder=" "
                    />
                @else
                    @if ($customPositionAllowed && $this->form->positionIsCustom)
                        <input
                            type="text"
                            name="position"
                            id="position"
                            class="peer input text-gray-500 dark:text-gray-400"
                            required
                            wire:model="form.position"
                            wire:key="position-custom"
                            :disabled="$wire.isPositionDataLocked || $wire.isCorePositionDataLocked"
                            placeholder=" "
                        />
                    @else
                        <x-forms.listbox :is-clearable="true">
                            <select
                                name="position"
                                id="position"
                                class="peer input appearance-none bg-white text-gray-500 dark:bg-gray-800 dark:text-gray-400"
                                required
                                wire:model="form.position"
                                wire:key="position-dictionary-{{ $this->form->employeeType }}"
                                :disabled="$wire.isPositionDataLocked || $wire.isCorePositionDataLocked"
                            >
                                <option value="" disabled {{ $this->form->position === '' ? 'selected' : '' }} hidden>
                                    {{ __('forms.select_position') }}
                                </option>
                                @foreach ($positionOptions as $positionKey => $positionName)
                                    <option value="{{ $positionKey }}">{{ $positionName }}</option>
                                @endforeach
                            </select>
                        </x-forms.listbox>
                    @endif
                @endif
                <label for="position" class="label">{{ __('forms.position') }}</label>
                @error('form.position')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>

            @if ($customPositionAllowed && !$this->isPositionDataLocked)
                <label
                    for="positionIsCustom"
                    class="mt-2.5 inline-flex shrink-0 cursor-pointer items-center gap-2 text-sm text-gray-600 dark:text-gray-300"
                >
                    <x-checkbox
                        id="positionIsCustom"
                        class="employee-position-mode-checkbox h-4 w-4 shrink-0"
                        wire:model.live="form.positionIsCustom"
                        :disabled="$this->isCorePositionDataLocked"
                    />
                    <span>{{ __('forms.position_custom_toggle') }}</span>
                </label>
            @endif
        </div>
    </div>

    <div class="form-row-3">
        {{-- 3. Start Date: Locked based on component state --}}
        <div class="form-group datepicker-wrapper relative w-full">
            <input
                wire:model="form.startDate"
                datepicker-format="{{ frontendDateFormat() }}"
                type="text"
                name="startDate"
                id="startDate"
                class="peer input datepicker-input appearance-none pl-10 text-gray-500 dark:text-gray-400"
                placeholder=" "
                required
                :disabled="$wire.isPositionDataLocked || $wire.isCorePositionDataLocked"
                datepicker-autohide
                datepicker-button="false"
            />
            <label for="startDate" class="wrapped-label">{{ __('forms.start_date_work') }}</label>
            @error('form.startDate')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        {{-- 4. Subdivision: Always unlocked for editing --}}
        <div class="form-group">
            <x-forms.listbox :is-clearable="true">
                <select
                    name="division"
                    id="division"
                    class="peer input appearance-none bg-white text-gray-500 dark:bg-gray-800 dark:text-gray-400"
                    wire:model="form.divisionId"
                >
                    <option value="">{{ __('forms.select_division') }}</option>
                    @foreach ($this->divisions as $division)
                        <option value="{{ $division['id'] }}">{{ $division['name'] }}</option>
                    @endforeach
                </select>
            </x-forms.listbox>
            <label for="division" class="label">{{ __('forms.division') }}</label>
            @error('form.divisionId')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        {{-- 5. Email: additional logins are available only in the local environment. --}}
        @if ($partyUsers !== null)
            <div class="form-group" x-transition wire:key="party-user-email">
                @can('createAdditionalLogin', EmployeeRequest::class)
                    <x-forms.listbox :options="$partyUsers" value-key="email">
                        <input
                            type="email"
                            name="formEmail"
                            id="formEmail"
                            x-ref="entry"
                            role="combobox"
                            aria-autocomplete="list"
                            :aria-expanded="showing"
                            :aria-controls="$id('suggestions')"
                            @focus="show()"
                            @click="show()"
                            @input="show()"
                            class="pe-16! peer input text-gray-500 dark:text-gray-400"
                            required
                            wire:model="formEmail"
                            :disabled="$wire.isPositionDataLocked"
                            placeholder=" "
                            autocomplete="off"
                        />
                    </x-forms.listbox>
                    <p class="mt-1 text-xs text-gray-500">{{ __('forms.position_add_email_hint') }}</p>
                @else
                    <x-forms.listbox :is-clearable="true">
                        <select
                            name="formEmail"
                            id="formEmail"
                            class="peer input appearance-none bg-white text-gray-500 dark:bg-gray-800 dark:text-gray-400"
                            required
                            wire:model="formEmail"
                            :disabled="$wire.isPositionDataLocked"
                        >
                            <option value="" disabled>{{ __('forms.select_user_email') }}</option>
                            @foreach ($partyUsers as $user)
                                <option value="{{ $user->email }}">{{ $user->email }}</option>
                            @endforeach
                        </select>
                    </x-forms.listbox>
                @endcan
                <label for="formEmail" class="label">{{ __('forms.email') }}</label>
                @error('formEmail')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
        @endif
    </div>
</fieldset>
