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

@section('healthcare-service-registration')
    <dl class="form-row-2">
        <div>
            <dt class="default-label">
                {{ __('forms.ehealth_id') }}
            </dt>
            <dd class="record-inner-value">
                {{ $this->healthcareService->uuid }}
            </dd>
        </div>
        <div>
            <dt class="default-label">
                {{ __('healthcare-services.status') }}
            </dt>
            <dd class="record-inner-value">
                {{ $this->healthcareService->status->label() }}
            </dd>
        </div>
        @if (filled($this->healthcareService->licensedHealthcareService['status'] ?? null))
            <div>
                <dt class="default-label">
                    {{ __('healthcare-services.license_status') }}
                </dt>
                <dd class="record-inner-value">
                    {{ Status::tryFrom($this->healthcareService->licensedHealthcareService['status'])?->label() ?? $this->healthcareService->licensedHealthcareService['status'] }}
                </dd>
            </div>
        @endif
    </dl>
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
