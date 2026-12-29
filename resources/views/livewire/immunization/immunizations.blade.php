@use(App\Enums\Person\ImmunizationStatus)
@use(App\Models\MedicalEvents\Sql\Encounter)

<x-layouts.patient :personId="$personId" :prepersonId="$prepersonId" :patientFullName="$patientFullName">
    <x-slot name="headerActions">
        @if ($this->canCreateMedicalEvent(Encounter::class))
            <x-buttons.create
                :href="
                    $prepersonId
                    ? route('prepersons.encounters.create', [legalEntity(), 'preperson' => $prepersonId])
                    : route('persons.encounters.create', [legalEntity(), 'person' => $personId])
                "
            >
                {{ __('encounters.start') }}
            </x-buttons.create>
        @endif

        <button type="button" class="button-primary-outline px-5 py-2 text-sm whitespace-nowrap">
            {{ __('patients.data_access') }}
        </button>

        <x-buttons.sync
            wire:click.prevent="sync"
            :batch-ids="$this->patientSyncBatchIds('immunization')"
            :retry="$this->isSyncRetryable('immunization')"
            :remote="$isEHealthSearch"
        />
    </x-slot>

    <div class="breadcrumb-form shift-content p-4">
        <div class="mt-6 w-full" x-data="{ showAdditionalParams: $wire.entangle('showAdditionalParams') }">
            <form wire:submit="search">
                <div class="mb-4 flex items-center gap-1 font-semibold text-gray-900 dark:text-gray-100">
                    @icon('search-outline', 'w-4.5 h-4.5')
                    <p>{{ __('immunizations.search') }}</p>
                </div>

                <div class="form-row-3 mb-6" x-data="{ filterCode: $wire.entangle('filterCode') }">
                    <div class="form-group group">
                        <x-select2
                            modelPath="filterCode"
                            dictionaryName="eHealth/vaccine_codes"
                            id="filterCode"
                            class="input-select peer w-full"
                        />

                        @error('filterCode')
                            <p class="text-error mt-1 text-xs">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
                    <div class="flex flex-wrap gap-2">
                        <x-buttons.search />

                        <button
                            type="button"
                            wire:click="resetFilters"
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
                                    class="dropdown-button !flex w-full items-center gap-2.5 px-4 py-2 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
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

                <div x-show="showAdditionalParams" x-transition x-cloak wire:key="immunization-search-filters" class="mb-8">
                    <div class="form-row-3 mb-6">
                        <div class="form-group group">
                            <div
                                class="datepicker-wrapper"
                                x-data="{
                                    from: $wire.entangle('filterDateFrom'),
                                    to: $wire.entangle('filterDateTo'),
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
                                    id="filterDateRange"
                                    class="daterangepicker-uk with-leading-icon input peer w-full @error('filterDateFrom') input-error @enderror @error('filterDateTo') input-error @enderror"
                                    placeholder=" "
                                    autocomplete="off"
                                />

                                <label for="filterDateRange" class="wrapped-label">
                                    {{ __('forms.filter_date_range') }}
                                </label>

                                @error('filterDateFrom')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror

                                @error('filterDateTo')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <x-forms.combobox
                            :options="$episodes"
                            bind="filterEpisodeId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('episodes.plural')"
                        />

                        <x-forms.combobox
                            :options="$encounters"
                            bind="filterEncounterId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('encounters.plural')"
                        />
                    </div>
                </div>
            </form>

            <div class="space-y-4">
                @forelse ($this->paginatedImmunizations->items() as $immunization)
                    <div class="record-inner-card">
                        <div class="record-inner-header">
                            <div class="record-inner-checkbox-col">
                                <input type="checkbox" class="default-checkbox h-5 w-5" />
                            </div>

                            <div class="record-inner-column flex-1 !pl-4">
                                <div class="record-inner-label">{{ __('immunizations.vaccine') }}</div>

                                <div class="record-inner-value text-[17px] font-semibold text-gray-900 dark:text-gray-100">
                                    {{ $this->dictionaryLabel($immunization, 'vaccineCode') }}
                                </div>
                            </div>

                            <div class="record-inner-column-bordered w-full shrink-0 md:w-36">
                                <div class="record-inner-label">{{ __('forms.status.label') }}</div>

                                <div>
                                    @php($status = ImmunizationStatus::from(data_get($immunization, 'status')))
                                    <span @class([$status->color()])> {{ $status->label() }} </span>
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
                                            if (! this.open) {
                                                return;
                                            }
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
                                            wire:click="view('{{ data_get($immunization, 'uuid') }}')"
                                            @click="close($refs.button)"
                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                        >
                                            @icon('eye', 'w-5 h-5 text-gray-500')
                                            {{ __('forms.view_details') }}
                                        </button>

                                        @if ($status !== ImmunizationStatus::ENTERED_IN_ERROR)
                                            <button
                                                wire:click="openRecordCancellation('immunizations', '{{ data_get($immunization, 'uuid') }}')"
                                                @click="close($refs.button)"
                                                class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                            >
                                                @icon('alert-circle', 'w-5 h-5 text-gray-500')
                                                {{ __('medical-events.mark_as_error') }}
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="record-inner-body">
                            <div class="record-inner-grid-container">
                                <div class="grid grid-cols-2 gap-x-4 gap-y-3 md:grid-cols-4">
                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.dose_quantity') }}
                                            </div>

                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($immunization, 'doseQuantity.value') }} {{ $this->dictionaryLabel($immunization, 'doseQuantity') }}
                                            </div>
                                        </div>

                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.manufacturer_and_lot_number') }}
                                            </div>

                                            <div class="record-inner-value font-semibold wrap-break-word">
                                                {{ trim(data_get($immunization, 'manufacturer') . ' ' . data_get($immunization, 'lotNumber')) ?: '-' }}
                                            </div>
                                        </div>

                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('medical-events.performer') }}
                                            </div>

                                            <div class="record-inner-value font-semibold wrap-break-word">
                                                {{ data_get($immunization, 'performer.displayValue', '—') }}
                                            </div>
                                        </div>
                                    </div>

                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.route') }}
                                            </div>

                                            <div class="record-inner-value font-semibold wrap-break-word">
                                                {{ $this->dictionaryLabel($immunization, 'route') }}
                                            </div>
                                        </div>

                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.site') }}
                                            </div>

                                            <div class="record-inner-value font-semibold wrap-break-word">
                                                {{ $this->dictionaryLabel($immunization, 'site') }}
                                            </div>
                                        </div>

                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.inserted_at') }}
                                            </div>

                                            <div class="record-inner-value font-semibold">
                                                {{ formatDisplayDate(data_get($immunization, 'ehealthInsertedAt')) ?: '-' }}
                                            </div>
                                        </div>
                                    </div>

                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.explanation') }}
                                            </div>

                                            <div class="record-inner-value font-semibold wrap-break-word">
                                                {{ $this->dictionaryLabel($immunization, 'explanation.reasons.0') }}
                                            </div>
                                        </div>

                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.was_performed') }}
                                            </div>

                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($immunization, 'notGiven') ? 'Ні' : 'Так' }}
                                            </div>
                                        </div>
                                    </div>

                                    <div class="min-w-0 space-y-2.5">
                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.reactions') }}
                                            </div>

                                            <div class="record-inner-value">
                                                {{ data_get($immunization, 'reactions.0.detail.displayValue', data_get($immunization, 'reactions.0.displayValue', '—')) }}
                                            </div>
                                        </div>

                                        <div class="min-w-0">
                                            <div class="record-inner-label text-2xs">
                                                {{ __('immunizations.date_time_performed') }}
                                            </div>

                                            <div class="record-inner-value font-semibold">
                                                {{ data_get($immunization, 'date') }}
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-4 border-t border-gray-100 pt-4 dark:border-gray-700/50">
                                    <div class="record-inner-label mb-2 font-bold text-gray-900 dark:text-gray-100">
                                        {{ __('immunizations.vaccination_protocol') }}:
                                    </div>

                                    @php($protocol = data_get($immunization, 'vaccinationProtocols.0'))

                                    <div class="grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-3">
                                        <ul class="space-y-2.5">
                                            <li class="flex items-start gap-1.5 text-[13px] leading-tight">
                                                <span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                <div class="min-w-0">
                                                    <div class="mb-0 text-2xs text-gray-500 dark:text-gray-400">
                                                        {{ __('immunizations.target_diseases') }}:
                                                    </div>
                                                    <div class="font-semibold wrap-break-word text-gray-800 dark:text-gray-200">
                                                        {{ $this->dictionaryLabel($protocol, 'targetDiseases.0', $immunization) }}
                                                    </div>
                                                </div>
                                            </li>

                                            <li class="flex items-start gap-1.5 text-[13px] leading-tight">
                                                <span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                <div class="min-w-0">
                                                    <div class="mb-0 text-2xs text-gray-500 dark:text-gray-400">
                                                        {{ __('immunizations.protocol_author') }}:
                                                    </div>
                                                    <div class="text-[11px] font-semibold tracking-wide wrap-break-word text-gray-800 uppercase dark:text-gray-200">
                                                        {{ $this->dictionaryLabel($protocol, 'authority', $immunization) }}
                                                    </div>
                                                </div>
                                            </li>
                                        </ul>

                                        <ul class="space-y-2.5">
                                            <li class="flex items-start gap-1.5 text-[13px] leading-tight">
                                                <span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                <div class="min-w-0">
                                                    <div class="mb-0 text-2xs text-gray-500 dark:text-gray-400">
                                                        {{ __('immunizations.dose_sequence') }}:
                                                    </div>
                                                    <div class="font-semibold text-gray-800 dark:text-gray-200">
                                                        {{ data_get($protocol, 'doseSequence') ?? '-' }}
                                                    </div>
                                                </div>
                                            </li>

                                            <li class="flex items-start gap-1.5 text-[13px] leading-tight">
                                                <span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                <div class="min-w-0">
                                                    <div class="mb-0 text-2xs text-gray-500 dark:text-gray-400">
                                                        {{ __('immunizations.series') }}:
                                                    </div>
                                                    <div class="font-semibold text-gray-800 dark:text-gray-200">
                                                        {{ data_get($protocol, 'series') ?? '-' }}
                                                    </div>
                                                </div>
                                            </li>
                                        </ul>

                                        <ul class="space-y-2.5">
                                            <li class="flex items-start gap-1.5 text-[13px] leading-tight">
                                                <span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                <div class="min-w-0">
                                                    <div class="mb-0 text-2xs text-gray-500 dark:text-gray-400">
                                                        {{ __('immunizations.series_of_doses_by_protocol') }}:
                                                    </div>
                                                    <div class="font-semibold text-gray-800 dark:text-gray-200">
                                                        {{ data_get($protocol, 'seriesDoses') ?? '-' }}
                                                    </div>
                                                </div>
                                            </li>

                                            <li class="flex items-start gap-1.5 text-[13px] leading-tight">
                                                <span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                <div class="min-w-0">
                                                    <div class="mb-0 text-2xs text-gray-500 dark:text-gray-400">
                                                        {{ __('immunizations.protocol_description') }}:
                                                    </div>
                                                    <div class="font-semibold wrap-break-word text-gray-800 dark:text-gray-200">
                                                        {{ data_get($protocol, 'description') ?? '-' }}
                                                    </div>
                                                </div>
                                            </li>
                                        </ul>
                                    </div>
                                </div>
                            </div>

                            <div class="record-inner-id-col">
                                <div class="min-w-0">
                                    <div class="record-inner-label">{{ __('forms.ehealth_id') }}</div>

                                    <div class="record-inner-id-value">{{ data_get($immunization, 'uuid', '—') }}</div>
                                </div>

                                <div class="min-w-0">
                                    <div class="record-inner-label">{{ __('medical-events.medical_record_id') }}</div>

                                    <div class="record-inner-id-value">
                                        {{ data_get($immunization, 'context.identifier.value', '—') }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @empty
                    <x-nothing-found :description="null" />
                @endforelse
            </div>
            <div class="mt-8">{{ $this->paginatedImmunizations->links() }}</div>
        </div>
    </div>

    @include('livewire.encounter-package.encounter-cancellation')
</x-layouts.patient>
