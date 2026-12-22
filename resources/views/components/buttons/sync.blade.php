@props(['retry' => false, 'variant' => 'default'])

<button
    {{ $attributes->merge([
        'type' => 'button',
        'class' => $variant === 'link' ? 'button-sync-link' : 'button-sync gap-2 whitespace-nowrap',
    ]) }}
>
    @icon('refresh', 'size-4')
    @if ($slot->isEmpty())
        {{ $retry ? __('forms.sync_retry') : __('forms.synchronise_with_eHealth') }}
    @else
        {{ $slot }}
    @endif
</button>
