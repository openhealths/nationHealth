@use(App\Enums\DeviceDispense\Status)

<x-layouts.patient
    :personId="$personId ?? null"
    :prepersonId="$prepersonId ?? null"
    :patientFullName="$patientFullName ?? ''"
    :activeTab="'device-dispenses'"
>
    <x-slot name="headerActions">
        <x-buttons.sync
            wire:click="sync"
            wire:loading.attr="disabled"
            wire:target="sync"
            :batch-ids="$this->patientSyncBatchIds('device_dispense')"
            :retry="$this->isSyncRetryable('device_dispense')"
            :remote="$isEHealthSearch"
        />
    </x-slot>
    <div
        class="breadcrumb-form shift-content px-4 pt-4 pb-10"
        x-data="{
            showAdditionalParams: $wire.entangle('showAdditionalParams'),
            deviceId: $wire.entangle('filterDeviceId'),
            deviceCode: $wire.entangle('filterDeviceCode'),
            deviceIdSearch: '',
            deviceCodeSearch: '',
        }"
    >
        <h2 class="mb-6 flex items-center gap-2 text-xl font-bold text-gray-900 dark:text-white">
            @icon('search', 'w-5 h-5')
            <span>{{ __('device-dispenses.search') }}</span>
        </h2>

        <div class="mt-6 w-full">
            <form wire:submit="search">
                <div class="form-row-3 mb-6">
                    <x-forms.combobox
                        :options="$devices"
                        bind="filterDeviceId"
                        bindValue="uuid"
                        bindParam="name"
                        allow-custom
                        :label="__('devices.device_id')"
                        x-on:input="deviceIdSearch = $event.target.value"
                        x-bind:inert="deviceCodeSearch.trim() !== '' || deviceCode !== ''"
                        x-bind:style="deviceCodeSearch.trim() !== '' || deviceCode !== '' ? 'opacity: 0.5' : ''"
                    />

                    <x-forms.combobox
                        :options="$deviceTypes"
                        bind="filterDeviceCode"
                        bindValue="code"
                        bindParam="name"
                        :label="__('device-dispenses.type')"
                        x-on:input="deviceCodeSearch = $event.target.value"
                        x-bind:inert="deviceIdSearch.trim() !== '' || deviceId !== ''"
                        x-bind:style="deviceIdSearch.trim() !== '' || deviceId !== '' ? 'opacity: 0.5' : ''"
                    />

                    <div class="form-group group">
                        <select
                            id="filterStatus"
                            class="input-select peer w-full @error('filterStatus') input-error @enderror"
                            wire:model="filterStatus"
                        >
                            <option value="">{{ __('forms.select') }} {{ mb_strtolower(__('forms.status.label')) }}</option>

                            @foreach (Status::cases() as $status)
                                <option value="{{ $status->value }}">{{ $status->label() }}</option>
                            @endforeach
                        </select>
                        <label for="filterStatus" class="label">{{ __('forms.status.label') }}</label>

                        @error('filterStatus')
                            <p class="text-error mt-1 text-xs">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="mb-9 flex flex-wrap items-center justify-between gap-4">
                    <div class="flex flex-wrap gap-2">
                        <x-buttons.search />
                        <button
                            type="button"
                            wire:click="resetFilters"
                            x-on:click="
                                deviceIdSearch = '';
                                deviceCodeSearch = '';
                                $dispatch('reset-comboboxes');
                            "
                            class="button-primary-outline-red px-5 py-2.5 text-sm"
                        >
                            {{ __('forms.reset_all_filters') }}
                        </button>
                        <x-buttons.additional-filters @click.prevent="showAdditionalParams = ! showAdditionalParams" />
                    </div>

                    <div class="relative" x-data="{ openGroupActions: false }" @click.outside="openGroupActions = false">
                        <button
                            type="button"
                            @click="openGroupActions = ! openGroupActions"
                            class="button-primary-outline px-5 py-2.5 text-sm"
                        >
                            {{ __('forms.group_actions') }}
                        </button>

                        <div
                            x-show="openGroupActions"
                            x-transition
                            x-cloak
                            class="absolute top-full right-0 z-10 mt-2 w-60 overflow-hidden rounded-lg border border-gray-200 bg-white shadow-lg dark:border-gray-600 dark:bg-gray-700"
                        >
                            <div class="py-1">
                                <button
                                    type="button"
                                    @click="openGroupActions = false"
                                    class="dropdown-button flex! w-full items-center gap-2.5 px-4 py-2 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                >
                                    <span class="text-gray-500">
                                        @icon('close', 'w-4 h-4')
                                    </span>
                                    {{ __('patients.revoke_access') }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div x-show="showAdditionalParams" x-transition x-cloak>
                    <div class="form-row-3 mb-6">
                        <x-forms.combobox
                            :options="$episodes"
                            bind="filterEpisodeId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('episodes.id')"
                        />

                        <x-forms.combobox
                            :options="$organizations"
                            bind="filterOrganization"
                            bindValue="uuid"
                            bindParam="name"
                            :allow-custom="$this->hasPatientAccess"
                            :label="__('devices.legal_entity')"
                        />

                        <x-forms.combobox
                            :options="$encounters"
                            bind="filterEncounterId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('patients.encounter_id')"
                        />
                    </div>

                    <div class="form-row-3 mb-6">
                        <x-forms.combobox
                            :options="$procedures"
                            bind="filterProcedureId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('device-dispenses.procedure_id')"
                        />

                        <x-forms.combobox
                            :options="$relatedEpisodes"
                            bind="filterRelatedEpisodeId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('device-dispenses.related_prescription_episode_id')"
                        />
                    </div>

                    <div class="form-row-3 mb-6">
                        <x-forms.combobox
                            :options="$deviceRequests"
                            bind="filterBasedOnId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('device-dispenses.prescription_erequest')"
                        />

                        <x-forms.combobox
                            :options="$divisions"
                            bind="filterLocationId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('device-dispenses.division')"
                        />

                        <x-forms.combobox
                            :options="$programs"
                            bind="filterProgramId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('device-dispenses.program')"
                        />
                    </div>

                    <div class="form-row-3 mb-9">
                        <div class="form-group group">
                            <div
                                class="datepicker-wrapper"
                                x-data="{
                                    from: $wire.entangle('filterDispenseDateFrom'),
                                    to: $wire.entangle('filterDispenseDateTo'),
                                    rangeText: '',
                                }"
                                x-init="
                                    if (from && to) rangeText = from + ' — ' + to;
                                    $watch('from', (val) => {
                                        if (! val) {
                                            rangeText = '';
                                            const fp = $el.querySelector('input')._flatpickr;
                                            if (fp) fp.clear();
                                        }
                                    });
                                    $watch('to', (val) => {
                                        if (! val) {
                                            rangeText = '';
                                            const fp = $el.querySelector('input')._flatpickr;
                                            if (fp) fp.clear();
                                        }
                                    });
                                "
                            >
                                <input
                                    x-model="rangeText"
                                    @change="
                                        const parts = $event.target.value.split(' — ');
                                        if (parts.length === 2) {
                                            from = parts[0];
                                            to = parts[1];
                                        } else if (! $event.target.value) {
                                            from = '';
                                            to = '';
                                        }
                                    "
                                    type="text"
                                    id="filterDispenseDateRange"
                                    class="daterangepicker-uk with-leading-icon input peer w-full @error('filterDispenseDateFrom') input-error @enderror @error('filterDispenseDateTo') input-error @enderror"
                                    placeholder=" "
                                    autocomplete="off"
                                />
                                <label for="filterDispenseDateRange" class="wrapped-label">
                                    {{ __('device-dispenses.filter_date_range') }}
                                </label>

                                @error('filterDispenseDateFrom')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror

                                @error('filterDispenseDateTo')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                        <div class="form-group group">
                            <div
                                class="datepicker-wrapper"
                                x-data="{
                                    from: $wire.entangle('filterCreatedAtFrom'),
                                    to: $wire.entangle('filterCreatedAtTo'),
                                    rangeText: '',
                                }"
                                x-init="
                                    if (from && to) rangeText = from + ' — ' + to;
                                    $watch('from', (val) => {
                                        if (! val) {
                                            rangeText = '';
                                            const fp = $el.querySelector('input')._flatpickr;
                                            if (fp) fp.clear();
                                        }
                                    });
                                    $watch('to', (val) => {
                                        if (! val) {
                                            rangeText = '';
                                            const fp = $el.querySelector('input')._flatpickr;
                                            if (fp) fp.clear();
                                        }
                                    });
                                "
                            >
                                <input
                                    x-model="rangeText"
                                    @change="
                                        const parts = $event.target.value.split(' — ');
                                        if (parts.length === 2) {
                                            from = parts[0];
                                            to = parts[1];
                                        } else if (! $event.target.value) {
                                            from = '';
                                            to = '';
                                        }
                                    "
                                    type="text"
                                    id="filterCreatedAtRange"
                                    class="daterangepicker-uk with-leading-icon input peer w-full @error('filterCreatedAtFrom') input-error @enderror @error('filterCreatedAtTo') input-error @enderror"
                                    placeholder=" "
                                    autocomplete="off"
                                />
                                <label
                                    for="filterCreatedAtRange"
                                    class="wrapped-label"
                                >{{ __('forms.filter_created_at_range') }}</label>

                                @error('filterCreatedAtFrom')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror

                                @error('filterCreatedAtTo')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <x-forms.combobox
                            :options="$practitioners"
                            bind="filterPractitioner"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('forms.employee')"
                        />
                    </div>
                </div>
            </form>

            <div class="space-y-4">
                @forelse ($this->paginatedDeviceDispenses as $dispense)
                    <div class="record-inner-card">
                        <div class="record-inner-header">
                            <div class="record-inner-checkbox-col">
                                <input type="checkbox" class="default-checkbox h-5 w-5" />
                            </div>

                            <div class="record-inner-column flex-1">
                                <div class="record-inner-label">{{ __('device-dispenses.medical_devices') }}</div>

                                <div class="record-inner-value text-[16px] font-bold text-gray-900 dark:text-gray-100">
                                    @forelse ($dispense['deviceNames'] as $deviceName)
                                        <div>{{ $deviceName }}</div>
                                    @empty
                                        -
                                    @endforelse
                                </div>
                            </div>

                            <div class="record-inner-column-bordered w-full shrink-0 md:w-36">
                                <div class="record-inner-label">{{ __('forms.status.label') }}</div>
                                <div>
                                    @php
                                        $status = Status::tryFrom(data_get($dispense, 'status'));
                                    @endphp

                                    <span class="{{ $status?->color() ?? 'badge-dark' }}">
                                        {{ $status?->label() ?? '-' }}
                                    </span>
                                </div>
                            </div>

                            <div class="record-inner-action-col">
                                <div
                                    x-data="{
                                        open: false,
                                        toggle() {
                                            if (this.open) {
                                                return this.close();
                                            }
                                            this.$refs.button.focus();
                                            this.open = true;
                                        },
                                        close(focusAfter) {
                                            if (! this.open) return;
                                            this.open = false;
                                            focusAfter && focusAfter.focus();
                                        },
                                    }"
                                    @keydown.escape.prevent.stop="close($refs.button)"
                                    @focusin.window="! $refs.panel.contains($event.target) && close()"
                                    x-id="['dropdown-button']"
                                    class="relative"
                                >
                                    <button
                                        @click="toggle()"
                                        x-ref="button"
                                        :aria-expanded="open"
                                        :aria-controls="$id('dropdown-button')"
                                        type="button"
                                        class="record-inner-action-btn rounded-lg p-2 transition-colors hover:bg-gray-50 dark:hover:bg-gray-700/50"
                                    >
                                        @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                    </button>

                                    <div
                                        x-show="open"
                                        x-cloak
                                        x-ref="panel"
                                        x-transition.origin.top.right
                                        @click.outside="close($refs.button)"
                                        :id="$id('dropdown-button')"
                                        class="absolute right-0 z-50 mt-2 w-56 rounded-md border border-gray-200 bg-white py-1 shadow-lg dark:border-gray-600 dark:bg-gray-700"
                                    >
                                        <button
                                            type="button"
                                            @click="close($refs.button)"
                                            wire:click="openDeviceDispenseView('{{ data_get($dispense, 'uuid') }}')"
                                            wire:loading.attr="disabled"
                                            wire:target="openDeviceDispenseView"
                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                        >
                                            @icon('eye', 'w-5 h-5 text-gray-500')
                                            {{ __('forms.view_details') }}
                                        </button>

                                        @can('encounter:cancel')
                                            @if (data_get($dispense, 'status') !== Status::ENTERED_IN_ERROR->value)
                                                <button
                                                    type="button"
                                                    @click="close($refs.button)"
                                                    wire:click="openDeviceDispenseCancellation('{{ data_get($dispense, 'uuid') }}')"
                                                    wire:loading.attr="disabled"
                                                    wire:target="openDeviceDispenseCancellation"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('alert-circle', 'w-5 h-5 text-gray-500')
                                                    {{ __('medical-events.mark_as_error') }}
                                                </button>
                                            @endif
                                        @endcan
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="record-inner-body">
                            <div class="record-inner-grid-container">
                                <div class="grid grid-cols-2 gap-x-4 gap-y-3 md:grid-cols-4">
                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('device-dispenses.date_and_time') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'whenHandedOver') ?: '-' }}
                                            </div>
                                        </div>
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('devices.legal_entity') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'performerLegalEntity.displayValue') ?: '-' }}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('device-dispenses.procedure_id') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'procedureId') ?: '-' }}
                                            </div>
                                        </div>
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('forms.employee') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'performer.displayValue') ?: '-' }}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('device-dispenses.care_plan_id') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'carePlanId') ?: '-' }}
                                            </div>
                                        </div>
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('devices.record_creation_date') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'createdAt') ? optional(\Carbon\Carbon::make(data_get($dispense, 'createdAt')))->format(config('app.date_format')) : '-' }}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-[10px] uppercase">
                                                {{ __('device-dispenses.related_prescription_episode') }}
                                            </div>
                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($dispense, 'originEpisodeId') ?: '-' }}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="record-inner-id-col">
                                <div class="min-w-0">
                                    <div class="record-inner-label text-[10px] uppercase">
                                        {{ __('device-dispenses.id') }}
                                    </div>
                                    <div class="record-inner-id-value">{{ data_get($dispense, 'uuid') ?: '-' }}</div>
                                </div>
                                <div class="min-w-0">
                                    <div class="record-inner-label text-[10px] uppercase">
                                        {{ __('patients.encounter_id') }}
                                    </div>
                                    <div class="record-inner-id-value">
                                        {{ data_get($dispense, 'encounterId') ?: '-' }}
                                    </div>
                                </div>
                                <div class="min-w-0">
                                    <div class="record-inner-label text-[10px] uppercase">{{ __('episodes.id') }}</div>
                                    <div class="record-inner-id-value">
                                        {{ data_get($dispense, 'contextEpisodeId') ?: '-' }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @empty
                    <x-nothing-found :description="null" />
                @endforelse
            </div>

            <div class="mt-8">{{ $this->paginatedDeviceDispenses->links() }}</div>
        </div>
    </div>

    @include('livewire.encounter-package.encounter-cancellation', [
        'description' => __('device-dispenses.cancel_modal_description'),
        'statusReasonOptions' => $this->dictionaries['device_dispense_mark_in_error_reasons'] ?? [],
    ])
</x-layouts.patient>
