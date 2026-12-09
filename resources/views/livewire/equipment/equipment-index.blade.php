@use('App\Enums\Equipment\Status')
@use('App\Enums\Equipment\AvailabilityStatus')
@use('App\Models\Equipment')
@use('App\Enums\JobStatus')
@use('Illuminate\Support\Carbon')

<div>
    <livewire:components.x-message :key="time()" />

    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('equipments.label') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
            @can('create', Equipment::class)
                <a
                    href="{{ route('equipment.create', [legalEntity()]) }}"
                    class="button-primary flex items-center gap-2"
                >
                    @icon('plus', 'w-4 h-4')
                    {{ __('equipments.new') }}
                </a>
            @endcan

            @can('sync', Equipment::class)
                <button
                    type="button"
                    wire:click="{{ !$this->isSync ? 'sync' : '' }}"
                    class="{{ $this->isSync ? 'button-sync-disabled' : 'button-sync' }} flex items-center gap-2 whitespace-nowrap"
                    {{ $this->isSync ? 'disabled' : '' }}
                >
                    @icon('refresh', 'w-4 h-4')
                    <span>{{ ($syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value) ? __('forms.sync_retry') : __('forms.synchronise_with_eHealth') }}</span>
                </button>
            @endcan
        </div>

        <x-slot name="navigation">
            <div class="-my-4 flex flex-col" x-data="{ showFilter: false }">
                {{-- Main search --}}
                <div class="w-full lg:w-96">
                    <label
                        for="searchByName"
                        class="mb-2 flex items-center gap-1 font-semibold text-gray-900 dark:text-white"
                    >
                        @icon('search-outline', 'w-4.5 h-4.5')
                        <span>{{ __('equipments.search') }}</span>
                    </label>

                    <div class="form-group group w-full">
                        <input
                            type="text"
                            id="searchByName"
                            placeholder=" "
                            class="input peer"
                            wire:model="searchByName"
                            autocomplete="off"
                        />
                        <label for="searchByName" class="label">
                            {{ __('forms.name') }}
                        </label>
                    </div>
                </div>

                {{-- Search buttons --}}
                <div class="mt-4 mb-6 flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap">
                    <button
                        type="button"
                        wire:click="search"
                        class="button-primary flex items-center justify-center gap-2"
                    >
                        @icon('search', 'w-4 h-4')
                        <span>{{ __('forms.search') }}</span>
                    </button>

                    <button
                        type="button"
                        wire:click="resetFilters"
                        class="button-primary-outline-red"
                    >
                        {{ __('forms.reset_all_filters') }}
                    </button>

                    <button
                        type="button"
                        @click="showFilter = ! showFilter"
                        :aria-expanded="showFilter"
                        class="button-minor flex items-center justify-center gap-2"
                    >
                        @icon('adjustments', 'w-4 h-4')
                        <span>{{ __('forms.additional_search_parameters') }}</span>
                    </button>
                </div>

                {{-- Additional filters --}}
                <div x-cloak x-show="showFilter" x-transition>
                    <div class="form-row-3">
                        {{-- Filter by equipment type --}}
                        <div class="form-group group">
                            <select
                                wire:model="typeFilter"
                                name="type"
                                id="type"
                                class="peer input-select"
                            >
                                <option value="">{{ __('forms.select') }}</option>

                                @foreach ($this->dictionaries['device_definition_classification_type'] as $key => $type)
                                    <option value="{{ $key }}">{{ $type }}</option>
                                @endforeach
                            </select>

                            <label for="type" class="label peer-valid:text-blue-600 peer-focus:text-blue-600">
                                {{ __('equipments.type_medical_device') }}
                            </label>

                            @error('typeFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by division --}}
                        <div class="form-group group">
                            <select
                                wire:model="divisionFilter"
                                name="divisionFilter"
                                id="divisionFilter"
                                class="peer input-select"
                            >
                                <option value="">{{ __('forms.select') }}</option>

                                @foreach ($divisions as $division)
                                    <option value="{{ $division['uuid'] }}">
                                        {{ $division['name'] }}
                                    </option>
                                @endforeach
                            </select>

                            <label for="divisionFilter" class="label peer-valid:text-blue-600 peer-focus:text-blue-600">
                                {{ __('forms.division_name') }}
                            </label>

                            @error('divisionFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by status --}}
                        <div class="form-group group">
                            <select
                                wire:model="statusFilter"
                                id="statusFilter"
                                class="peer input-select"
                            >
                                <option value="">{{ __('forms.select') }}</option>

                                @foreach (Status::searchableOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>

                            <label for="statusFilter" class="label">
                                {{ __('forms.status.label') }}
                            </label>

                            @error('statusFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by availability status --}}
                        <div class="form-group group">
                            <select
                                wire:model="availabilityStatusFilter"
                                id="availabilityStatusFilter"
                                class="peer input-select"
                            >
                                <option value="">{{ __('forms.select') }}</option>

                                @foreach (AvailabilityStatus::options() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>

                            <label for="availabilityStatusFilter" class="label">
                                {{ __('equipments.availability_status.label') }}
                            </label>

                            @error('availabilityStatusFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by device definition --}}
                        <x-forms.combobox
                            :options="dictionary()->deviceDefinitions()->comboboxOptions()"
                            bind="deviceDefinitionFilter"
                            bindValue="id"
                            bindParam="name"
                            :label="__('equipments.device_definition')"
                            :is-clearable="true"
                        />

                        {{-- Filter by inventory number --}}
                        <div class="form-group group">
                            <input
                                wire:model="inventoryNumberFilter"
                                type="text"
                                id="inventoryNumberFilter"
                                placeholder=" "
                                class="peer input"
                                autocomplete="off"
                            />

                            <label for="inventoryNumberFilter" class="label">
                                {{ __('equipments.inventory_number') }}
                            </label>

                            @error('inventoryNumberFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by model number --}}
                        <div class="form-group group">
                            <input
                                wire:model="modelNumberFilter"
                                type="text"
                                id="modelNumberFilter"
                                placeholder=" "
                                class="peer input"
                                autocomplete="off"
                            />

                            <label for="modelNumberFilter" class="label">
                                {{ __('equipments.model_number') }}
                            </label>

                            @error('modelNumberFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by manufacturer --}}
                        <div class="form-group group">
                            <input
                                wire:model="manufacturerFilter"
                                type="text"
                                id="manufacturerFilter"
                                placeholder=" "
                                class="peer input"
                                autocomplete="off"
                            />

                            <label for="manufacturerFilter" class="label">
                                {{ __('equipments.manufacturer') }}
                            </label>

                            @error('manufacturerFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by recorder --}}
                        <div class="form-group group">
                            <select
                                wire:model="recorderFilter"
                                id="recorderFilter"
                                class="peer input-select"
                            >
                                <option value="">{{ __('forms.select') }}</option>

                                @foreach ($this->recorders as $employee)
                                    <option value="{{ $employee->uuid }}">{{ $employee->fullName }}</option>
                                @endforeach
                            </select>

                            <label for="recorderFilter" class="label">
                                {{ __('equipments.recorded_by') }}
                            </label>

                            @error('recorderFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by serial number --}}
                        <div class="form-group group">
                            <input
                                wire:model="serialNumberFilter"
                                type="text"
                                id="serialNumberFilter"
                                placeholder=" "
                                class="peer input"
                                autocomplete="off"
                            />

                            <label for="serialNumberFilter" class="label">
                                {{ __('equipments.serial_number') }}
                            </label>

                            @error('serialNumberFilter')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Filter by creation period --}}
                        <div class="form-group group">
                            <div
                                class="datepicker-wrapper"
                                x-data="{
                                    from: $wire.entangle('createdFromFilter'),
                                    to: $wire.entangle('createdToFilter'),
                                }"
                                x-effect="if (!from && !to) $refs.input?._flatpickr?.clear(false)"
                            >
                                <input
                                    x-ref="input"
                                    id="equipmentCreatedRange"
                                    type="text"
                                    data-referral-date-range
                                    class="daterangepicker-uk with-leading-icon input peer w-full @error('createdFromFilter') input-error @enderror @error('createdToFilter') input-error @enderror"
                                    placeholder=" "
                                    autocomplete="off"
                                    :value="[from, to]
                                        .filter(Boolean)
                                        .map(date => /^\d{4}-\d{2}-\d{2}$/.test(date) ? date.split('-').reverse().join('.') : date)
                                        .join(' — ')"
                                    @date-range-change="
                                        from = $event.detail.from;
                                        to = $event.detail.to;
                                    "
                                />

                                <label for="equipmentCreatedRange" class="wrapped-label">
                                    {{ __('forms.created_at') }}
                                </label>
                            </div>

                            @error('createdFromFilter')
                                <p class="text-error text-xs">{{ $message }}</p>
                            @enderror

                            @error('createdToFilter')
                                <p class="text-error text-xs">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>
        </x-slot>
    </x-header-navigation>

    <div
        class="shift-content mt-8 flow-root pl-3.5"
        wire:key="equipments-table-page-{{ $equipments->total() }}-{{ $equipments->currentPage() }}"
    >
        <div class="max-w-7xl">
            @if ($equipments->isNotEmpty())
                <x-tables.index
                    :paginator="$equipments"
                    :columns="[
                        ['label' => __('forms.name'), 'class' => 'w-[13%]'],
                        ['label' => __('equipments.inventory_number'), 'class' => 'w-[9%]'],
                        ['label' => __('forms.type'), 'class' => 'w-[15%]'],
                        ['label' => __('forms.division_name'), 'class' => 'w-[13%]'],
                        ['label' => __('forms.created_at'), 'class' => 'w-[11%]'],
                        ['label' => __('forms.status.label'), 'class' => 'w-[15%]'],
                        ['label' => __('equipments.availability_status.label'), 'class' => 'w-[19%]'],
                        ['label' => __('forms.action'), 'class' => 'w-[5%]'],
                    ]"
                >
                    @foreach ($equipments as $equipment)
                        @php
                            $localEquipment = $this->isSearching ? $this->localEquipments->get($equipment->uuid) : $equipment;
                            $division = $this->isSearching ? $this->divisionsByUuid->get($equipment->divisionUuid) : $equipment->division;
                            $status = $this->isSearching ? Status::from($equipment->status) : $equipment->status;
                            $availability = $this->isSearching ? (filled($equipment->availabilityStatus) ? AvailabilityStatus::tryFrom($equipment->availabilityStatus) : null) : $equipment->availabilityStatus;
                            $names = $this->isSearching ? array_column($equipment->names, 'name') : $equipment->names->pluck('name')->all();
                            $insertedAt = $this->isSearching ? ($equipment->ehealthInsertedAt ? Carbon::parse($equipment->ehealthInsertedAt) : null) : ($equipment->ehealthInsertedAt ?? $equipment->createdAt);
                            $showActions = $localEquipment ? auth()->user()->canAny(['view', 'edit', 'updateStatus', 'updateAvailabilityStatus'], $localEquipment) : (filled($equipment->uuid) && auth()->user()->can('sync', Equipment::class));
                        @endphp

                        <tr wire:key="equipment-{{ $equipment->uuid ?? $equipment->id }}">
                            <td class="index-table-td-primary">
                                <ul>
                                    @foreach ($names as $name)
                                        <li>{{ $name }}</li>
                                    @endforeach
                                </ul>
                            </td>

                            <td>{{ $equipment->inventoryNumber ?? '-' }}</td>

                            <td>
                                {{ $this->dictionaries['device_definition_classification_type'][$equipment->type] ?? $equipment->type ?? '-' }}
                            </td>

                            <td>{{ $division?->name ?? '-' }}</td>

                            <td class="whitespace-nowrap!">
                                <span class="whitespace-nowrap">
                                    {{ $insertedAt?->format(config('app.date_format')) ?? '-' }}
                                </span>
                            </td>

                            <td>
                                <span class="inline-flex items-center whitespace-nowrap {{ $status->color() }}">
                                    {{ $status->label() }}
                                </span>
                            </td>

                            <td>
                                @if ($availability)
                                    <span class="inline-flex items-center whitespace-nowrap {{ $availability->color() }}">
                                        {{ $availability->label() }}
                                    </span>
                                @else
                                    -
                                @endif
                            </td>
                            <td class="index-table-td-actions">
                                @if ($showActions)
                                    <div class="relative flex justify-center">
                                        <div
                                            x-data="{ open: false }"
                                            @keydown.escape.prevent.stop="open = false"
                                            @click.outside="open = false"
                                            class="relative"
                                        >
                                            <button
                                                type="button"
                                                @click="open = !open"
                                                :aria-expanded="open"
                                                class="hover:text-primary cursor-pointer"
                                            >
                                                @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                            </button>

                                            <div
                                                x-show="open"
                                                x-cloak
                                                x-transition.origin.top.left
                                                wire:key="dropdown-{{ $equipment->uuid ?? $equipment->id }}-{{ $status->value }}"
                                                class="absolute right-0 z-50 mt-2 w-auto max-w-[20rem] min-w-40 rounded-md bg-white shadow-md"
                                            >
                                                @if ($localEquipment)
                                                    @can('view', $localEquipment)
                                                        <a
                                                            href="{{ route('equipment.view', [legalEntity(), $localEquipment->id]) }}"
                                                            class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50"
                                                        >
                                                            @icon('eye', 'w-5 h-5 text-gray-600')
                                                            {{ __('forms.view') }}
                                                        </a>
                                                    @endcan

                                                    @if ($status === Status::ACTIVE || $status === Status::INACTIVE)
                                                        @can('updateStatus', $localEquipment)
                                                            <a
                                                                href="#"
                                                                @click.prevent="$dispatch('open-update-status-modal', {
                                                                    uuid: @js($localEquipment->uuid),
                                                                    name: @js($names[0] ?? ''),
                                                                    status: @js($status->value),
                                                                    availabilityStatus: @js($availability?->value)
                                                                })"
                                                                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50"
                                                            >
                                                                @icon('edit', 'w-5 h-5 text-gray-600')
                                                                {{ __('equipments.update_status') }}
                                                            </a>
                                                        @endcan

                                                        @if ($status === Status::ACTIVE)
                                                            @can('updateAvailabilityStatus', $localEquipment)
                                                                <a
                                                                    href="#"
                                                                    @click.prevent="$dispatch('open-update-availability-status-modal', {
                                                                        uuid: @js($localEquipment->uuid),
                                                                        name: @js($names[0] ?? ''),
                                                                        status: @js($availability?->value)
                                                                    })"
                                                                    class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50"
                                                                >
                                                                    @icon('edit', 'w-5 h-5 text-gray-600')
                                                                    {{ __('equipments.update_availability_status') }}
                                                                </a>
                                                            @endcan
                                                        @endif
                                                    @else
                                                        @can('edit', $localEquipment)
                                                            <a
                                                                href="{{ route('equipment.edit', [legalEntity(), $localEquipment->id]) }}"
                                                                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50"
                                                            >
                                                                @icon('edit', 'w-5 h-5 text-gray-600')
                                                                {{ __('forms.edit') }}
                                                            </a>
                                                        @endcan
                                                    @endif
                                                @else
                                                    <button
                                                        type="button"
                                                        data-uuid="{{ $equipment->uuid }}"
                                                        @click="$wire.syncByUuid($el.dataset.uuid)"
                                                        class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50"
                                                    >
                                                        @icon('eye', 'w-5 h-5 text-gray-600')
                                                        {{ __('forms.view') }}
                                                    </button>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif
        </div>
    </div>

    @include('livewire.equipment.modals.update-status-modal')
    @include('livewire.equipment.modals.update-availability-modal')
</div>
