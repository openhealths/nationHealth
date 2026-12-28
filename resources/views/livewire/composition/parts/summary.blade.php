@use('App\Enums\Composition\CompositionType')
@use('App\Livewire\Composition\Forms\CompositionTempDisabilityForm')
@php
    $dateFormat = config('app.date_format');
    $fields = [
        'number' => $record->title,
        'identifier' => $record->uuid,
        'status' => $record->status->label(),
        'type' => $record->type?->label(),
        'category' => $record->categoryLabel,
        'date' => $record->compositionDateFormatted,
        'period_start' => $record->eventPeriodStartDate,
        'period_end' => $record->eventPeriodEndDate,
        'subject' => $record->subjectUuid,
        'focus' => $record->reviewFocusUuid,
        'author' => $record->authorUuid,
        'custodian' => $record->custodian?->value,
        'encounter' => $record->encounterUuid,
        'episodeOfCare' => $record->episodeOfCareUuid,
        'inform_with' => $record->informWithUuid,
        'newborn_birth_date' => $record->newbornBirthDate?->format($dateFormat),
        'newborn_sex' => $record->newbornSex,
        'treatment_violation' => filled($record->treatmentViolation) ? CompositionTempDisabilityForm::violationLabel($record) : null,
    ];
@endphp
<dl class="grid gap-4 sm:grid-cols-2">
    @foreach (array_filter($fields, 'filled') as $field => $value)
        <div>
            <dt class="record-inner-label">
                {{ __($field === 'focus' && $record->type === CompositionType::NEWBORN ? 'compositions.create_newborn.mother' : 'compositions.detail.' . $field) }}
            </dt>
            <dd class="record-inner-value break-words">{{ $value }}</dd>
        </div>
    @endforeach
    @foreach ($record->relatedIdentifiers as $identifier)
        @php($target = $this->relatedDocuments->get($identifier->value))
        <div>
            <dt class="record-inner-label">{{ __('compositions.detail.relates_to') }} · {{ $record->relationLabel($identifier->pivot->code) }}</dt>
            <dd class="record-inner-value wrap-anywhere">
                @if ($target)
                    @php($prefix = $target->prepersonId ? 'prepersons.compositions' : 'persons.compositions')
                    @php($params = [legalEntity(), $target->prepersonId ?? $target->personId])
                    <a
                        class="underline"
                        href="{{ route($prefix . '.view', [...$params, $target]) }}"
                    >{{ $target->title ?: $target->uuid }}</a>
                    <p>{{ __('compositions.detail.episodeOfCare') }}: {{ $target->episodeOfCareUuid }}</p>
                    <p>{{ __('compositions.detail.encounter') }}: {{ $target->encounterUuid }}</p>
                @else
                    {{ $identifier->value }}
                @endif
                @can('viewAny', \App\Models\MedicalEvents\Sql\Composition::class)
                    @php($card = $target ?? $record)
                    <a
                        class="block underline"
                        href="{{ route(($card->prepersonId ? 'prepersons' : 'persons') . '.compositions', [legalEntity(), $card->prepersonId ?? $card->personId, 'encounter' => $target?->encounterUuid]) }}"
                    >
                        {{ __('compositions.actions.related_access') }}
                    </a>
                @endcan
            </dd>
        </div>
    @endforeach
    @if ($record->treatmentViolationDate)
        <div>
            <dt class="record-inner-label">{{ __('compositions.create_temp_disability.violation_date') }}</dt>
            <dd>{{ $record->treatmentViolationDate->format($dateFormat) }}</dd>
        </div>
    @endif
</dl>
@foreach (['is_accident', 'is_intoxicated', 'is_foreign_treatment', 'is_force_renew'] as $flag)
    @if ($record->$flag !== null)
        <p class="mt-3">
            {{ __('compositions.detail.flags.' . $flag) }}: {{ __($record->$flag ? 'forms.yes' : 'forms.no') }}
        </p>
    @endif
@endforeach
@if ($record->integrations->isNotEmpty())
    <h3 class="mt-6 font-semibold">{{ __('compositions.integration.title') }}</h3>
@endif
@foreach ($record->integrations as $integration)
    <div class="record-inner-card mt-4 p-4" wire:key="composition-integration-{{ $integration->id }}">
        <p>{{ __('compositions.integration.component') }}: {{ $integration->component }}</p>
        <p>{{ __('compositions.integration.type') }}: {{ $integration->type }}</p>
        <p>
            {{ __('compositions.integration.status') }}: {{ $integration->integrationStatus ?: $integration->taskStatus ?: '-' }}
        </p>
        @if ($integration->taskStatus && $integration->integrationStatus)
            <p>{{ __('compositions.integration.task_status') }}: {{ $integration->taskStatus }}</p>
        @endif
        @if (filled($integration->statusMessage))
            <p>{{ $integration->statusMessage }}</p>
        @endif
        @if (filled($integration->statusCode))
            <p>{{ __('compositions.integration.code') }}: {{ $integration->statusCode }}</p>
        @endif
        @if ($integration->ehealthUpdatedAt)
            <p>
                {{ __('compositions.integration.updated') }}: {{ $integration->ehealthUpdatedAt->setTimezone(config('app.timezone'))->format('d.m.Y H:i:s') }}
            </p>
        @endif
        @foreach (['SL_REG_DATETIME', 'SL_START', 'SL_STOP', 'IC_NUM'] as $key)
            @if (is_scalar($integration->details[$key] ?? null))
                <p>{{ __('compositions.integration.' . $key) }}: {{ $integration->details[$key] }}</p>
            @endif
        @endforeach
        @if (filled($integration->recordNumber))
            <p>{{ __('compositions.integration.erln_number') }}: {{ $integration->recordNumber }}</p>
        @endif
    </div>
@endforeach
