@use('App\Enums\HealthcareService\Status')
@use('App\Enums\Status', 'CommonStatus')
@use('App\Enums\JobStatus')
@use('App\Models\HealthcareService')

<div
    x-data="{
        serviceId: 0,
        actionType: '',
        actionTitle: '',
        actionButtonText: '',
        textConfirmation: ''
    }"
>
    <livewire:components.x-message :key="now()->timestamp" />
    <x-forms.loading />

    <x-header-navigation :title="__('forms.services')">
        @can('create', HealthcareService::class)
            @include('livewire.division.healthcare-service.parts.choose-division')
        @endcan

        @can('sync', HealthcareService::class)
            <button
                type="button"
                wire:click="sync"
                class="{{ $this->isSync ? 'button-sync-disabled' : 'button-sync' }} flex items-center gap-2 whitespace-nowrap"
                @disabled($this->isSync)
            >
                @icon('refresh', 'w-4 h-4')
                <span>
                    {{ ($syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value) ? __('forms.sync_retry') : __('forms.synchronise_with_eHealth') }}
                </span>
            </button>
        @endcan
    </x-header-navigation>

    {{-- Filters --}}
    <div class="shift-content mt-10 flex flex-wrap items-end justify-between pl-2.5">
        <div class="ml-3.5 flex max-w-7xl grow flex-col gap-4">
            <div class="form-row-3 items-end">
                <x-forms.combobox
                    :options="$specialityTypes"
                    bind="filterSpecialityType"
                    :show-chevron="true"
                    :placeholder="__('forms.select')"
                    bindValue="code"
                    bindParam="name"
                    :label="__('healthcare-services.speciality_type')"
                />

                <x-forms.combobox
                    :options="$divisions"
                    bind="divisionFilter"
                    :show-chevron="true"
                    :placeholder="__('forms.select')"
                    bindValue="id"
                    bindParam="name"
                    :label="__('forms.division_name')"
                />

                <x-forms.listbox
                    :options="$dictionaries['HEALTHCARE_SERVICE_CATEGORIES'] ?? []"
                    bind="filterCategory"
                    :label="__('forms.category')"
                    :is-clearable="true"
                />

                <x-forms.multiselect
                    class="mb-3"
                    @reset-comboboxes.window="selected = []"
                    bind="status"
                    :options="[
                        Status::ACTIVE->value => Status::ACTIVE->label(),
                        Status::INACTIVE->value => Status::INACTIVE->label(),
                    ]"
                    label="{{ __('forms.status.label') }}"
                    placeholder="{{ __('forms.select') }}"
                />

                <x-forms.listbox
                    :options="$dictionaries['HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES'] ?? []"
                    bind="filterType"
                    :label="__('forms.type')"
                    :is-clearable="true"
                />

                <x-forms.listbox
                    :options="$dictionaries['PROVIDING_CONDITION'] ?? []"
                    bind="filterProvidingCondition"
                    :label="__('healthcare-services.providing_condition')"
                    :is-clearable="true"
                />
            </div>

            <div class="mb-9 flex gap-2">
                @can('viewAny', HealthcareService::class)
                    <button wire:click.prevent="search" class="button-primary flex items-center gap-2">
                        @icon('search', 'w-4 h-4')
                        <span>
                            {{ __('forms.search') }}
                        </span>
                    </button>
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
        </div>
    </div>

    <div class="shift-content mt-8 min-w-0 pl-3.5">
        <div class="max-w-7xl contain-layout">
            @if ($healthcareServices->isNotEmpty())
                @php
                    $labels = dictionary()->basics()->getMultipleFormatted($this->dictionaryNames, onlyActive: false)->toArray();
                @endphp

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
                    table-class="[&_td]:px-3! [&_th]:px-3!"
                    class="overflow-x-auto"
                >
                    @foreach ($healthcareServices as $service)
                        @php
                            $category = $service->category?->coding->first()?->code;
                            $type = $service->type?->coding->first()?->code;
                            $licenseStatus = $service->licensedHealthcareService['status'] ?? null;
                            $division = $service->division;
                        @endphp

                        <tr wire:key="healthcare-service-{{ $service->id }}">
                            <td class="index-table-td-primary">
                                {{ $service->uuid ?? '—' }}
                            </td>
                            <td>
                                {{ $labels['SPECIALITY_TYPE'][$service->specialityType] ?? ($service->specialityType ?? '—') }}
                            </td>
                            <td>
                                {{ $division->name }}
                                <span class="inline-block whitespace-nowrap {{ $division->status->color() }}">
                                    {{ $division->status->label() }}
                                </span>
                            </td>
                            <td>
                                {{ $labels['PROVIDING_CONDITION'][$service->providingCondition] ?? ($service->providingCondition ?? '—') }}
                            </td>
                            <td>
                                {{ $labels['HEALTHCARE_SERVICE_CATEGORIES'][$category] ?? ($category ?? '—') }}
                            </td>
                            <td>
                                {{ $labels['HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES'][$type] ?? ($type ?? '—') }}
                            </td>
                            <td>
                                @if (filled($licenseStatus))
                                    <span class="inline-block whitespace-nowrap {{ CommonStatus::tryFrom($licenseStatus)?->color() ?? 'badge-dark' }}">
                                        {{ CommonStatus::tryFrom($licenseStatus)?->label() ?? $licenseStatus }}
                                    </span>
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                <span class="inline-block whitespace-nowrap {{ $service->status === Status::DRAFT ? 'badge-dark' : CommonStatus::from($service->status->value)->color() }}">
                                    {{ $service->status->label() }}
                                </span>
                            </td>
                            <td class="index-table-td-actions">
                                @canany(['view', 'update', 'activate', 'deactivate', 'edit', 'delete'], $service)
                                    <div
                                        x-data="{ open: false }"
                                        x-id="['service-actions']"
                                        @keydown.escape.window="if (open) { open = false; $refs.trigger.focus() }"
                                        @focusin.window="if (open && !$refs.trigger.contains($event.target) && !$refs.panel.contains($event.target)) open = false"
                                        wire:key="actions-{{ $service->id }}-{{ $service->status->value }}"
                                    >
                                        <button
                                            type="button"
                                            x-ref="trigger"
                                            @click="open = !open; if (open) $nextTick(() => $refs.panel.querySelector('a, button')?.focus())"
                                            :aria-expanded="open"
                                            :aria-controls="$id('service-actions')"
                                            aria-label="{{ __('forms.action') }}"
                                            class="hover:text-primary cursor-pointer"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action size-6')
                                        </button>
                                        <div
                                            :hidden="!open"
                                            x-cloak
                                            x-ref="panel"
                                            x-anchor.fixed.bottom-end.offset.4="$refs.trigger"
                                            :id="$id('service-actions')"
                                            @click.outside="if (!$refs.trigger.contains($event.target)) open = false"
                                            @click="open = false"
                                            class="dropdown-menu mt-0! w-max min-w-40 max-w-[calc(100vw-2rem)] rounded-md! py-0! shadow-md!"
                                        >
                                            @if ($service->status !== Status::DRAFT || !auth()->user()->canAny(['edit', 'delete'], $service))
                                                @can('view', $service)
                                                    <a href="{{ route('healthcare-services.show', [legalEntity(), $division, $service->getKey()]) }}" class="dropdown-item">
                                                        @icon('eye', 'size-5')
                                                        {{ __('forms.view') }}
                                                    </a>
                                                @endcan
                                            @endif
                                            @if ($service->status === Status::ACTIVE)
                                                <a
                                                    @can('update', $service)
                                                        href="{{ route('healthcare-services.update', [legalEntity(), $division, $service->getKey()]) }}"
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
                                            @can('edit', $service)
                                                <a href="{{ route('healthcare-services.edit', [legalEntity(), $division, $service->getKey()]) }}" class="dropdown-item">
                                                    @icon('edit', 'size-5')
                                                    {{ __('healthcare-services.continue') }}
                                                </a>
                                            @endcan
                                            @can('delete', $service)
                                                <button type="button" @click="$wire.delete({{ $service->getKey() }})" class="dropdown-item dropdown-delete border-t border-gray-200 text-red-600! dark:border-gray-600 dark:text-red-400!">
                                                    @icon('delete', 'size-5')
                                                    {{ __('healthcare-services.delete') }}
                                                </button>
                                            @endcan

                                            @if ($service->status === Status::INACTIVE && $division->status === CommonStatus::ACTIVE)
                                                <button
                                                    type="button"
                                                    @disabled(auth()->user()->cannot('activate', $service))
                                                    @click="
                                                        serviceId = {{ $service->getKey() }};
                                                        actionType = 'activate';
                                                        actionTitle = @js(__('healthcare-services.modals.activate.title'));
                                                        actionButtonText = @js(__('forms.activate'));
                                                        textConfirmation = @js(__('healthcare-services.modals.activate.confirmation_text'));
                                                    "
                                                    class="dropdown-item disabled:cursor-not-allowed! border-t border-gray-200 text-green-600! hover:bg-green-50 dark:border-gray-600 dark:text-green-400! dark:hover:bg-gray-600"
                                                >
                                                    @icon('check-circle', 'size-5 [&_path]:stroke-current')
                                                    {{ __('healthcare-services.activate_service') }}
                                                </button>
                                            @endif

                                            @if ($service->status === Status::ACTIVE)
                                                <button
                                                    type="button"
                                                    @disabled(auth()->user()->cannot('deactivate', $service))
                                                    @click="
                                                        serviceId = {{ $service->getKey() }};
                                                        actionType = 'deactivate';
                                                        actionTitle = @js(__('healthcare-services.modals.deactivate.title'));
                                                        actionButtonText = @js(__('forms.deactivate'));
                                                        textConfirmation = @js(__('healthcare-services.modals.deactivate.confirmation_text'));
                                                    "
                                                    class="dropdown-item disabled:cursor-not-allowed! dropdown-delete border-t border-gray-200 text-red-600! dark:border-gray-600 dark:text-red-400!"
                                                >
                                                    @icon('delete', 'size-5')
                                                    {{ __('forms.deactivate') }}
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                @endcanany
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif

            @if ($healthcareServices->hasPages())
                <div class="pagination">
                    {{ $healthcareServices->links() }}
                </div>
            @endif
        </div>
    </div>

    @include('livewire.division.healthcare-service.modal.confirmation-modal')
</div>
