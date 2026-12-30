@props(['action'])

<button type="button" class="button-minor" wire:click="{{ $action }}" wire:loading.attr="disabled" wire:target="{{ $action }}">
    {{ __('forms.check_status') }}
</button>
