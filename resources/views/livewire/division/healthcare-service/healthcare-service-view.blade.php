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
    <div class="form-row-3">
        <x-device-request-field :label="__('forms.ehealth_id')" :value="$this->healthcareService->uuid" />
        <x-device-request-field :label="__('healthcare-services.status')" :value="$this->healthcareService->status->label()" />
    </div>
    <div class="form-row-3">
        <x-device-request-field :label="__('forms.division_name')" :value="$divisionName" />
        <x-device-request-field
            :label="__('healthcare-services.category')"
            :value="$dictionaries['HEALTHCARE_SERVICE_CATEGORIES'][$form->categoryCode ?? ''] ?? ($form->categoryCode ?? '—')"
        />
    </div>
    <div class="form-row-3">
        <x-device-request-field
            :label="__('healthcare-services.speciality_type')"
            :value="$dictionaries['SPECIALITY_TYPE'][$form->specialityType] ?? $form->specialityType"
        />
        <x-device-request-field
            :label="__('healthcare-services.providing_condition')"
            :value="$dictionaries['PROVIDING_CONDITION'][$form->providingCondition] ?? $form->providingCondition"
        />
    </div>
    <div class="form-row-3">
        <x-device-request-field
            :label="__('healthcare-services.license')"
            :value="$licenses->firstWhere('uuid', $form->licenseId)?->type?->label() ?? $form->licenseId"
        />
        <x-device-request-field
            :label="__('healthcare-services.type')"
            :value="$dictionaries['HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES'][$form->typeCode ?? ''] ?? ($form->typeCode ?? '—')"
        />
    </div>
    @if (filled($this->healthcareService->licensedHealthcareService['status'] ?? null))
        <div class="form-row-3">
            <x-device-request-field
                :label="__('healthcare-services.license_status')"
                :value="Status::tryFrom($this->healthcareService->licensedHealthcareService['status'])?->label() ?? $this->healthcareService->licensedHealthcareService['status']"
            />
        </div>
    @endif
@endsection

@section('healthcare-service-actions')
    @can('update', $this->healthcareService)
        <a href="{{ route('healthcare-services.update', [legalEntity(), $divisionId, $healthcareServiceId]) }}" class="button-primary">
            {{ __('forms.update') }}
        </a>
    @endcan

    @can('activate', $this->healthcareService)
        <button
            type="button"
            @click="
                serviceId = {{ $this->healthcareService->getKey() }};
                actionType = 'activate';
                actionTitle = @js(__('healthcare-services.modals.activate.title'));
                actionButtonText = @js(__('forms.activate'));
                textConfirmation = @js(__('healthcare-services.modals.activate.confirmation_text'));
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
                actionTitle = @js(__('healthcare-services.modals.deactivate.title'));
                actionButtonText = @js(__('forms.deactivate'));
                textConfirmation = @js(__('healthcare-services.modals.deactivate.confirmation_text'));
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
        actionTitle: '',
        actionButtonText: '',
        textConfirmation: ''
    }"
>
    @include('livewire.division.healthcare-service.healthcare-service', [
        'title' => __('forms.service') . ' ' . $this->healthcareService->uuid,
        'dictionaries' => dictionary()->basics()->getMultipleFormatted($this->dictionaryNames, onlyActive: false)->toArray() + $dictionaries,
    ])
    @include('livewire.division.healthcare-service.modal.confirmation-modal')
</div>
