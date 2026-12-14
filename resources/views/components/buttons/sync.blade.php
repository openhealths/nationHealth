@props(['retry' => false])

<button {{ $attributes->merge(['type' => 'button'])->class('button-sync gap-2 whitespace-nowrap') }}>
    @icon('refresh', 'size-4')
    @if ($slot->isEmpty())
        {{ $retry ? __('forms.sync_retry') : __('forms.synchronise_with_eHealth') }}
    @else
        {{ $slot }}
    @endif
</button>
