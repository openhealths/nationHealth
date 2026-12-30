@use('App\Enums\Composition\CompositionStatus')
@use('App\Enums\Composition\CompositionType')
@use('App\Models\MedicalEvents\Sql\Composition')

@php
    $routePrefix = $prepersonId ? 'prepersons.compositions' : 'persons.compositions';
    $parameters = [legalEntity(), $prepersonId ?? $personId, $record];
    $canView = auth()->user()->can('view', $record);
@endphp

<div class="record-inner-action-col not-has-[button]:hidden">
    <x-patient.record-actions scrollable hide-if-empty>
        @if ($canView && !$record->uuid)
            <x-patient.record-action icon="eye" :href="route($routePrefix . '.view', $parameters)" wire:navigate>
                {{ __('forms.view_details') }}
            </x-patient.record-action>
        @elseif ($canView)
            <x-patient.record-action icon="eye" wire:click="viewComposition('{{ $record->uuid }}')">
                {{ __('forms.view_details') }}
            </x-patient.record-action>
        @endif
        @if ($this->canCreateMedicalEvents)
            @can('update', [$record, $this->patient()])
                <x-patient.record-action icon="edit" :href="route($routePrefix . '.edit', $parameters)">
                    {{ __('compositions.actions.edit_draft') }}
                </x-patient.record-action>
            @endcan
        @endif
        @if ($this->canCreateMedicalEvents && auth()->user()->can('reopenSubmission', [$record, $this->patient()]))
            @php($birth = $record->latestSubmission->compositionType === CompositionType::NEWBORN)
            <x-patient.record-action
                icon="info-circle"
                href="{{ $birth ? $this->createNewbornUrl : $this->createTempDisabilityUrl }}?job={{ rawurlencode($record->latestSubmission->remoteJobId) }}"
            >
                {{ __('encounters.submission.details') }}
            </x-patient.record-action>
        @elseif (auth()->user()->can('viewRejection', [$record, $this->patient()]))
            <x-patient.record-action icon="info-circle" wire:click="openRejectionDetails({{ $record->id }}, {{ $record->latestSubmission->id }})">
                {{ __('encounters.submission.details') }}
            </x-patient.record-action>
        @endif
        @if ($canView && $record->hasReadContext)
            @if ($record->isPrintable)
                <x-patient.record-action icon="printer" wire:click="loadPrintForm('{{ $record->uuid }}')">
                    {{ __('compositions.actions.print') }}
                </x-patient.record-action>
            @endif
            <x-patient.record-action icon="refresh" wire:click="refreshIntegration('{{ $record->uuid }}')">
                {{ __('compositions.actions.refresh_integration') }}
            </x-patient.record-action>
            @if ($this->canCreateMedicalEvents)
                @can('sign', $record)
                    @if ($record->type === CompositionType::NEWBORN && $prepersonId && $record->sectionFocusUuid)
                        @can('createNewborn', Composition::class)
                            <x-patient.record-action
                                icon="check-circle"
                                href="{{ $this->createNewbornUrl }}?draft={{ $record->uuid }}"
                            >
                                {{ __('forms.sign_with_KEP') }}
                            </x-patient.record-action>
                        @endcan
                    @elseif ($record->type === CompositionType::TEMP_DISABILITY)
                        @can('createTempDisability', Composition::class)
                            <x-patient.record-action
                                icon="check-circle"
                                href="{{ $this->createTempDisabilityUrl }}?draft={{ $record->uuid }}"
                            >
                                {{ __('forms.sign_with_KEP') }}
                            </x-patient.record-action>
                        @endcan
                    @endif
                @endcan
            @endif
        @endif
        @if ($this->canCreateMedicalEvents)
            @if ($canView && $record->status === CompositionStatus::FINAL && $record->type === CompositionType::TEMP_DISABILITY)
                @can('createTempDisability', Composition::class)
                    <x-patient.record-action
                        icon="plus"
                        href="{{ $this->createTempDisabilityUrl }}?continueFrom={{ $record->uuid }}"
                    >
                        {{ __('compositions.actions.continue') }}
                    </x-patient.record-action>
                @endcan
            @endif
            @can('resendErln', $record)
                <x-patient.record-action icon="refresh" wire:click="openErlnResendModal('{{ $record->uuid }}')">
                    {{ __('compositions.actions.resend_erln') }}
                </x-patient.record-action>
            @endcan
            @can('cancel', $record)
                <x-patient.record-action
                    icon="alert-circle"
                    danger
                    wire:click="openCancellationModal('{{ $record->uuid }}')"
                >
                    {{ __('compositions.actions.cancel') }}
                </x-patient.record-action>
            @endcan
        @endif
    </x-patient.record-actions>
</div>
