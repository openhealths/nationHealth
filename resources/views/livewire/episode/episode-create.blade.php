<x-layouts.patient
    :personId="$personId"
    :prepersonId="$prepersonId"
    :patientFullName="$patientFullName"
    :hideNavigation="true"
    :title="__('episodes.create_title')"
>
    <x-slot name="headerActions"></x-slot>

    <div class="breadcrumb-form shift-content max-w-4xl p-4 sm:p-8">
        <form
            class="space-y-6"
            x-data="{
                careManagerId: $wire.form.careManagerId,
                employeeEpisodeTypes: {{ json_encode($employeeEpisodeTypes) }},
                isTypeAllowed(code) {
                    if (this.careManagerId === '') {
                        return true;
                    }

                    return (this.employeeEpisodeTypes[this.careManagerId] ?? []).includes(code);
                },
                onCareManagerChange(uuid) {
                    this.careManagerId = uuid;

                    if (! this.isTypeAllowed($wire.form.typeCode)) {
                        this.$el.closest('form').elements.namedItem('typeCode').value = '';
                        $wire.set('form.typeCode', '', false);
                    }
                }
            }"
        >
            <div class="form-row-2">
                <div class="form-group group">
                    <input
                        wire:model="form.name"
                        type="text"
                        name="name"
                        id="name"
                        class="input peer @error('form.name') input-error @enderror"
                        placeholder=" "
                        required
                        autocomplete="off"
                    />
                    <label for="name" class="label">{{ __('episodes.name') }}</label>

                    @error('form.name')
                        <p class="text-error mt-1 text-xs">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="form-row-2">
                <div class="form-group group">
                    <x-forms.listbox :is-clearable="true">
                        <select
                            class="input-select peer @error('form.typeCode') input-error @enderror"
                            wire:model="form.typeCode"
                            name="typeCode"
                            id="typeCode"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($episodeTypes as $code => $display)
                                <option
                                    value="{{ $code }}"
                                    class="bg-white text-gray-900 dark:bg-gray-800 dark:text-white"
                                    x-show="isTypeAllowed('{{ $code }}')"
                                    x-bind:disabled="! isTypeAllowed('{{ $code }}')"
                                >
                                    {{ $display }}
                                </option>
                            @endforeach
                        </select>
                    </x-forms.listbox>
                    <label for="typeCode" class="label">{{ __('episodes.type') }}</label>

                    @error('form.typeCode')
                        <p class="text-error mt-1 text-xs">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="form-row-2">
                <div class="grid grid-cols-2 gap-4">
                    <div class="form-group group">
                        <x-forms.date
                            wire:model="form.startDate"
                            datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                            name="startDate"
                            id="startDate"
                            :label="__('episodes.period_start')"
                            error="form.startDate"
                            required
                        />
                    </div>

                    <div class="form-group group">
                        <div class="relative">
                            <div class="pointer-events-none absolute inset-y-0 inset-s-0 flex items-center ps-3">
                                @icon('mingcute-time-fill', 'w-5 h-5 text-gray-400')
                            </div>
                            <input
                                wire:model="form.startTime"
                                type="text"
                                name="startTime"
                                id="startTime"
                                class="timepicker-uk with-leading-icon input peer @error('form.startTime') input-error @enderror"
                                placeholder=" "
                                required
                                autocomplete="off"
                            />
                            <label for="startTime" class="wrapped-label">{{ __('episodes.period_start_time') }}</label>
                        </div>

                        @error('form.startTime')
                            <p class="text-error mt-1 text-xs">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            <div class="form-row-2">
                <div class="form-group group">
                    <x-forms.listbox :is-clearable="true">
                        <select
                            class="input-select peer @error('form.careManagerId') input-error @enderror"
                            wire:model="form.careManagerId"
                            x-on:change="onCareManagerChange($event.target.value)"
                            name="careManagerId"
                            id="careManagerId"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($employees as $employee)
                                <option
                                    value="{{ $employee['uuid'] }}"
                                    class="bg-white text-gray-900 dark:bg-gray-800 dark:text-white"
                                >
                                    {{ $employee['name'] }} ({{ $this->dictionaries['POSITION'][$employee['position']] }})
                                </option>
                            @endforeach
                        </select>
                    </x-forms.listbox>
                    <label for="careManagerId" class="label">{{ __('episodes.attending_doctor') }}</label>

                    @error('form.careManagerId')
                        <p class="text-error mt-1 text-xs">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-4 pt-8">
                <button
                    type="button"
                    wire:click="cancel"
                    class="button-minor me-2 justify-center rounded-lg py-2.5 text-center text-sm whitespace-nowrap"
                >
                    {{ __('forms.cancel') }}
                </button>

                <button
                    type="button"
                    wire:click="createLocally"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-50 cursor-not-allowed"
                    class="button-primary-outline flex items-center justify-center gap-1.5 rounded-lg py-2.5 text-sm whitespace-nowrap"
                >
                    @icon('archive', 'w-4 h-4')
                    {{ __('forms.save') }}
                </button>

                <button
                    type="button"
                    wire:click="create"
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-50 cursor-not-allowed"
                    class="button-primary rounded-lg py-2.5 text-center text-sm whitespace-nowrap"
                >
                    {{ __('forms.create') }}
                </button>
            </div>
        </form>
    </div>
</x-layouts.patient>
