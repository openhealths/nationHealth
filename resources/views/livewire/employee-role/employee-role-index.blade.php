@use('App\Dto\Transform\LocalDateTime')
@use('App\Enums\EmployeeRole\Status')
@use('App\Enums\JobStatus')
@use('App\Models\EmployeeRole')

{{-- One deactivation dialog serves every row: a row opens it with its role id and label --}}
<div x-data="{ employeeRoleId: 0, employeeRoleLabel: '', pendingEmployeeRoleUuid: '' }">
    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('employee-roles.label') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start pl-4 sm:flex-row sm:flex-wrap sm:pl-0">
            @can('create', EmployeeRole::class)
                <x-buttons.create :href="route('employee-role.create', [legalEntity()])">
                    {{ __('employee-roles.new') }}
                </x-buttons.create>
            @endcan

            @can('sync', EmployeeRole::class)
                <x-buttons.sync
                    wire:click="sync"
                    :disabled="$this->isSync"
                    :retry="$syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value"
                />
            @endcan
        </div>

        <x-slot name="navigation">
            <div class="-mb-4 flex flex-col">
                <form wire:submit.prevent="search">
                    <div class="form-row-3 items-end">
                        <x-forms.combobox
                            :options="$this->employees"
                            bind="filterEmployeeId"
                            bindValue="uuid"
                            bindParam="label"
                            :label="__('employee-roles.search_by_employee')"
                            :is-clearable="true"
                        />

                        <x-forms.combobox
                            :options="$this->healthcareServices"
                            bind="filterHealthcareServiceId"
                            bindValue="uuid"
                            bindParam="label"
                            :label="__('employee-roles.healthcareServiceId')"
                            :is-clearable="true"
                        />

                        <x-forms.listbox
                            :options="Status::options()"
                            bind="filterStatus"
                            :label="__('forms.status.label')"
                            :is-clearable="true"
                        />
                    </div>

                    <div class="mt-6 mb-9 flex w-full flex-col gap-2 sm:flex-row">
                        <button type="submit" class="button-primary flex items-center gap-2">
                            @icon('search', 'w-4 h-4')
                            <span>{{ __('forms.search') }}</span>
                        </button>

                        <button
                            type="button"
                            wire:click="resetFilters"
                            @click="$dispatch('reset-comboboxes')"
                            class="button-primary-outline-red"
                        >
                            {{ __('forms.reset_all_filters') }}
                        </button>
                    </div>
                </form>
            </div>
        </x-slot>
    </x-header-navigation>

    <div
        class="shift-content mt-8 flow-root pl-3.5"
        wire:key="employee-roles-table-page-{{ $employeeRoles->total() }}-{{ $employeeRoles->currentPage() }}"
    >
        <div class="max-w-7xl">
            @if ($employeeRoles->isNotEmpty())
                <x-tables.index
                    :paginator="$employeeRoles"
                    :columns="[
                        ['label' => __('employees.doctor_full_name'), 'class' => 'w-1/5'],
                        ['label' => __('employee-roles.speciality_type'), 'class' => 'w-[15%]'],
                        ['label' => __('forms.divisions'), 'class' => 'w-[18%]'],
                        ['label' => __('forms.providing_condition'), 'class' => 'w-[15%]'],
                        ['label' => __('employee-roles.start_date'), 'class' => 'w-[10%]'],
                        ['label' => __('employee-roles.end_date'), 'class' => 'w-[10%]'],
                        ['label' => __('employee-roles.status'), 'class' => 'w-[13%]'],
                        ['label' => __('forms.action'), 'class' => 'w-[6%]'],
                    ]"
                >
                    @foreach ($employeeRoles as $employeeRole)
                        @php
                            // After a search the rows hold the found data: names come from the stored records, dates are UTC strings
                            if ($this->isEHealthSearch) {
                                $localRole = $this->localEmployeeRoles->get($employeeRole->uuid);
                                $employee = $this->employeesByUuid->get($employeeRole->employeeUuid);
                                $healthcareService = $this->healthcareServicesByUuid->get($employeeRole->healthcareServiceUuid);
                                $status = Status::from($employeeRole->status);
                                $startDate = LocalDateTime::toLocal($employeeRole->startDate)['date'];
                                $endDate = $employeeRole->endDate ? LocalDateTime::toLocal($employeeRole->endDate)['date'] : '';
                            } else {
                                $localRole = $employeeRole;
                                $employee = $employeeRole->employee;
                                $healthcareService = $employeeRole->healthcareService;
                                $status = $employeeRole->status;
                                $startDate = formatDisplayDate($employeeRole->startDate);
                                $endDate = formatDisplayDate($employeeRole->endDate);
                            }

                            $specialityLabel = dictionary()->basics()->descriptionAt('SPECIALITY_TYPE', $healthcareService?->specialityType, $healthcareService?->ehealthInsertedAt) ?? '-';
                        @endphp

                        <tr wire:key="{{ $employeeRole->uuid }}">
                            <td class="index-table-td-primary">{{ $employee?->fullName ?? '-' }}</td>
                            <td>{{ $specialityLabel }}</td>
                            <td>{{ $healthcareService?->division?->name ?? '-' }}</td>
                            <td>
                                {{ dictionary()->basics()->descriptionAt('PROVIDING_CONDITION', $healthcareService?->providingCondition, $healthcareService?->ehealthInsertedAt) ?? '-' }}
                            </td>
                            <td>{{ $startDate }}</td>
                            <td>{{ $endDate ?: '-' }}</td>
                            <td>
                                <span class="{{ $status->color() }}"> {{ $status->label() }} </span>
                            </td>
                            <td class="index-table-td-actions">
                                <div class="relative flex justify-center">
                                    <div
                                        x-data="{
                                            open: false,
                                            toggle() {
                                                this.open
                                                    ? this.close()
                                                    : (this.$refs.button.focus(), (this.open = true));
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
                                            class="hover:text-primary cursor-pointer"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                        </button>

                                        <div
                                            x-show="open"
                                            x-cloak
                                            x-ref="panel"
                                            x-transition.origin.top.left
                                            @click.outside="close($refs.button)"
                                            :id="$id('dropdown-button')"
                                            class="absolute right-0 z-50 mt-2 w-auto max-w-[20rem] min-w-40 rounded-md border border-gray-200 bg-white shadow-md dark:border-gray-600 dark:bg-gray-700"
                                        >
                                            @if ($localRole)
                                                @can('view', $localRole)
                                                    <a
                                                        href="{{ route('employee-role.view', [legalEntity(), $localRole->id]) }}"
                                                        class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                    >
                                                        @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                        {{ __('forms.view') }}
                                                    </a>
                                                @endcan

                                                {{-- After a search the stored record can lag behind the status found in eHealth --}}
                                                @if ($status === Status::ACTIVE)
                                                    @can('deactivate', $localRole)
                                                        <button
                                                            type="button"
                                                            data-id="{{ $localRole->getKey() }}"
                                                            data-label="{{ $employee?->fullName ?? '-' }} - {{ $specialityLabel }}"
                                                            @click.prevent="
                                                                pendingEmployeeRoleUuid = '';
                                                                employeeRoleLabel = $el.dataset.label;
                                                                employeeRoleId = Number($el.dataset.id);
                                                            "
                                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-red-600 last-of-type:rounded-b-md hover:bg-red-50 dark:text-red-400 dark:hover:bg-gray-600"
                                                        >
                                                            @icon('delete', 'w-5 h-5 text-red-600 dark:text-red-400')
                                                            {{ __('forms.deactivate') }}
                                                        </button>
                                                    @endcan
                                                @endif
                                            @else
                                                {{-- Each action first stores the found role, then goes on with the stored record --}}
                                                <button
                                                    type="button"
                                                    data-uuid="{{ $employeeRole->uuid }}"
                                                    @click="$wire.syncByUuid($el.dataset.uuid, true)"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                    {{ __('forms.view') }}
                                                </button>

                                                {{-- The confirmation opens once the role is stored, unless another role was chosen meanwhile --}}
                                                @if ($status === Status::ACTIVE)
                                                    @can('deactivate', EmployeeRole::class)
                                                        <button
                                                            type="button"
                                                            data-uuid="{{ $employeeRole->uuid }}"
                                                            data-label="{{ $employee?->fullName ?? '-' }} - {{ $specialityLabel }}"
                                                            @click="
                                                                const uuid = $el.dataset.uuid;
                                                                const label = $el.dataset.label;
                                                                pendingEmployeeRoleUuid = uuid;
                                                                const id = await $wire.syncByUuid(uuid);

                                                                if (pendingEmployeeRoleUuid === uuid) {
                                                                    employeeRoleLabel = label;
                                                                    employeeRoleId = id;
                                                                }
                                                            "
                                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-red-600 last-of-type:rounded-b-md hover:bg-red-50 dark:text-red-400 dark:hover:bg-gray-600"
                                                        >
                                                            @icon('delete', 'w-5 h-5 text-red-600 dark:text-red-400')
                                                            {{ __('forms.deactivate') }}
                                                        </button>
                                                    @endcan
                                                @endif
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif
        </div>
    </div>

    @include('livewire.employee-role.modals.deactivate-modal')

    <livewire:components.x-message :key="now()->timestamp" />
</div>
