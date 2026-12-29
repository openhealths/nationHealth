@use('App\Enums\Composition\CompositionJobStatus')
@if ($compositionLinkId)
    @if ($asyncJobStatus === CompositionJobStatus::PENDING->value)
        <x-submission-updates :ids="[$compositionLinkId]" action="refreshSubmissionStatus" />
    @endif
    <livewire:components.submission-status
        :record-type="\App\Models\MedicalEvents\Sql\Composition::class"
        :record-id="$compositionId"
        :record-status-label="$asyncJobStatus"
        :submission-id="$compositionLinkId"
        :key="'composition-submission-' . $compositionLinkId . '-' . $asyncJobStatus"
    />
@endif
@if ($asyncJobErrors)
    <p class="text-error" role="alert">{{ implode(' ', $asyncJobErrors) }}</p>
    @if ($this->canRecover)
        <button
            type="button"
            class="button-outline-primary"
            wire:click="recoverSubmission"
            wire:loading.attr="disabled"
        >
            {{ __('compositions.async.retry_read') }}
        </button>
    @endif
@elseif ($asyncJobStatus === CompositionJobStatus::PENDING->value)
    <p role="status" class="text-sm text-gray-700 dark:text-gray-300">
        {{ __($compositionUuid ? 'compositions.async.signing' : 'compositions.async.creating_draft', ['status' => CompositionJobStatus::PENDING->label()]) }}
    </p>
@endif
