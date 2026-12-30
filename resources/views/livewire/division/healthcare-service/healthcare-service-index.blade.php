@use('App\Enums\HealthcareService\Status', 'HealthcareServiceStatus')
@use('App\Enums\Status')
@use('App\Models\HealthcareService')

<div x-data="{ serviceId: 0, actionType: '' }">
    <livewire:components.x-message :key="now()->timestamp" />

    <x-header-navigation :title="__('forms.services')">
        @can('create', HealthcareService::class)
            <x-forms.checkbox-dropdown
                :options="$this->divisionOptions"
                option-text="healthcare-services.for_division"
                :button="__('healthcare-services.add')"
                :submit="__('healthcare-services.create_service')"
                x-on:submit-selection="$wire.openCreatePage($event.detail)"
            />
        @endcan

        @can('sync', HealthcareService::class)
            <x-buttons.sync
                wire:click="sync"
                :disabled="$this->isSync"
                :retry="$this->isSyncResumable"
                :entities="$this->pendingSyncEntities"
                :remote="$isEHealthSearch"
            />
        @endcan
    </x-header-navigation>

    {{-- Filters --}}
    <div class="shift-content mt-12 flex flex-wrap items-end justify-between pl-2.5">
        <form wire:submit="search" class="ml-3.5 flex max-w-7xl grow flex-col gap-4">
            <div class="form-row-3 items-end">
                <x-forms.combobox
                    :options="$specialityTypes"
                    bind="filterSpecialityType"
                    bindValue="code"
                    bindParam="name"
                    :label="__('healthcare-services.speciality_type')"
                    :is-clearable="true"
                />

                <x-forms.combobox
                    :options="$this->divisions"
                    bind="filterDivision"
                    bindValue="id"
                    bindParam="name"
                    :label="__('forms.division_name')"
                    :is-clearable="true"
                />

                <x-forms.listbox
                    :options="$this->dictionaries['HEALTHCARE_SERVICE_CATEGORIES']"
                    bind="filterCategory"
                    :label="__('forms.category')"
                    :is-clearable="true"
                />

                <x-forms.listbox
                    :options="HealthcareServiceStatus::searchableOptions()"
                    bind="filterStatus"
                    :label="__('forms.status.label')"
                    :is-clearable="true"
                />

                <x-forms.listbox
                    :options="$this->dictionaries['HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES']"
                    bind="filterType"
                    :label="__('forms.type')"
                    :is-clearable="true"
                />

                <x-forms.listbox
                    :options="$this->dictionaries['PROVIDING_CONDITION']"
                    bind="filterProvidingCondition"
                    :label="__('healthcare-services.providing_condition')"
                    :is-clearable="true"
                />
            </div>

            <div class="mb-9 flex gap-2">
                @can('viewAny', HealthcareService::class)
                    <x-buttons.search />
                    <button
                        type="button"
                        wire:click="resetFilters"
                        @click="$dispatch('reset-comboboxes')"
                        class="button-primary-outline-red"
                    >
                        {{ __('forms.reset_all_filters') }}
                    </button>
                @endcan
            </div>
        </form>
    </div>

    <div class="shift-content mt-8 min-w-0 pl-3.5">
        <div class="max-w-7xl contain-layout">
            @if (!empty($healthcareServices->items()))
                <x-tables.index
                    :columns="[
                        ['label' => __('forms.ehealth_id'), 'class' => 'w-[13%]'],
                        ['label' => __('healthcare-services.speciality_type')],
                        ['label' => __('forms.division_name')],
                        ['label' => __('healthcare-services.providing_condition')],
                        ['label' => __('forms.category')],
                        ['label' => __('forms.type')],
                        ['label' => __('healthcare-services.license_status')],
                        ['label' => __('healthcare-services.status')],
                        ['label' => __('forms.action'), 'class' => 'w-16'],
                    ]"
                    class="overflow-x-auto"
                >
                    @foreach ($healthcareServices as $service)
                        @php
                            // A search shows the data eHealth returned, while the actions work on the stored record and its division
                            $localService = $this->isEHealthSearch ? $this->localHealthcareServices->get($service->uuid) : $service;
                            $division = $this->isEHealthSearch ? $this->divisionsByUuid->get($service->divisionUuid) : $service->division;
                            $status = $this->isEHealthSearch ? HealthcareServiceStatus::from($service->status) : $service->status;
                            // An action on a service that isn't stored yet stores it first, which is a synchronization of it
                            $showActions = $localService
                                ? auth()->user()->canAny(['view', 'update', 'activate', 'deactivate', 'edit', 'delete'], $localService)
                                : auth()->user()->can('syncByUuid', HealthcareService::class);
                        @endphp

                        {{-- A draft has no uuid, and a service found in eHealth has no local id --}}
                        <tr wire:key="healthcare-service-{{ $service->uuid ?? $service->id }}">
                            <td class="index-table-td-primary">{{ $service->uuid ?? '-' }}</td>
                            <td>
                                {{ dictionary()->basics()->descriptionAt('SPECIALITY_TYPE', $service->specialityType, $service->ehealthInsertedAt) ?? '-' }}
                            </td>
                            <td>
                                @if ($division)
                                    {{ $division->name }}
                                    <span class="inline-block whitespace-nowrap {{ $division->status->color() }}">
                                        {{ $division->status->label() }}
                                    </span>
                                @else
                                    -
                                @endif
                            </td>
                            <td>
                                {{ dictionary()->basics()->descriptionAt('PROVIDING_CONDITION', $service->providingCondition, $service->ehealthInsertedAt) ?? '-' }}
                            </td>
                            <td>
                                {{ dictionary()->basics()->descriptionAt('HEALTHCARE_SERVICE_CATEGORIES', $service->categoryCode, $service->ehealthInsertedAt) ?? '-' }}
                            </td>
                            <td>
                                {{ dictionary()->basics()->descriptionAt('HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES', $service->typeCode, $service->ehealthInsertedAt) ?? '-' }}
                            </td>
                            <td>
                                @if (filled($service->licenseStatus))
                                    <span class="inline-block whitespace-nowrap {{ Status::tryFrom($service->licenseStatus)?->color() ?? 'badge-dark' }}">
                                        {{ Status::tryFrom($service->licenseStatus)?->label() ?? $service->licenseStatus }}
                                    </span>
                                @else
                                    -
                                @endif
                            </td>
                            <td>
                                <span class="inline-block whitespace-nowrap {{ $status->color() }}">
                                    {{ $status->label() }}
                                </span>
                            </td>
                            <td class="index-table-td-actions">
                                @if ($showActions)
                                    <div
                                        x-data="{ open: false }"
                                        x-id="['service-actions']"
                                        @keydown.escape.window="
                                            if (open) {
                                                open = false;
                                                $refs.trigger.focus();
                                            }
                                        "
                                        @focusin.window="
                                            open =
                                                open &&
                                                ($refs.trigger.contains($event.target) ||
                                                    $refs.panel.contains($event.target))
                                        "
                                        wire:key="actions-{{ $service->uuid ?? $service->id }}-{{ $localService?->status->value }}"
                                    >
                                        <button
                                            type="button"
                                            x-ref="trigger"
                                            @click="
                                                open = ! open;
                                                if (open)
                                                    $nextTick(() => $refs.panel.querySelector('a, button')?.focus());
                                            "
                                            :aria-expanded="open"
                                            :aria-controls="$id('service-actions')"
                                            aria-label="{{ __('forms.action') }}"
                                            class="hover:text-primary cursor-pointer"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action size-6')
                                        </button>
                                        <div
                                            :hidden="! open"
                                            x-cloak
                                            x-ref="panel"
                                            x-anchor.fixed.bottom-end.offset.4="$refs.trigger"
                                            :id="$id('service-actions')"
                                            @click.outside="if (! $refs.trigger.contains($event.target)) open = false;"
                                            @click="open = false"
                                            class="dropdown-menu mt-0! w-max max-w-[calc(100vw-2rem)] min-w-40 rounded-md! py-0! shadow-md!"
                                        >
                                            @if ($localService)
                                                @if ($localService->status !== HealthcareServiceStatus::DRAFT || !auth()->user()->canAny(['edit', 'delete'], $localService))
                                                    @can('view', $localService)
                                                        <a
                                                            href="{{ route('healthcare-services.show', [legalEntity(), $localService->division, $localService->getKey()]) }}"
                                                            class="dropdown-item"
                                                        >
                                                            @icon('eye', 'size-5')
                                                            {{ __('forms.view') }}
                                                        </a>
                                                    @endcan
                                                @endif
                                                @if ($localService->status === HealthcareServiceStatus::ACTIVE)
                                                    <a
                                                        @can('update', $localService)
                                                            href="{{ route('healthcare-services.update', [legalEntity(), $localService->division, $localService->getKey()]) }}"
                                                        @else
                                                            aria-disabled="true"
                                                            role="link"
                                                        @endcan
                                                        class="dropdown-item aria-disabled:cursor-not-allowed! aria-disabled:opacity-60"
                                                    >
                                                        @icon('edit', 'size-5')
                                                        {{ __('forms.edit') }}
                                                    </a>
                                                @endif
                                                @can('edit', $localService)
                                                    <a
                                                        href="{{ route('healthcare-services.edit', [legalEntity(), $localService->division, $localService->getKey()]) }}"
                                                        class="dropdown-item"
                                                    >
                                                        @icon('edit', 'size-5')
                                                        {{ __('healthcare-services.continue') }}
                                                    </a>
                                                @endcan
                                                @can('delete', $localService)
                                                    <button
                                                        type="button"
                                                        @click="
                                                            serviceId = {{ $localService->getKey() }};
                                                            actionType = 'delete';
                                                        "
                                                        class="dropdown-item dropdown-delete border-t border-gray-200 text-red-600! dark:border-gray-600 dark:text-red-400!"
                                                    >
                                                        @icon('delete', 'size-5')
                                                        {{ __('healthcare-services.delete') }}
                                                    </button>
                                                @endcan

                                                @if ($localService->status === HealthcareServiceStatus::INACTIVE && $localService->division->status === Status::ACTIVE)
                                                    <button
                                                        type="button"
                                                        @disabled(auth()->user()->cannot('activate', $localService))
                                                        @click="
                                                            serviceId = {{ $localService->getKey() }};
                                                            actionType = 'activate';
                                                        "
                                                        class="dropdown-item border-t border-gray-200 text-green-600! hover:bg-green-50 disabled:cursor-not-allowed! disabled:opacity-60 dark:border-gray-600 dark:text-green-400! dark:hover:bg-gray-600"
                                                    >
                                                        @icon('check-circle', 'size-5')
                                                        {{ __('healthcare-services.activate_service') }}
                                                    </button>
                                                @endif

                                                @if ($localService->status === HealthcareServiceStatus::ACTIVE)
                                                    <button
                                                        type="button"
                                                        @disabled(auth()->user()->cannot('deactivate', $localService))
                                                        @click="
                                                            serviceId = {{ $localService->getKey() }};
                                                            actionType = 'deactivate';
                                                        "
                                                        class="dropdown-item dropdown-delete border-t border-gray-200 text-red-600! disabled:cursor-not-allowed! disabled:opacity-60 dark:border-gray-600 dark:text-red-400!"
                                                    >
                                                        @icon('delete', 'size-5')
                                                        {{ __('forms.deactivate') }}
                                                    </button>
                                                @endif
                                            @else
                                                {{-- Each action first stores the service found in eHealth, then goes on with the stored record --}}
                                                <button
                                                    type="button"
                                                    data-uuid="{{ $service->uuid }}"
                                                    @click="$wire.syncByUuid($el.dataset.uuid, 'show')"
                                                    class="dropdown-item"
                                                >
                                                    @icon('eye', 'size-5')
                                                    {{ __('forms.view') }}
                                                </button>

                                                @if ($status === HealthcareServiceStatus::ACTIVE)
                                                    <button
                                                        type="button"
                                                        data-uuid="{{ $service->uuid }}"
                                                        @click="$wire.syncByUuid($el.dataset.uuid, 'update')"
                                                        class="dropdown-item"
                                                    >
                                                        @icon('edit', 'size-5')
                                                        {{ __('forms.edit') }}
                                                    </button>
                                                @endif

                                                {{-- The confirmation opens once the service is stored and its id is known --}}
                                                @if ($status === HealthcareServiceStatus::INACTIVE && $division?->status === Status::ACTIVE)
                                                    <button
                                                        type="button"
                                                        data-uuid="{{ $service->uuid }}"
                                                        @click="
                                                            actionType = 'activate';
                                                            serviceId = await $wire.syncByUuid($el.dataset.uuid);
                                                        "
                                                        class="dropdown-item border-t border-gray-200 text-green-600! hover:bg-green-50 dark:border-gray-600 dark:text-green-400! dark:hover:bg-gray-600"
                                                    >
                                                        @icon('check-circle', 'size-5')
                                                        {{ __('healthcare-services.activate_service') }}
                                                    </button>
                                                @endif

                                                @if ($status === HealthcareServiceStatus::ACTIVE)
                                                    <button
                                                        type="button"
                                                        data-uuid="{{ $service->uuid }}"
                                                        @click="
                                                            actionType = 'deactivate';
                                                            serviceId = await $wire.syncByUuid($el.dataset.uuid);
                                                        "
                                                        class="dropdown-item dropdown-delete border-t border-gray-200 text-red-600! dark:border-gray-600 dark:text-red-400!"
                                                    >
                                                        @icon('delete', 'size-5')
                                                        {{ __('forms.deactivate') }}
                                                    </button>
                                                @endif
                                            @endif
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

            @if ($healthcareServices->hasPages())
                <div class="pagination">{{ $healthcareServices->links() }}</div>
            @endif
        </div>
    </div>

    @include('livewire.division.healthcare-service.modal.confirmation-modal')
</div>
