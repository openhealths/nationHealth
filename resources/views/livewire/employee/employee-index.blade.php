@use('App\Enums\Status')
@use('App\Enums\User\Role')
@use('App\Enums\JobStatus')
@use('App\Enums\Party\VerificationDirection')
@use('App\Enums\Party\VerificationStatus')
@use('App\Models\Employee\Employee')
@use('App\Models\Employee\EmployeeRequest')

<div>
    <livewire:components.x-message :key="(string) str()->uuid()" />
    @php
        $currentUser = auth()->user();
        // We cache the hospital ID so as not to call the legalEntity() function 100 times in a loop
        $currentLegalEntityId = legalEntity()->id;

        $isElevated = $currentUser->hasAllowedRole([Role::ADMIN, Role::HR, Role::OWNER, Role::PHARMACY_OWNER])
            || $currentUser->hasRole([
                Role::ADMIN->value,
                Role::HR->value,
                Role::OWNER->value,
                Role::PHARMACY_OWNER->value,
            ]);
        $canDeactivateElevated = $isElevated;

        // Cache access rights with an array.
        // ADMIN/HR/OWNER/PHARMACY_OWNER are elevated even when eHealth scopes omit employee:write/details/deactivate.
        $permissions = [
            'employee_view' => $currentUser->can('employee:details') || $isElevated,
            'employee_write' => $currentUser->can('employee:write') || $isElevated,
            'employee_deactivate' => $currentUser->can('employee:deactivate') || $canDeactivateElevated,
            'employee_admin_hr' => $isElevated,
            'request_view' => $currentUser->can('employee_request:read') || $isElevated,
            'request_write' => $currentUser->can('employee_request:write') || $isElevated,
            'request_delete' => $currentUser->can('employee_request:write') || $isElevated,
        ];

        $statusOptions = $this->statusFilterOptions();
    @endphp

    <x-header-navigation class="items-start" x-data="{ showFilter: false }">
        <x-slot name="title">{{ __('forms.employees') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
            @can('create', EmployeeRequest::class)
                <x-buttons.create :href="route('employee-request.create', ['legalEntity' => $currentLegalEntityId])">
                    {{ __('forms.new_employee') }}
                </x-buttons.create>
            @endcan

            @can('sync', Employee::class)
                <x-buttons.sync
                    wire:click="sync"
                    :disabled="$this->isSync"
                    :retry="$syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value"
                />
            @endcan
        </div>

        <x-slot name="navigation">
            <div class="-my-4 flex flex-col">
                <form wire:submit.prevent="applyFilters">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div class="flex w-full flex-col items-stretch gap-2 lg:flex-row lg:items-end lg:gap-4">
                            <div class="w-full lg:w-96">
                                <x-forms.form-group>
                                    <x-slot name="label">
                                        <label
                                            for="employee_search"
                                            class="mb-2 block flex items-center gap-1 text-sm font-medium text-gray-900 dark:text-white"
                                        >
                                            <svg
                                                class="h-4 w-4 text-gray-500 dark:text-gray-400"
                                                aria-hidden="true"
                                                xmlns="http://www.w3.org/2000/svg"
                                                fill="none"
                                                viewBox="0 0 20 20"
                                            >
                                                <path
                                                    stroke="currentColor"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    stroke-width="2"
                                                    d="m19 19-4-4m0-7A7 7 0 1 1 1 8a7 7 0 0 1 14 0Z"
                                                />
                                            </svg>
                                            <span>{{ __('forms.employee_search') }}</span>
                                        </label>
                                    </x-slot>
                                    <x-slot name="input">
                                        <div class="form-group group w-full">
                                            <input
                                                type="text"
                                                id="employee_search"
                                                placeholder=" "
                                                class="input peer"
                                                wire:model.defer="search"
                                                autocomplete="off"
                                            />
                                            <label for="employee_search" class="label">ПІБ</label>
                                        </div>
                                    </x-slot>
                                </x-forms.form-group>
                            </div>
                            <x-buttons.additional-filters
                                class="w-full justify-center self-stretch lg:mb-3 lg:w-auto lg:self-auto"
                                @click="showFilter = ! showFilter"
                                x-bind:aria-expanded="showFilter.toString()"
                                aria-controls="employee-filters"
                            />
                        </div>

                        <div class="my-4 flex w-full flex-col gap-2 sm:flex-row">
                            <button type="submit" class="button-primary flex items-center gap-2">
                                @icon('search', 'w-4 h-4')
                                <span>{{ __('forms.search') }}</span>
                            </button>

                            <button type="button" wire:click="resetFilters" class="button-primary-outline-red">
                                {{ __('forms.reset_all_filters') }}
                            </button>
                        </div>

                        <div id="employee-filters" x-cloak x-show="showFilter" x-transition class="w-full">
                            <div class="form-row-3">
                                <div class="form-group">
                                    <input
                                        wire:model.defer="filter.phone"
                                        wire:keydown.enter="applyFilters"
                                        type="tel"
                                        placeholder=" "
                                        class="peer input with-leading-icon text-gray-500"
                                        x-mask="+380999999999"
                                        id="filter_phone"
                                    />
                                    @icon('tabler-phone', 'pointer-events-none absolute top-2.5 left-2 size-5 text-gray-500 dark:text-gray-400')
                                    <label for="filter_phone" class="label pl-10"> {{ __('forms.phone') }} </label>
                                </div>
                                <div class="form-group group">
                                    <input
                                        wire:model.defer="filter.email"
                                        wire:keydown.enter="applyFilters"
                                        name="filter_email"
                                        id="filter_email"
                                        class="input peer"
                                        placeholder=" "
                                        autocomplete="off"
                                    />
                                    <label for="filter_email" class="label"> {{ __('forms.email') }} </label>
                                </div>
                                @if ($permissions['employee_admin_hr'])
                                    <div class="form-group group">
                                        <input
                                            wire:model.defer="filter.tax_id"
                                            wire:keydown.enter="applyFilters"
                                            name="filter_tax_id"
                                            id="filter_tax_id"
                                            class="input peer"
                                            placeholder=" "
                                            autocomplete="off"
                                        />
                                        <label for="filter_tax_id" class="label"> {{ __('forms.rnokpp') }} </label>
                                    </div>
                                @endif
                            </div>
                            <div class="form-row-3">
                                <div class="form-group group">
                                    <select
                                        wire:model.defer="filter.role"
                                        wire:keydown.enter="applyFilters"
                                        id="filter_role"
                                        class="input-select peer"
                                    >
                                        <option value="">{{ __('forms.all') }}</option>
                                        @foreach ($dictionaries['EMPLOYEE_TYPE'] ?? [] as $key => $value)
                                            <option value="{{ $key }}">{{ $value }}</option>
                                        @endforeach
                                    </select>
                                    <label for="filter_role" class="label"> {{ __('forms.employee_type') }} </label>
                                </div>
                                <div class="form-group group">
                                    <select
                                        wire:model.defer="filter.position"
                                        wire:keydown.enter="applyFilters"
                                        id="filter_position"
                                        class="input-select peer"
                                    >
                                        <option value="">{{ __('forms.all') }}</option>
                                        @foreach ($dictionaries['POSITION'] ?? [] as $key => $value)
                                            <option value="{{ $key }}">{{ $value }}</option>
                                        @endforeach
                                    </select>
                                    <label for="filter_position" class="label"> {{ __('forms.position') }} </label>
                                </div>
                                <div class="form-group group">
                                    <select
                                        wire:model.defer="filter.division_id"
                                        wire:keydown.enter="applyFilters"
                                        name="filter_division"
                                        id="filter_division"
                                        class="input-select peer"
                                    >
                                        <option value="">{{ __('forms.all') }}</option>
                                        @foreach ($divisions ?? [] as $division)
                                            <option value="{{ $division['id'] }}">{{ $division['name'] }}</option>
                                        @endforeach
                                    </select>
                                    <label for="filter_division" class="label"> {{ __('forms.division_name') }} </label>
                                </div>
                            </div>
                            <div class="form-row-3">
                                <div class="form-group group">
                                    <x-forms.multiselect
                                        bind="status"
                                        :initial="$status"
                                        :options="$statusOptions"
                                        :label="__('employees.position_status')"
                                        placeholder="Оберіть статуси"
                                    />
                                </div>
                                @if ($permissions['employee_admin_hr'])
                                    <div class="form-group group">
                                        <select
                                            wire:model.defer="filter.verification_status"
                                            wire:keydown.enter="applyFilters"
                                            id="filter_verification_status"
                                            class="input-select peer"
                                        >
                                            <option value="">{{ __('forms.all_verification_statuses') }}</option>
                                            @foreach (VerificationStatus::OVERALL_STATUSES as $verificationStatus)
                                                <option value="{{ $verificationStatus->value }}">
                                                    {{ $dictionaries[VerificationStatus::DICTIONARY][$verificationStatus->value] ?? $verificationStatus->label() }}
                                                </option>
                                            @endforeach
                                        </select>
                                        <label for="filter_verification_status" class="label">
                                            {{ __('employees.overall_verification_status') }}
                                        </label>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </x-slot>
    </x-header-navigation>

    <x-section class="shift-content pl-3.5">
        <div class="employee-section-no-left-padding mt-6 space-y-6">
            <div class="table-container-responsive overflow-x-auto" style="max-width: 100%" wire:key="{{ $filterKey }}">
                @forelse ($parties as $party)
                    @php
                        $employees = $party->employees->where('legal_entity_id', $currentLegalEntityId);
                        $positions = $this->positionsForParty($party);

                        $hasAnyActionInTable = $positions->contains(function ($pos) use ($permissions) {
                            $status = $pos->status instanceof UnitEnum ? $pos->status->value : $pos->status;

                            return $permissions['employee_view']
                                   || $permissions['employee_write']
                                   || ($status === Status::APPROVED->value && $permissions['employee_deactivate']);
                        });
                    @endphp

                    <fieldset
                        class="mt-6 mb-16 max-w-[1280px] rounded-lg border border-gray-200 p-4 shadow sm:p-8 sm:pb-10 dark:border-gray-700 dark:bg-gray-800"
                        wire:key="party-{{ $party->id }}"
                    >
                        <legend class="legend">{{ $party->fullName }}</legend>

                        <div class="flex flex-col gap-4 text-sm lg:flex-row lg:items-start lg:justify-between">
                            <div class="min-w-0 space-y-3">
                                <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
                                    @if ($mobilePhone = $party->phones->firstWhere('type', 'MOBILE'))
                                        <a
                                            href="tel:{{ $mobilePhone->number }}"
                                            class="inline-flex items-center gap-2 hover:underline"
                                        >
                                            @icon('tabler-phone', 'size-5 shrink-0')
                                            {{ $mobilePhone->number }}
                                        </a>
                                    @endif
                                    @if ($permissions['employee_admin_hr'])
                                        @if ($party->taxId)
                                            <span class="inline-flex flex-wrap items-center gap-2">
                                                <strong>{{ __('forms.rnokpp') }}</strong>
                                                {{ $party->taxId }}
                                            </span>
                                        @endif
                                        @if ($party->verificationStatus)
                                            @php
                                                $partyVerification = VerificationStatus::tryFrom($party->verificationStatus);
                                            @endphp
                                            <span class="inline-flex flex-wrap items-center gap-2">
                                                <strong>{{ __('employees.overall_verification_status') }}</strong>
                                                <span class="{{ $partyVerification?->color() ?? 'badge-dark' }} inline-block whitespace-nowrap">
                                                    {{ $dictionaries[VerificationStatus::DICTIONARY][$party->verificationStatus] ?? ($partyVerification?->label() ?? $party->verificationStatus) }}
                                                </span>
                                            </span>
                                        @endif
                                    @endif
                                </div>

                                @if ($permissions['employee_admin_hr'])
                                    @php
                                        $verificationDetails = $this->partyVerificationDetails($party);
                                    @endphp
                                    <div x-data="{ showVerificationDetails: false }">
                                        <button
                                            type="button"
                                            class="cursor-pointer"
                                            aria-controls="employee-verification-details-{{ $party->id }}"
                                            x-bind:aria-expanded="showVerificationDetails.toString()"
                                            @click="showVerificationDetails = !showVerificationDetails"
                                        >
                                            <span x-show="!showVerificationDetails" class="inline-flex items-center gap-2 underline">
                                                @icon('eye', 'size-5 shrink-0')
                                                {{ __('employees.show_verification_details') }}
                                            </span>
                                            <span
                                                x-show="showVerificationDetails"
                                                x-cloak
                                                class="inline-flex items-center gap-2 underline"
                                            >
                                                @icon('eye-off', 'size-5 shrink-0')
                                                {{ __('employees.hide_verification_details') }}
                                            </span>
                                        </button>
                                        <dl
                                            id="employee-verification-details-{{ $party->id }}"
                                            x-show="showVerificationDetails"
                                            x-cloak
                                            class="mt-3 grid gap-x-4 gap-y-2 sm:grid-cols-2 xl:grid-cols-3"
                                        >
                                            @foreach (VerificationDirection::cases() as $direction)
                                                @php
                                                    $streamStatus = $verificationDetails[$direction->value]['verification_status'] ?? null;
                                                @endphp
                                                <div @class(['order-last' => $direction === VerificationDirection::MVS_PASSPORT])>
                                                    <dt class="inline">
                                                        {{ $direction->label() }}:
                                                    </dt>
                                                    <dd class="inline">
                                                        {{ $streamStatus ? ($dictionaries[VerificationStatus::DICTIONARY][$streamStatus] ?? (VerificationStatus::tryFrom($streamStatus)?->label() ?? $streamStatus)) : '—' }}
                                                    </dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    </div>
                                @endif
                            </div>

                            @if ($employees->isNotEmpty())
                                @can('create', EmployeeRequest::class)
                                    <div class="flex shrink-0 flex-col items-start gap-3 lg:items-end">
                                        <a
                                            href="{{ route('employee-request.position-add', ['legalEntity' => $currentLegalEntityId, 'party' => $party->id]) }}"
                                            class="inline-flex items-center gap-2 text-blue-600 hover:underline dark:text-blue-400"
                                        >
                                            @icon('plus', 'size-4')
                                            {{ __('employees.add_position') }}
                                        </a>
                                        @if ($employees->first()->status !== Status::DISMISSED && $currentUser->can('updatePersonalData', $party))
                                            <a
                                                href="{{ route('party.edit', ['legalEntity' => $currentLegalEntityId, 'party' => $party->id]) }}"
                                                class="inline-flex items-center gap-2 text-blue-600 hover:underline dark:text-blue-400"
                                            >
                                                @icon('file-lines', 'size-4')
                                                {{ __('employees.update_personal_data') }}
                                            </a>
                                        @endif
                                    </div>
                                @endcan
                            @endif
                        </div>

                        <div class="mt-4 flow-root">
                            <div
                                class="show-fieldset-table-wrapper"
                                role="region"
                                aria-label="{{ __('forms.position') }}: {{ $party->fullName }}"
                                tabindex="0"
                            >
                                <table class="table-input w-full min-w-[600px] table-auto text-sm">
                                    <thead class="thead-input">
                                        <tr>
                                            <th scope="col" class="th-input w-1/5">{{ __('forms.position') }}</th>
                                            <th scope="col" class="th-input w-[19%]">
                                                {{ __('forms.employee_type') }}
                                            </th>
                                            <th scope="col" class="th-input w-[19%]">
                                                {{ __('forms.division_name') }}
                                            </th>
                                            <th scope="col" class="th-input w-1/5">{{ __('forms.email') }}</th>
                                            <th scope="col" class="th-input w-[10%]">{{ __('forms.status.label') }}</th>
                                            @if ($hasAnyActionInTable)
                                                <th scope="col" class="th-input w-[7%] text-center">
                                                    {{ __('forms.actions') }}
                                                </th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($positions as $position)
                                            @php
                                                $primaryEmail = $party->loadMissing('users')->users->firstWhere('id', $position->userId)?->email;
                                                $positionEmails = $position->loadMissing('users')->users->pluck('email')
                                                    ->prepend($primaryEmail)->filter()->unique()->values();
                                            @endphp
                                            <tr wire:key="employee-position-{{ class_basename($position) }}-{{ $position->id }}">
                                                <td class="td-input align-top break-words whitespace-normal">
                                                    {{ $dictionaries['POSITION'][$position->position] ?? $position->position }}
                                                    <div class="mt-1">
                                                        <x-employee-position-id :value="(string) ($position->uuid ?? $position->id)" />
                                                    </div>
                                                </td>
                                                <td class="td-input align-top break-words whitespace-normal">
                                                    {{ $dictionaries['EMPLOYEE_TYPE'][$position->employeeType] ?? $position->employeeType }}
                                                    <div class="mt-1 text-xs">
                                                        {{ $position->endDate ? __('employees.work_period') : __('forms.start_date_work') }}
                                                        <span class="block">
                                                            {{ $position->startDate ?: '—' }}
                                                            @if ($position->endDate)
                                                                – {{ $position->endDate }}
                                                            @endif
                                                        </span>
                                                    </div>
                                                </td>
                                                <td class="td-input align-top break-words whitespace-normal">
                                                    {{ $position->division->name ?? __('forms.undefined') }}
                                                </td>

                                                <td class="td-input align-top wrap-anywhere whitespace-normal">
                                                    @if ($positionEmails->isNotEmpty())
                                                        <a
                                                            href="mailto:{{ $positionEmails->first() }}"
                                                            class="hover:underline"
                                                        >
                                                            {{ $positionEmails->first() }}
                                                        </a>
                                                        @if ($positionEmails->count() > 1)
                                                            <details class="mt-1">
                                                                <summary
                                                                    class="cursor-pointer text-xs"
                                                                    aria-label="{{ __('forms.show_all_emails') }}"
                                                                >
                                                                    +{{ $positionEmails->count() - 1 }}
                                                                </summary>
                                                                @foreach ($positionEmails->skip(1) as $email)
                                                                    <a
                                                                        href="mailto:{{ $email }}"
                                                                        class="block hover:underline"
                                                                    >
                                                                        {{ $email }}
                                                                    </a>
                                                                @endforeach
                                                            </details>
                                                        @endif
                                                    @else
                                                        {{ __('forms.undefined') }}
                                                    @endif
                                                </td>

                                                <td class="td-input align-middle">
                                                    @if ($position->status)
                                                        <span class="{{ $position->status->color() }} !me-0 inline-block w-min whitespace-normal text-left leading-tight">
                                                            {{ $position->status->employmentLabel() }}
                                                        </span>
                                                    @endif
                                                </td>
                                                @if ($hasAnyActionInTable)
                                                    <td class="td-input shrink-0 text-center align-middle whitespace-nowrap">
                                                        @include('livewire.employee.parts.actions-dropdown', ['position' => $position])
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </fieldset>
                @empty
                    <x-nothing-found />
                @endforelse
            </div>
        </div>

        <div class="pagination max-w-[1280px]" wire:key="pagination-{{ $filterKey }}">{{ $parties->links() }}</div>
    </x-section>

    @include('livewire.employee.parts.modals.deactivate-modal')
    @include('livewire.employee.parts.modals.delete-draft-modal')
</div>
