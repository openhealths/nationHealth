@use('App\Enums\ClinicalImpression\Status')
@use('App\Models\MedicalEvents\Sql\Encounter')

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
                {{ __('encounters.new') }}
            </x-buttons.create>
        @endif

        <button type="button" class="button-primary-outline px-5 py-2 text-sm whitespace-nowrap">
            {{ __('patients.data_access') }}
        </button>

        <x-buttons.sync
            wire:click.prevent="sync"
            :batch-ids="$this->patientSyncBatchIds('clinical_impression')"
            :retry="$this->isSyncRetryable('clinical_impression')"
            :remote="$isEHealthSearch"
        />
    </x-slot>

    <div class="breadcrumb-form shift-content p-4">
        <div class="mt-6 w-full" x-data="{ showAdditionalParams: $wire.entangle('showAdditionalParams') }">
            <form wire:submit="search">
                <div class="mb-4 flex items-center gap-1 font-semibold text-gray-900 dark:text-gray-100">
                    @icon('search-outline', 'w-4.5 h-4.5')
                    <p>{{ __('clinical-impressions.search') }}</p>
                </div>

                <div class="form-row-3 mb-6" x-data="{ filterCode: $wire.entangle('filterCode') }">
                    <div class="form-group group">
                        <x-select2
                            modelPath="filterCode"
                            dictionaryName="eHealth/clinical_impression_patient_categories"
                            id="filterCode"
                            class="input-select peer w-full"
                        />

                        @error('filterCode')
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

                <div x-show="showAdditionalParams" x-transition x-cloak wire:key="clinical-impressions-search-filters">
                    <div class="form-row-3 mb-6">
                        <x-forms.combobox
                            :options="$encounters"
                            bind="filterEncounterId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('encounters.plural')"
                        />

                        <x-forms.combobox
                            :options="$episodes"
                            bind="filterEpisodeId"
                            bindValue="uuid"
                            bindParam="name"
                            allow-custom
                            :label="__('episodes.plural')"
                        />

                        <div class="form-group group">
                            <select
                                wire:model="filterStatus"
                                name="filterStatus"
                                id="filterStatus"
                                class="input-select peer w-full @error('filterStatus') input-error @enderror"
                            >
                                <option value="" selected>{{ __('forms.select') }}</option>
                                @foreach (Status::options() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <label for="filterStatus" class="label"> {{ __('forms.status.label') }} </label>

                            @error('filterStatus')
                                <p class="text-error mt-1 text-xs">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="form-row-3 mb-9">
                        <div class="form-group group">
                            <div
                                class="datepicker-wrapper"
                                x-data="{
                                    from: $wire.entangle('filterEffectiveDateFrom'),
                                    to: $wire.entangle('filterEffectiveDateTo'),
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
                                    id="filterEffectiveDateRange"
                                    class="daterangepicker-uk with-leading-icon input peer w-full @error('filterEffectiveDateFrom') input-error @enderror @error('filterEffectiveDateTo') input-error @enderror"
                                    placeholder=" "
                                    autocomplete="off"
                                />

                                <label for="filterEffectiveDateRange" class="wrapped-label">
                                    {{ __('clinical-impressions.filter_effective_date_range') }}
                                </label>

                                @error('filterEffectiveDateFrom')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror

                                @error('filterEffectiveDateTo')
                                    <p class="text-error text-xs">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </div>
                </div>
            </form>

            <div class="space-y-4">
                @forelse ($this->paginatedClinicalImpressions as $clinicalImpression)
                    <div class="record-inner-card">
                        <div class="record-inner-header">
                            <div class="record-inner-checkbox-col">
                                <input type="checkbox" class="default-checkbox h-5 w-5" />
                            </div>

                            <div class="record-inner-column flex-1">
                                <div class="record-inner-label">{{ __('clinical-impressions.code') }}</div>
                                <div class="record-inner-value text-[16px] font-semibold dark:text-gray-100">
                                    {{ $this->dictionaryLabel($clinicalImpression, 'code') }}
                                </div>
                            </div>

                            <div class="record-inner-column-bordered flex h-full w-full shrink-0 flex-col justify-center gap-1 md:w-36">
                                <div class="record-inner-label">{{ __('forms.status.label') }}</div>
                                <div>
                                    @php
                                        $status = Status::from(data_get($clinicalImpression, 'status'));
                                    @endphp
                                    <span @class([$status->color()])> {{ $status->label() ?? '-' }} </span>
                                </div>
                            </div>

                            <div class="record-inner-action-col">
                                <div class="relative flex justify-center">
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
                                            class="record-inner-action-btn"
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
                                                wire:click="view('{{ data_get($clinicalImpression, 'uuid') }}')"
                                                @click="close($refs.button)"
                                                class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                            >
                                                @icon('eye', 'w-5 h-5 text-gray-500')
                                                {{ __('forms.view_details') }}
                                            </button>

                                            @if ($status !== Status::ENTERED_IN_ERROR)
                                                <button
                                                    wire:click="openRecordCancellation('clinicalImpressions', '{{ data_get($clinicalImpression, 'uuid') }}')"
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
                        </div>

                        <div class="record-inner-body">
                            <div class="record-inner-grid-container">
                                <div class="[&>div]:min-w-0 [&_.record-inner-value]:wrap-break-word grid w-full grid-cols-2 gap-x-4 gap-y-4 xl:grid-cols-5">
                                    <div>
                                        <div class="record-inner-label">
                                            {{ __('clinical-impressions.inserted_at') }}
                                        </div>
                                        <div class="record-inner-value">
                                            {{ data_get($clinicalImpression, 'ehealthInsertedAt') ?? '-' }}
                                        </div>
                                    </div>
                                    <div>
                                        <div class="record-inner-label">
                                            {{ __('clinical-impressions.effective_period_start') }}
                                        </div>
                                        <div class="record-inner-value">
                                            {{ data_get($clinicalImpression, 'effectivePeriod.start') ?? '-' }}
                                        </div>
                                    </div>
                                    <div>
                                        <div class="record-inner-label">
                                            {{ __('clinical-impressions.effective_period_end') }}
                                        </div>
                                        <div class="record-inner-value">
                                            {{ data_get($clinicalImpression, 'effectivePeriod.end') ?? '-' }}
                                        </div>
                                    </div>
                                    <div>
                                        <div class="record-inner-label">{{ __('clinical-impressions.assessor') }}</div>
                                        <div class="record-inner-value">
                                            {{ data_get($clinicalImpression, 'assessor.displayValue') ?? '-' }}
                                        </div>
                                    </div>
                                    <div>
                                        <div class="record-inner-label">{{ __('clinical-impressions.summary') }}</div>
                                        <div class="record-inner-value">
                                            {{ data_get($clinicalImpression, 'summary') ?? '-' }}
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="record-inner-id-col">
                                <div class="min-w-0">
                                    <div class="record-inner-label">{{ __('forms.ehealth_id') }}</div>
                                    <div class="record-inner-id-value">{{ data_get($clinicalImpression, 'uuid') }}</div>
                                </div>
                                <div class="min-w-0">
                                    <div class="record-inner-label">{{ __('clinical-impressions.episode_id') }}</div>
                                    <div class="record-inner-id-value">
                                        @php
                                            $episodeValue = '';
                                            foreach (data_get($clinicalImpression, 'supportingInfo', []) as $info) {
                                                $typeCode = data_get($info, 'identifier.type.coding.0.code') ?? data_get($info, 'identifier.type.0.coding.0.code');
                                                if ($typeCode === 'episode_of_care') {
                                                    $episodeValue = data_get($info, 'identifier.value', '');
                                                    break;
                                                }
                                            }
                                        @endphp
                                        {{ $episodeValue ?: '-' }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @empty
                    <x-nothing-found :description="null" />
                @endforelse
            </div>

            <div class="mt-8">{{ $this->paginatedClinicalImpressions->links() }}</div>
        </div>
    </div>

    @include('livewire.encounter-package.encounter-cancellation')
</x-layouts.patient>
