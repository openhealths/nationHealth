@use(App\Enums\JobStatus)
@use(App\Models\CarePlan)
@use(Carbon\CarbonImmutable)
@use(Illuminate\Support\Facades\Lang)
@use('App\Livewire\CarePlan\CarePlanShow')
@use('App\Enums\CarePlanStatus')

@assets
    <script src="{{ asset('js/print-sandboxed.js') }}"></script>
@endassets

<x-layouts.patient
    :showLegacyMessages="false"
    :personId="$carePlan->person_id"
    :uuid="$carePlan->person?->uuid ?? null"
    :patientFullName="$carePlan->person?->full_name ?? ''"
    :hideNavigation="true"
    :title="__('care-plan.care_plan') . ' №' . ($carePlan->requisition ?? $carePlan->id)"
    :breadcrumbs="[
        ['label' => __('general.home') ?? 'Головна', 'url' => route('dashboard', [legalEntity()])],
        ['label' => $carePlan->person?->full_name ?? __('care-plan.patient') ?? 'Пацієнт', 'url' => route('persons.care-plans', [legalEntity(), $carePlan->person_id])],
        ['label' => __('care-plan.care_plan') . ' №' . ($carePlan->requisition ?? $carePlan->id)]
    ]"
>
    <x-slot name="titleMarker">
        <x-ehealth-marker scope="mixed" />
    </x-slot>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-slot name="headerActions"></x-slot>

    <div
        class="shift-content mt-6 pl-4"
        data-livewire-background-actions="checkPlanSubmissionStatus checkApprovalJobStatus checkPlanSyncStatus checkSmsResendStatus event:care-plan-approvals-changed event:submission-processed event:submission-rejected event:care-plan-submission-status-updated"
        x-data="{
            activeTab: 'info',
            openDropdown: false,
            showServiceDrawer: @entangle('showServiceDrawer'),
            showServiceSearchDrawer: @entangle('showServiceSearchDrawer'),
            showMedicationDrawer: @entangle('showMedicationDrawer'),
            showMedicationSearchDrawer: @entangle('showMedicationSearchDrawer'),
            showMedicationFormDrawer: @entangle('showMedicationFormDrawer'),
            showMedicalDeviceDrawer: @entangle('showMedicalDeviceDrawer'),
            showMedicalDeviceSearchDrawer: @entangle('showMedicalDeviceSearchDrawer'),
            showMedicalDeviceFormDrawer: @entangle('showMedicalDeviceFormDrawer'),
            showReferralDrawer: @entangle('showReferralDrawer').live,
            showEPrescriptionDrawer: @entangle('showEPrescriptionDrawer').live
         }"
        @close-drawers.window="
            showServiceDrawer = false;
            showServiceSearchDrawer = false;
            showMedicationDrawer = false;
            showMedicationSearchDrawer = false;
            showMedicationFormDrawer = false;
            showMedicalDeviceDrawer = false;
            showMedicalDeviceSearchDrawer = false;
            showMedicalDeviceFormDrawer = false;
            showReferralDrawer = false;
            showEPrescriptionDrawer = false;
        "
        wire:key="care-plan-show-container"
    >
        <div class="w-full max-w-screen-xl">
            @if (!$this->canManageActivities && !$this->isTerminalCarePlan && $carePlan->status !== CarePlanStatus::DRAFT->value && !$carePlan->requiresFhirImport())
                <p
                    class="mb-6 rounded-lg border border-yellow-300 bg-yellow-50 p-4 text-sm text-yellow-800 dark:border-yellow-900 dark:bg-gray-800 dark:text-yellow-300"
                    role="status"
                >
                    {{ __('care-plan.prescribing_patient_access_required') }}
                </p>
            @endif
            @if ($carePlan->requiresFhirImport())
                <p
                    class="mb-6 rounded-lg border border-yellow-300 bg-yellow-50 p-4 text-sm text-yellow-800 dark:border-yellow-900 dark:bg-gray-800 dark:text-yellow-300"
                    role="status"
                >
                    {{ $carePlan->status === CarePlanStatus::DRAFT->value ? __('care-plan.draft_backfill_required') : __('care-plan.full_sync_required') }}
                </p>
            @endif

            @php
                $status = is_array($carePlan->status) ? ($carePlan->status['coding'][0]['code'] ?? ($carePlan->status['text'] ?? '')) : $carePlan->status;
                $statusEnum = CarePlanStatus::fromStored($status);

                $categoryLabel = $carePlan->categoryConcept?->text;
                if (!$categoryLabel) {
                    $categoryCode = is_array($carePlan->category) ? ($carePlan->category['coding'][0]['code'] ?? ($carePlan->category['text'] ?? '')) : $carePlan->category;
                    $categoryLabel = $dictionaries['care_plan_categories'][$categoryCode] ?? $categoryCode;
                }

                $intent = 'order'; // In eHealth plans always have intent 'order'
                $tos = is_array($carePlan->terms_of_service) ? ($carePlan->terms_of_service['coding'][0]['code'] ?? ($carePlan->terms_of_service['text'] ?? '')) : $carePlan->terms_of_service;
            @endphp

            <!-- Tabs Navigation -->
            <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <nav class="-mb-px flex space-x-8" aria-label="Tabs">
                    <button
                        @click="activeTab = 'info'"
                        type="button"
                        :class="activeTab === 'info'
                            ? 'border-blue-500 text-blue-600 dark:text-blue-500 font-bold'
                            : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 dark:text-gray-400 dark:hover:text-gray-300 font-medium'"
                        class="cursor-pointer border-b-2 px-1 pb-4 text-sm whitespace-nowrap transition-all"
                    >
                        {{ __('care-plan.plan_info') ?? 'Інформація про план' }}
                    </button>
                    <button
                        @click="activeTab = 'activities'"
                        type="button"
                        :class="activeTab === 'activities'
                            ? 'border-blue-500 text-blue-600 dark:text-blue-500 font-bold'
                            : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300 dark:text-gray-400 dark:hover:text-gray-300 font-medium'"
                        class="cursor-pointer border-b-2 px-1 pb-4 text-sm whitespace-nowrap transition-all"
                    >
                        {{ __('care-plan.activities') ?? 'Призначення' }} ({{ $carePlan->activities->count() }})
                    </button>
                </nav>

                <div class="flex flex-col gap-2 pb-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end">
                    @if (filled($carePlan->uuid))
                        <x-buttons.sync wire:click="sync" wire:loading.attr="disabled" wire:target="sync" />
                    @endif

                    @if ($this->canManageActivities && in_array(strtolower((string) $status), [CarePlanStatus::ACTIVE->value, 'new', 'pending']))
                        <div class="relative">
                            <x-buttons.create @click="openDropdown = ! openDropdown" @click.away="openDropdown = false">
                                {{ __('care-plan.new_prescription') }}
                            </x-buttons.create>

                            <div
                                x-show="openDropdown"
                                x-transition
                                style="display: none"
                                class="ring-opacity-5 absolute right-0 z-10 mt-2 w-56 origin-top-right rounded-md border border-gray-100 bg-white shadow-lg ring-1 ring-black focus:outline-none dark:border-gray-600 dark:bg-gray-700"
                            >
                                <div class="py-1" role="none">
                                    <button
                                        type="button"
                                        @click="
                                            openDropdown = false;
                                            showServiceDrawer = true;
                                        "
                                        wire:click="initActivityForm('service_request')"
                                        class="block w-full px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-600"
                                    >
                                        {{ __('care-plan.service_prescription') }}
                                    </button>
                                    <button
                                        type="button"
                                        @click="
                                            openDropdown = false;
                                            showMedicationDrawer = true;
                                        "
                                        wire:click="initActivityForm('medication_request')"
                                        class="block w-full px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-600"
                                    >
                                        {{ __('care-plan.medication_prescription') }}
                                    </button>
                                    <button
                                        type="button"
                                        @click="
                                            openDropdown = false;
                                            showMedicalDeviceDrawer = true;
                                        "
                                        wire:click="initActivityForm('device_request')"
                                        class="block w-full px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-600"
                                    >
                                        {{ __('care-plan.medical_device_prescription') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Info Tab Content -->
            <div x-show="activeTab === 'info'">
                {{-- Doctors --}}
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('care-plan.doctors') ?? 'Лікарі' }}</legend>

                    <div class="form">
                        <div class="form-row-2">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="peer input"
                                    value="{{ $carePlan->author?->party?->full_name ?? '-' }}"
                                    readonly
                                />
                                <label class="label"> {{ __('care-plan.author') ?? 'Автор' }} </label>
                            </div>
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="peer input"
                                    value="{{ $carePlan->author?->party?->full_name ?? '-' }}"
                                    readonly
                                />
                                <label class="label"> {{ __('care-plan.managing_doctor') ?? 'Керуючий лікар' }} </label>
                            </div>
                        </div>
                    </div>
                </fieldset>

                {{-- Patient Data --}}
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('care-plan.patient_data') ?? 'Дані пацієнта' }}</legend>

                    <div class="form">
                        <div class="form-row-2">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="peer input"
                                    value="{{ $carePlan->person?->full_name ?? '-' }}"
                                    readonly
                                />
                                <label class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('care-plan.patient') ?? 'Пацієнт' }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="peer input"
                                    value="{{ $carePlan->medical_number ?? ($carePlan->encounter_id ? (string)$carePlan->encounter_id : '-') }}"
                                    readonly
                                />
                                <label class="label">
                                    {{ __('care-plan.medical_number') ?? 'Медичний запис №' }}
                                </label>
                            </div>
                        </div>
                    </div>
                </fieldset>

                {{-- Care Plan Data --}}
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('care-plan.care_plan_data') ?? 'Дані плану лікування' }}</legend>

                    <div class="form">
                        <div class="form-row-2">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="peer input font-mono text-sm"
                                    value="{{ $carePlan->uuid ?? '-' }}"
                                    readonly
                                />
                                <label class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('care-plan.ehealth_id') }}
                                </label>
                            </div>

                            <div class="form-group group flex items-center">
                                <div class="mt-2.5">
                                    <span class="{{ $statusEnum === CarePlanStatus::DRAFT ? 'badge-red' : $statusEnum->color() }}">
                                        {{ CarePlanStatus::labelFor($status) }}
                                    </span>
                                </div>
                                <label class="label" title="{{ ($statusEnum !== CarePlanStatus::DRAFT) ? __('ehealth-marking.label') : '' }}">
                                    {{ __('care-plan.status_in_ehealth') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 mt-5">
                            <div class="form-group group">
                                <input type="text" class="peer input" value="{{ $categoryLabel ?: '-' }}" readonly />
                                <label class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('care-plan.category') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input type="text" class="peer input" value="{{ $carePlan->title }}" readonly />
                                <label class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('care-plan.name_care_plan') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 mt-5">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="peer input"
                                    value="{{ __('care-plan.assignment') ?? $intent }}"
                                    readonly
                                />
                                <label class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('care-plan.intention') }}
                                </label>
                            </div>

                            @php
                                $tosUpper = strtoupper((string) ($tos ?? ''));
                                $tosMap = [
                                    'OUTPATIENT' => 'Амбулаторно',
                                    'INPATIENT' => 'Стаціонарно',
                                    'FIELD' => 'За місцем перебування пацієнта',
                                    'COMMUNITY' => 'За місцем проживання/перебування',
                                ];
                                $tosLabel = $tosMap[$tosUpper] ?? ($carePlan->care_provision_conditions ?? $tos ?? '-');
                            @endphp

                            <div class="form-group group">
                                <input type="text" class="peer input" value="{{ $tosLabel }}" readonly />
                                <label class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('forms.providing_condition') ?? __('care-plan.terms_of_service') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 mt-5">
                            <div class="form-group group">
                                <div class="datepicker-wrapper">
                                    <input
                                        type="text"
                                        class="datepicker-input with-leading-icon peer input"
                                        value="{{ $carePlan->period_start?->format(config('app.date_format') ?? 'd.m.Y') ?? '-' }}"
                                        readonly
                                    />
                                    <label class="wrapped-label" title="{{ __('ehealth-marking.label') }}">
                                        {{ __('care-plan.period_start_date') }}
                                    </label>
                                </div>
                            </div>

                            <div class="form-group group">
                                <div class="datepicker-wrapper">
                                    <input
                                        type="text"
                                        class="datepicker-input with-leading-icon peer input"
                                        value="{{ $carePlan->period_end ? $carePlan->period_end->format(config('app.date_format') ?? 'd.m.Y') : __('care-plan.no_end_date') }}"
                                        readonly
                                    />
                                    <label class="wrapped-label" title="{{ __('ehealth-marking.label') }}">
                                        {{ __('care-plan.period_end_date') }}
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </fieldset>

                @if ($remotePlanDetails)
                    @include('livewire.care-plan.remote-details', ['record' => $remotePlanDetails])
                @endif

                {{-- Condition/Diagnosis --}}
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('care-plan.condition_diagnosis') ?? 'Стан/діагноз' }}</legend>

                    <x-tables.index
                        :columns="[
                            ['label' => __('care-plan.date'), 'class' => 'w-40'],
                            ['label' => __('care-plan.name')],
                        ]"
                        class="mt-4"
                    >
                        @forelse ($carePlan->addresses ?? [] as $address)
                            @php
                                $condId = is_array($address['reference'] ?? null) ? ($address['reference']['identifier']['value'] ?? null) : ($address['reference'] ?? null);
                                if (str_contains($condId ?? '', '/')) {
                                    $condId = last(explode('/', $condId));
                                }
                                $condition = $addressConditions->get($condId);
                            @endphp
                            <tr>
                                <td>
                                    {{ $condition?->onsetDate ? CarbonImmutable::parse($condition->onsetDate)->format('d.m.Y') : '-' }}
                                </td>
                                <td class="index-table-td-primary">
                                    {{ $condition?->code?->text ?: ($condition?->code?->coding->first()?->code ?? ($address['text'] ?? data_get($address, 'coding.0.code', '-'))) }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="2" class="!py-3 text-center text-gray-400">
                                    {{ __('care-plan.no_diagnoses') }}
                                </td>
                            </tr>
                        @endforelse
                    </x-tables.index>
                </fieldset>

                {{-- Supporting Information --}}
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('care-plan.supporting_information') }}</legend>

                    <div class="mt-4 space-y-8">
                        @php
                            $episodes = $carePlan->supporting_info['episodes'] ?? [];
                            $medical_records = $carePlan->supporting_info['medical_records'] ?? [];
                        @endphp

                        <div class="space-y-3">
                            <div class="text-sm font-semibold text-gray-700 dark:text-gray-300">
                                {{ __('care-plan.episodes') ?? 'Епізоди' }}
                            </div>
                            <x-tables.index
                                :columns="[
                                    ['label' => __('care-plan.date'), 'class' => 'w-32'],
                                    ['label' => __('care-plan.name_episode')],
                                ]"
                                class="overflow-x-auto"
                            >
                                @forelse ($episodes as $item)
                                    @php
                                        $ref = $item['name'] ?? ($item['reference'] ?? ($item['uuid'] ?? '-'));
                                        $date = $item['date'] ?? '—';
                                    @endphp
                                    <tr>
                                        <td>{{ $date }}</td>
                                        <td class="index-table-td-primary">{{ $ref }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="2" class="!py-3 text-center text-gray-400">
                                            {{ __('care-plan.no_episodes') ?? 'Немає пов\'язаних епізодів' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </x-tables.index>
                        </div>

                        <div class="space-y-3">
                            <div class="text-sm font-semibold text-gray-700 dark:text-gray-300">
                                {{ __('care-plan.medical_records') ?? 'Медичні записи' }}
                            </div>
                            <x-tables.index
                                :columns="[
                                    ['label' => __('care-plan.date'), 'class' => 'w-32'],
                                    ['label' => __('care-plan.medical_record')],
                                ]"
                                class="overflow-x-auto"
                            >
                                @forelse ($medical_records as $item)
                                    @php
                                        $ref = $item['name'] ?? ($item['reference'] ?? ($item['uuid'] ?? '-'));
                                        $date = $item['date'] ?? CarbonImmutable::now()->format('d.m.Y');
                                    @endphp
                                    <tr>
                                        <td>{{ $date }}</td>
                                        <td class="index-table-td-primary">{{ $ref }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="2" class="!py-3 text-center text-gray-400">
                                            {{ __('care-plan.no_records') ?? 'Немає пов\'язаних медичних записів' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </x-tables.index>
                        </div>
                    </div>
                </fieldset>

                {{-- Additional Information --}}
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('forms.additional_info') }}</legend>

                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('care-plan.extended_description') }}
                        </label>
                        <div class="min-h-[90px] rounded-lg border border-gray-100 bg-gray-50 p-4 text-sm whitespace-pre-line text-gray-700 dark:border-gray-600 dark:bg-gray-700/50 dark:text-gray-300">
                            {{ $carePlan->description ?: __('care-plan.no_description') }}
                        </div>
                    </div>

                    <div class="mt-6">
                        <label class="mb-2 block text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('care-plan.notes') }}
                        </label>
                        <div class="min-h-[90px] rounded-lg border border-gray-100 bg-gray-50 p-4 text-sm whitespace-pre-line text-gray-700 dark:border-gray-600 dark:bg-gray-700/50 dark:text-gray-300">
                            {{ $carePlan->note ?: __('care-plan.no_notes') }}
                        </div>
                    </div>
                </fieldset>

                <div
                    class="mb-6"
                    @if (in_array($planSubmission['status'] ?? null, [JobStatus::PENDING->value, JobStatus::PROCESSING->value], true) || in_array($inpatientApprovalStatus, ['queued', 'pending'], true)) wire:poll.3s="checkPlanSubmissionStatus" @endif
                >
                    <livewire:components.submission-status
                        :record-type="CarePlan::class"
                        :record-id="$carePlan->id"
                        :record-status-label="CarePlanStatus::labelFor($carePlan->status)"
                        :edit-url="$this->canSignPlan && auth()->user()->can('update', $carePlan) ? route('care-plans.edit', [legalEntity(), $carePlan->id]) : null"
                        :key="'plan-submission-' . $carePlan->id . '-' . ($planSubmission['status'] ?? 'draft')"
                    />
                </div>

                {{-- Approvals --}}
                @if (in_array($inpatientApprovalStatus, ['queued', 'pending'], true))
                    <p class="mb-4 text-sm text-gray-600 dark:text-gray-300" role="status">
                        {{ __('care-plan.inpatient_access_processing') }}
                    </p>
                @elseif ($inpatientApprovalStatus === 'failed')
                    <p class="mb-4 text-sm text-red-600 dark:text-red-400" role="alert">
                        {{ __('care-plan.inpatient_access_failed') }}
                    </p>
                @endif
                @if ($this->isInpatientPlanOfCurrentOrganization && $carePlan->status === CarePlanStatus::PENDING->value)
                    <p class="mb-4 text-sm text-gray-600 dark:text-gray-300" role="status">
                        {{ __('care-plan.inpatient_registered') }}
                    </p>
                @endif
                @if ($carePlan->status !== CarePlanStatus::DRAFT->value && ($planSubmission['status'] ?? null) !== JobStatus::PENDING->value)
                    <div class="mb-6">
                        @livewire('care-plan.care-plan-approvals', ['carePlan' => $carePlan], key('care-plan-approvals-' . $carePlan->id . '-' . $carePlan->status))
                    </div>
                @endif

                {{-- Bottom Actions --}}
                <div class="mt-8 flex flex-wrap items-center justify-start gap-4 border-t border-gray-100 pt-6 pb-12 dark:border-gray-700">
                    <a
                        href="{{ route('persons.care-plans', [legalEntity(), $carePlan->person_id]) }}"
                        class="button-minor flex items-center gap-2"
                        wire:navigate
                    >
                        @icon('arrow-left', 'w-4 h-4')
                        <span>{{ __('forms.back') }}</span>
                    </a>

                    <div class="flex flex-wrap items-center gap-4">
                        @if ($this->canSignPlan)
                            @can('update', $carePlan)
                                <button
                                    type="button"
                                    class="button-primary-outline flex items-center gap-2 disabled:cursor-not-allowed disabled:opacity-50"
                                    disabled
                                >
                                    @icon('archive', 'w-4 h-4')
                                    <span>{{ __('forms.save') }}</span>
                                </button>
                            @endcan

                            <button
                                type="button"
                                class="button-primary-outline"
                                @click="$wire.openSignatureModal('sign_plan')"
                            >
                                {{ __('care-plan.sign_and_send_plan') }}
                            </button>
                        @elseif ($this->canRequestInpatientAccess)
                            <button
                                type="button"
                                class="button-primary"
                                wire:click="openMethodSelectionModal"
                                wire:loading.attr="disabled"
                                wire:target="openMethodSelectionModal"
                            >
                                {{ __($inpatientApprovalStatus === 'failed' ? 'care-plan.inpatient_retry_access' : 'care-plan.inpatient_get_access') }}
                            </button>
                        @elseif ($this->canRequestPatientApproval)
                            <button type="button" class="button-primary" wire:click="openMethodSelectionModal">
                                {{ __('care-plan.activate_plan_patient_approval') }}
                            </button>
                        @endif
                        @if ($this->canCancelPlan)
                            <button
                                type="button"
                                class="button-primary-outline-red"
                                @click="$wire.openSignatureModal('cancel')"
                            >
                                {{ __('care-plan.cancel_care_plan') }}
                            </button>
                        @endif
                        @if ($this->canCompletePlan)
                            <button type="button" class="button-primary" @click="$wire.openSignatureModal('complete')">
                                {{ __('care-plan.complete_care_plan') }}
                            </button>
                        @endif
                    </div>
                </div>
            </div>

            <!-- Activities Tab Content -->
            <div x-show="activeTab === 'activities'" style="display: none">
                <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
                    <legend class="legend">{{ __('care-plan.activities') }}</legend>

                    <x-tables.index
                        :columns="[
                            ['label' => __('care-plan.kind'), 'class' => 'w-[35%]'],
                            ['label' => __('care-plan.quantity'), 'class' => 'w-[15%]'],
                            ['label' => __('forms.start_date'), 'class' => 'w-[20%]'],
                            ['label' => __('forms.status.label'), 'class' => 'w-[15%]'],
                            ['label' => __('forms.actions'), 'class' => 'w-[15%] text-right'],
                        ]"
                        class="mt-4"
                    >
                        @forelse ($carePlan->activities ?? [] as $activity)
                            <tr>
                                <td>
                                    @php
                                        $resolvedKind = $activity->resolvedKind();
                                        $kindTranslationKey = 'care-plan.activity_kind.' . $resolvedKind;
                                        $translatedKind = Lang::has($kindTranslationKey) ? __($kindTranslationKey) : $resolvedKind;
                                    @endphp
                                    <div class="font-medium text-gray-900 dark:text-white">
                                        {{ $translatedKind ?: '-' }}
                                    </div>
                                    <div class="mt-1 text-xs text-gray-400 dark:text-gray-500">
                                        @if ($activity->uuid)
                                            ID:
                                            <span class="font-mono">{{ $activity->uuid }}</span>
                                        @else
                                            ID:
                                            <span class="font-mono">{{ $activity->id }} ({{ __('care-plan.status.draft') }})</span>
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    @if (is_array($activity->quantity))
                                        {{ $activity->quantity['value'] ?? '-' }} {{ $activity->quantity['unit'] ?? '' }}
                                    @else
                                        {{ $activity->quantity ?? '-' }}
                                    @endif
                                </td>
                                <td>{{ $activity->scheduled_period_start?->format('d.m.Y') }}</td>
                                <td>
                                    @php
                                        $activityStatus = is_array($activity->status) ? ($activity->status['coding'][0]['code'] ?? ($activity->status['text'] ?? '')) : $activity->status;
                                        $activityStatusEnum = CarePlanStatus::tryFrom(strtolower(str_replace('_', '-', (string) $activityStatus)));
                                        $statusKey = 'care-plan.status.' . strtolower($activityStatus);
                                        $activityStatusDisplay = $activityStatusEnum?->label()
                                            ?? (Lang::has($statusKey) ? __($statusKey) : (is_array($activity->status) ? ($activity->status['text'] ?? ($activity->status['coding'][0]['display'] ?? $activityStatus)) : $activityStatus));
                                        $activityBadgeColor = $activityStatusEnum === CarePlanStatus::DRAFT
                                            ? 'badge-red'
                                            : ($activityStatusEnum?->color()
                                                ?? (in_array(strtoupper($activityStatus), ['NEW', 'DRAFT']) ? 'badge-yellow' : 'badge-green'));
                                    @endphp
                                    <span class="{{ $activityBadgeColor }}"> {{ $activityStatusDisplay }} </span>
                                </td>
                                <td class="text-right">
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
                                        class="relative inline-block text-left"
                                    >
                                        <button
                                            @click="toggle()"
                                            x-ref="button"
                                            :aria-expanded="open"
                                            :aria-controls="$id('dropdown-button')"
                                            type="button"
                                            class="record-inner-action-btn inline-flex items-center justify-center rounded-lg p-2 transition-colors hover:bg-gray-50 dark:hover:bg-gray-700/50"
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
                                            <a
                                                href="{{ route('care-plans.activities.show', [legalEntity(), $carePlan->id, $activity->id]) }}"
                                                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                wire:navigate
                                            >
                                                @icon('eye', 'w-5 h-5 text-gray-500')
                                                {{ __('forms.view_details') }}
                                            </a>

                                            @if ($this->canManageActivities && in_array(strtoupper($activityStatus), ['NEW', 'DRAFT']))
                                                <button
                                                    type="button"
                                                    @click="close()"
                                                    wire:click="editActivity({{ $activity->id }})"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('edit', 'w-5 h-5 text-gray-500')
                                                    {{ __('forms.edit') }}
                                                </button>
                                                <button
                                                    type="button"
                                                    @click="close()"
                                                    wire:click="openSignatureModal('sign_activity', {{ $activity->id }})"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('check', 'w-5 h-5 text-gray-500')
                                                    {{ __('care-plan.sign_activity') }}
                                                </button>
                                                <button
                                                    type="button"
                                                    @click="close()"
                                                    wire:click="confirmDeleteActivity({{ $activity->id }})"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('trash', 'w-5 h-5 text-gray-500')
                                                    {{ __('forms.delete') }}
                                                </button>
                                            @elseif ($this->canManageActivities && in_array(strtoupper($activityStatus), ['ACTIVE', 'SCHEDULED', 'IN-PROGRESS', 'IN_PROGRESS', 'ON-HOLD', 'PROCESSED']))
                                                @if ($resolvedKind === 'medication_request')
                                                    <button
                                                        type="button"
                                                        @click="
                                                            close();
                                                            activeTab = 'activities';
                                                        "
                                                        wire:click="initEPrescriptionForm({{ $activity->id }})"
                                                        class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                    >
                                                        @icon('check', 'w-5 h-5 text-gray-500')
                                                        {{ __('care-plan.issue_eprescription') }}
                                                    </button>
                                                @elseif ($resolvedKind === 'device_request')
                                                    <button
                                                        type="button"
                                                        @click="
                                                            close();
                                                            activeTab = 'activities';
                                                        "
                                                        wire:click="initReferralForm({{ $activity->id }})"
                                                        class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                    >
                                                        @icon('check', 'w-5 h-5 text-gray-500')
                                                        {{ __('care-plan.issue_device_eprescription') }}
                                                    </button>
                                                @elseif ($resolvedKind === 'service_request')
                                                    <button
                                                        type="button"
                                                        @click="
                                                            close();
                                                            activeTab = 'activities';
                                                        "
                                                        wire:click="initReferralForm({{ $activity->id }})"
                                                        class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                    >
                                                        @icon('check', 'w-5 h-5 text-gray-500')
                                                        {{ __('care-plan.create_referral') }}
                                                    </button>
                                                @endif
                                                <button
                                                    type="button"
                                                    @click="close()"
                                                    wire:click="openSignatureModal('cancel_activity', {{ $activity->id }})"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('close', 'w-5 h-5 text-gray-500')
                                                    {{ __('care-plan.cancel_activity') }}
                                                </button>
                                                <button
                                                    type="button"
                                                    @click="close()"
                                                    wire:click="openSignatureModal('complete_activity', {{ $activity->id }})"
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-700 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('check-circle', 'w-5 h-5 text-gray-500')
                                                    {{ __('care-plan.complete_activity') }}
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="!py-8 text-center text-gray-400">
                                    {{ __('care-plan.no_activities') }}
                                </td>
                            </tr>
                        @endforelse
                    </x-tables.index>
                </fieldset>

                <div class="mt-8 flex flex-wrap items-center justify-start gap-4 pt-4 pb-12">
                    <a
                        href="{{ route('persons.care-plans', [legalEntity(), $carePlan->person_id]) }}"
                        class="button-minor flex items-center gap-2"
                        wire:navigate
                    >
                        @icon('arrow-left', 'w-4 h-4')
                        <span>{{ __('forms.back') }}</span>
                    </a>
                </div>
            </div>
        </div>

        @if ($actionType === 'cancel')
            @include('livewire.care-plan.parts.modals.cancel-care-plan-modal', ['method' => 'sign'])
        @elseif ($actionType === 'complete')
            @include('livewire.care-plan.parts.modals.complete-care-plan-modal', ['method' => 'sign'])
        @elseif ($actionType === 'cancel_activity')
            @include('livewire.care-plan.parts.modals.cancel-activity-modal', ['method' => 'sign'])
        @elseif ($actionType === 'complete_activity')
            @include('livewire.care-plan.parts.modals.complete-activity-modal', ['method' => 'sign'])
        @elseif (in_array($actionType, ['cancel_referral', 'recall_referral'], true))
            <x-signature-modal method="sign">
                <x-slot:customFields>
                    <x-referral-status-fields
                        reason-model="statusReason"
                        letter-model="referralExplanatoryLetter"
                        :reasons="$this->statusReasons"
                    />
                </x-slot:customFields>
            </x-signature-modal>
        @else
            @include('components.signature-modal', ['method' => 'sign'])
        @endif

        @if ($isPolling)
            <div wire:poll.3s.keep-alive="checkApprovalJobStatus" class="hidden"></div>
        @endif

        @if ($planSyncBatchId !== null)
            <div wire:poll.3s="checkPlanSyncStatus" role="status" class="text-sm">
                {{ __('care-plan.sync_processing') }}
            </div>
        @endif

        @if ($showAuthModal)
            @include('livewire.care-plan.modals.authentication')
        @endif

        @if ($showMethodSelectionModal)
            @include('livewire.care-plan.modals.method-selection')
        @endif

        <x-confirmation-modal wire:model.live="showActivationPrompt">
            <x-slot name="title">{{ __('care-plan.activation_prompt_title') }}</x-slot>
            <x-slot name="content">{{ __('care-plan.activation_prompt_content') }}</x-slot>
            <x-slot name="footer">
                <button type="button" class="button-minor" wire:click="dismissPlanActivation">
                    {{ __('care-plan.activation_later') }}
                </button>
                <button type="button" class="ml-3" wire:click="acceptPlanActivation" wire:loading.attr="disabled">
                    {{ __('care-plan.activation_accept') }}
                </button>
            </x-slot>
        </x-confirmation-modal>

        {{-- Drawers --}}
        @include('livewire.care-plan.parts.modals.services-drawer')
        @include('livewire.care-plan.parts.modals.service-search-drawer')
        @include('livewire.care-plan.parts.modals.medications-drawer')
        @include('livewire.care-plan.parts.modals.medication-search-drawer')
        @include('livewire.care-plan.parts.modals.medication-form-drawer')
        @include('livewire.care-plan.parts.modals.medical-devices-drawer')
        @include('livewire.care-plan.parts.modals.medical-device-search-drawer')
        @include('livewire.care-plan.parts.modals.medical-device-form-drawer')
        @include('livewire.care-plan.parts.modals.referral-form-drawer')
        @include('livewire.care-plan.parts.modals.eprescription-form-drawer')

        <x-confirmation-modal wire:model.live="confirmingActivityDeletion">
            <x-slot name="title">{{ __('care-plan.confirm_delete_activity_title') }}</x-slot>

            <x-slot name="content">{{ __('care-plan.confirm_delete_activity') }}</x-slot>

            <x-slot name="footer">
                <button
                    type="button"
                    class="button-minor"
                    wire:click="cancelDeleteActivity"
                    wire:loading.attr="disabled"
                >
                    {{ __('forms.cancel') }}
                </button>

                @if ($activityToDelete)
                    <button
                        type="button"
                        class="button-danger ms-3"
                        wire:click="deleteActivity({{ $activityToDelete }})"
                        wire:loading.attr="disabled"
                    >
                        {{ __('forms.delete') }}
                    </button>
                @endif
            </x-slot>
        </x-confirmation-modal>
    </div>
</x-layouts.patient>
