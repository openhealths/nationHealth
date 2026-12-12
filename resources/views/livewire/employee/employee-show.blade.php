<div>
    @use('App\Models\Employee\Employee')
    @use('App\Models\Employee\EmployeeRequest')
    @use('Illuminate\Support\Carbon')
    @use('App\Enums\Party\VerificationStatus')
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    {{-- Header Navigation with shift-content class for alignment --}}
    <x-header-navigation class="breadcrumb-form shift-content">
        <x-slot name="titleMarker">
            <x-ehealth-marker scope="mixed" />
        </x-slot>
        <x-slot name="title">
            @if ($employee instanceof EmployeeRequest)
                {{ __('forms.view_employee_request') }}
            @else
                {{ __('forms.view_employee') }}
            @endif
            {{ $employee->party->fullName ?? '' }}
        </x-slot>

        {{-- SYNC button --}}
        <div class="flex items-center gap-2">
            @if ($employee instanceof Employee)
                @can('syncEmployee', $employee)
                    <x-buttons.sync wire:click="sync" wire:loading.attr="disabled" />
                @endcan
            @endif
        </div>
    </x-header-navigation>

    {{-- Main content also received shift-content --}}
    <div class="form shift-content mt-6 space-y-8">
        @if ($employee instanceof EmployeeRequest)
            @php
                $requestStatus = match (true) {
                    $employee->isLocalDraft() => __('forms.status.draft'),
                    $employee->isPendingEhealth() => 'Підписано в ЄСОЗ',
                    default => $employee->status?->label() ?? $employee->status,
                };
            @endphp

            <fieldset class="fieldset">
                <legend class="legend">
                    <h2>
                        {{ __('employees.registry.details') }}
                    </h2>
                </legend>
                <div class="form">
                    <div class="form-row-3">
                        <div class="form-group group min-w-0 md:col-span-2">
                            <output id="requestIdentifier" class="input text-gray-500 select-all wrap-anywhere">
                                {{ $employee->uuid ?: $employee->id }}
                            </output>
                            <label
                                for="requestIdentifier"
                                class="label"
                                title="{{ $employee->uuid ? __('ehealth-marking.label') : '' }}"
                            >
                                {{ __('forms.employee_request_identifier') }}
                            </label>
                        </div>
                        <div class="form-group group">
                            <input
                                id="requestStatus"
                                type="text"
                                value="{{ $requestStatus }}"
                                placeholder=" "
                                class="peer input text-gray-500"
                                readonly
                            />
                            <label for="requestStatus" class="label">
                                {{ __('forms.status.label') }}
                            </label>
                        </div>
                    </div>
                    <div class="form-row-3">
                        <div class="form-group datepicker-wrapper">
                            <input
                                id="requestCreatedAt"
                                type="text"
                                value="{{ ($employee->insertedAt ?? $employee->createdAt)?->format('d.m.Y H:i') ?? '—' }}"
                                placeholder=" "
                                class="peer input with-leading-icon text-gray-500 dark:text-gray-400"
                                readonly
                            />
                            <label
                                for="requestCreatedAt"
                                class="wrapped-label"
                                title="{{ $employee->insertedAt ? __('ehealth-marking.label') : '' }}"
                            >
                                {{ __('forms.inserted_at') }}
                            </label>
                        </div>
                    </div>
                </div>
            </fieldset>
        @else
            <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-gray-500" title="{{ $employee->uuid ? __('ehealth-marking.label') : '' }}">
                        {{ __('forms.employee_uuid') }}
                    </dt>
                    <dd class="font-mono break-all">
                        {{ $employee->uuid ?? '—' }}
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500" title="{{ __('ehealth-marking.label') }}">
                        {{ __('forms.status.label') }}
                    </dt>
                    <dd>
                        {{ $employee->status?->employmentLabel() }}
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500">{{ __('forms.inserted_at') }}</dt>
                    <dd>{{ $employee->inserted_at ? Carbon::parse($employee->inserted_at)->format('d.m.Y H:i') : '—' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500" title="{{ __('ehealth-marking.label') }}">
                        {{ __('forms.end_date') }}
                    </dt>
                    <dd>
                        {{ $employee->endDate ? Carbon::parse($employee->endDate)->format('d.m.Y') : '—' }}
                    </dd>
                </div>
            </dl>
        @endif

        @if ($employee instanceof Employee && $employee->party)
            @can('viewVerification', $employee->party)
                <div class="space-y-2 rounded-lg border border-gray-200 p-4">
                    <div class="flex items-center justify-between gap-4">
                        <h3 class="font-semibold">
                            {{ __('party_verification.label') }}
                        </h3>
                        <a
                            href="{{ route('party.verification.show', ['legalEntity' => legalEntity()->id, 'party' => $employee->party->id]) }}"
                            class="text-sm text-blue-600 hover:underline"
                        >
                            {{ __('employees.open_verification') }}
                        </a>
                    </div>
                    @if ($employee->party->verificationStatus)
                        <div class="flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400">
                            <span>
                                {{ __('party_verification.status') }}:
                            </span>
                            <x-verification-status-badge
                                :status="$employee->party->verificationStatus"
                                :label="$this->dictionaries[VerificationStatus::DICTIONARY][$employee->party->verificationStatus] ?? null"
                            />
                        </div>
                    @endif
                </div>
            @endcan
        @endif
        {{-- Fieldset is always disabled in a "show" view --}}
        <fieldset disabled class="group/employee min-w-0 space-y-8">
            @include('livewire.employee.parts.party')
            @include('livewire.employee.parts.documents')
            @include('livewire.employee.parts.position')

            {{-- Professional data for medical employee types (3.23.3.2.1) --}}
            @if (in_array($this->form->employeeType, config('ehealth.medical_employees', []), true))
                <div class="space-y-8">
                    @include('livewire.employee.parts.education')
                    @include('livewire.employee.parts.specialities')
                    @include('livewire.employee.parts.science_degree')
                    @include('livewire.employee.parts.qualifications')
                </div>
            @endif
        </fieldset>

        {{-- Bottom buttons (Back and Edit only) --}}
        <div class="mt-6 flex items-center justify-between border-t border-gray-200 pt-6 dark:border-gray-700">
            <a
                href="{{ route($employee instanceof EmployeeRequest ? 'employee-request.index' : 'employee.index', ['legalEntity' => legalEntity()->id]) }}"
                class="button-minor"
            >
                &larr; {{ __('forms.back_to_list') }}
            </a>

            @if ($employee instanceof Employee)
                <div class="flex items-center gap-3">
                    @can('deactivate', $employee)
                        <button
                            type="button"
                            wire:click="showModalDeactivate({{ $employee->id }})"
                            class="button-minor text-red-600"
                        >
                            {{ __('forms.deactivate') }}
                        </button>
                    @endcan
                    @can('update', $employee)
                        <a
                            href="{{ route('employee.edit', ['legalEntity' => $employee->legalEntityId, 'employee' => $employee->id]) }}"
                            class="inline-flex items-center justify-center rounded-md border border-transparent bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-blue-700 focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 focus:outline-none"
                        >
                            {{ __('forms.edit') }}
                        </a>
                    @endcan
                </div>
            @else
                @can('update', $employee)
                    <a
                        href="{{ route('employee-request.edit', ['legalEntity' => $employee->legalEntityId, 'employee_request' => $employee->id]) }}"
                        class="inline-flex items-center justify-center rounded-md border border-transparent bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-blue-700 focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 focus:outline-none"
                    >
                        {{ __('forms.edit') }}
                    </a>
                @endcan
            @endif
        </div>
    </div>
    @if ($employee instanceof Employee)
        @include('livewire.employee.parts.modals.deactivate-modal')
    @endif
</div>
