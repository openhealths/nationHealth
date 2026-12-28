<div id="composition-actions" class="space-y-4">
    @error('form.guard')
        <p class="text-error" role="alert">{{ $message }}</p>
    @enderror
    <div class="flex flex-wrap items-center gap-4 sm:gap-6">
        @if (!$compositionId)
            <button
                type="button"
                class="button-primary-outline-red"
                wire:click="discard"
                wire:confirm="{{ __('compositions.wizard.discard') }}"
            >
                {{ __('forms.delete') }}
            </button>
        @elseif ($this->canDelete)
            <button
                type="button"
                class="button-primary-outline-red"
                wire:click="delete"
                wire:confirm="{{ __('compositions.wizard.delete_draft') }}"
                wire:loading.attr="disabled"
            >
                {{ __('forms.delete') }}
            </button>
        @endif
        <button
            type="button"
            class="button-outline-primary gap-2 disabled:cursor-not-allowed disabled:opacity-50"
            wire:click="save"
            wire:loading.attr="disabled"
            @disabled(!$this->isReadyToSave)
            title="{{ __('compositions.actions.save_draft') }}"
        >
            @icon('archive', 'size-4')
            {{ __('forms.save') }}
        </button>
        <button
            type="button"
            class="button-primary"
            wire:click="create"
            wire:loading.attr="disabled"
            @disabled(!$this->isReadyToSave)
            title="{{ __('compositions.actions.submit') }}"
        >
            {{ __('forms.create') }}
        </button>
    </div>
</div>
