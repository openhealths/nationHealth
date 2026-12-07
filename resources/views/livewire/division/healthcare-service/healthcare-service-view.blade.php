@use('App\Enums\Status')

@section('healthcare-service-header-actions')
    @can('sync', $this->healthcareService)
        <button
            type="button"
            wire:click="sync"
            wire:loading.attr="disabled"
            wire:target="sync"
            class="button-sync flex items-center gap-2 whitespace-nowrap"
        >
            @icon('refresh', 'w-4 h-4')
            <span>{{ __('forms.synchronise_with_eHealth') }}</span>
        </button>
    @endcan
@endsection

@section('healthcare-service-details')
    <dl class="form-row-2">
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('forms.ehealth_id') }}</dt>
            <dd class="input grow wrap-break-word">{{ $this->healthcareService->uuid ?? '-' }}</dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('healthcare-services.status') }}</dt>
            <dd class="input grow wrap-break-word">{{ $this->healthcareService->status->label() }}</dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('forms.division_name') }}</dt>
            <dd class="input grow wrap-break-word">{{ $divisionName }}</dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('healthcare-services.category') }}</dt>
            <dd class="input grow wrap-break-word">
                {{ $dictionaries['HEALTHCARE_SERVICE_CATEGORIES'][$form->categoryCode ?? ''] ?? ($form->categoryCode ?? '—') }}
            </dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('healthcare-services.speciality_type') }}</dt>
            <dd class="input grow wrap-break-word">
                {{ $dictionaries['SPECIALITY_TYPE'][$form->specialityType] ?? ($form->specialityType ?: '-') }}
            </dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('healthcare-services.providing_condition') }}</dt>
            <dd class="input grow wrap-break-word">
                {{ $dictionaries['PROVIDING_CONDITION'][$form->providingCondition] ?? ($form->providingCondition ?: '-') }}
            </dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('healthcare-services.license') }}</dt>
            <dd class="input grow wrap-break-word">
                {{ $licenses->firstWhere('uuid', $form->licenseId)?->type?->label() ?? ($form->licenseId ?: '-') }}
            </dd>
        </div>
        <div class="flex min-w-0 flex-col">
            <dt class="record-inner-label">{{ __('healthcare-services.type') }}</dt>
            <dd class="input grow wrap-break-word">
                {{ $dictionaries['HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES'][$form->typeCode ?? ''] ?? ($form->typeCode ?? '—') }}
            </dd>
        </div>
        @if (filled($this->healthcareService->licensedHealthcareService['status'] ?? null))
            <div class="flex min-w-0 flex-col">
                <dt class="record-inner-label">{{ __('healthcare-services.license_status') }}</dt>
                <dd class="input grow wrap-break-word">
                    {{ Status::tryFrom($this->healthcareService->licensedHealthcareService['status'])?->label() ?? $this->healthcareService->licensedHealthcareService['status'] }}
                </dd>
            </div>
        @endif
    </dl>
@endsection

@section('healthcare-service-actions')
    @can('update', $this->healthcareService)
        <a
            href="{{ route('healthcare-services.update', [legalEntity(), $divisionId, $healthcareServiceId]) }}"
            class="button-primary"
        >
            {{ __('forms.update') }}
        </a>
    @endcan

    @can('activate', $this->healthcareService)
        <button
            type="button"
            @click="
                serviceId = {{ $this->healthcareService->getKey() }};
                actionType = 'activate';
            "
            class="button-success"
        >
            {{ __('forms.activate') }}
        </button>
    @endcan

    @can('deactivate', $this->healthcareService)
        <button
            type="button"
            @click="
                serviceId = {{ $this->healthcareService->getKey() }};
                actionType = 'deactivate';
            "
            class="button-primary-outline-red"
        >
            {{ __('forms.deactivate') }}
        </button>
    @endcan
@endsection

<div
    x-data="{
        serviceId: 0,
        actionType: '',
    }"
>
    @include('livewire.division.healthcare-service.healthcare-service', [
        'title' => __('forms.service') . ' ' . $this->healthcareService->uuid,
        'dictionaries' => dictionary()->basics()->getMultipleFormatted($this->dictionaryNames, onlyActive: false)->toArray() + $dictionaries,
    ])
    @include('livewire.division.healthcare-service.modal.confirmation-modal')
</div>
