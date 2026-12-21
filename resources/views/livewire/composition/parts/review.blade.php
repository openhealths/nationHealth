@use('App\Enums\Composition\CompositionJobStatus')
@include('livewire.composition.parts.submission')
@if ($asyncJobErrors)
    @if (!$compositionUuid && $asyncJobStatus === CompositionJobStatus::FAILED->value)
        <div class="flex flex-wrap gap-4">
            @if ($this->canEdit)
                <a
                    class="button-outline-primary"
                    href="{{ route("$family.compositions.edit", [...$card, $compositionId]) }}"
                >{{ __('compositions.actions.edit_draft') }}</a>
            @endif
            @if ($this->canIssue)
                <a href="{{ $this->createUrl }}" class="button-primary">{{ __($labels . '.restart') }}</a>
            @endif
        </div>
    @endif
@endif
@if ($this->isReviewable)
    <div class="space-y-5">
        <details class="text-gray-900 dark:text-gray-100">
            <summary class="mb-5 cursor-pointer font-semibold">
                {{ $record->status->label() }} · {{ $record->title ?: $record->uuid }}
            </summary>
            @include('livewire.composition.parts.summary')
        </details>
        @if ($signing && $this->canIssue && auth()->user()->can('sign', $record))
            <p class="text-sm text-gray-700 dark:text-gray-200">{{ __('compositions.async.draft_ready') }}</p>
        @endif
        <div class="flex flex-wrap items-center gap-5">
            @if ($signing && $this->canIssue)
                <a href="{{ $this->createUrl }}" class="button-minor">{{ __($labels . '.restart') }}</a>
            @endif
            @if ($record->isPrintable)
                <button
                    type="button"
                    wire:click="loadPrintForm"
                    wire:loading.attr="disabled"
                    class="button-outline-primary gap-2"
                >
                    @icon('printer', 'size-4')
                    {{ __('compositions.wizard.print') }}
                </button>
            @endif
            @if ($signing && $this->canIssue && auth()->user()->can('sign', $record))
                <button
                    type="button"
                    wire:click="openSigningModal"
                    wire:loading.attr="disabled"
                    class="button-primary"
                    title="{{ __('forms.sign_with_KEP') }}"
                >
                    {{ __('forms.sign') }}
                </button>
            @elseif (!$signing && $this->canIssue && auth()->user()->can('sign', $record))
                <a
                    class="button-primary"
                    href="{{ $this->createUrl }}?draft={{ $record->uuid }}"
                >{{ __('forms.sign_with_KEP') }}</a>
            @endif
        </div>
    </div>
@endif
