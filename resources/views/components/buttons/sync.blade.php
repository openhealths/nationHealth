@props(['retry' => false, 'variant' => 'default', 'entities' => [], 'batchIds' => [], 'remote' => false])

@php($watchRemote = $remote && ($entities || $batchIds))

@if ($watchRemote)
    <div class="contents" x-data="remoteSyncButton(@js($retry))" wire:key="remote-sync-{{ implode(',', $entities ?: $batchIds) }}">
@endif

<button
    @disabled($batchIds !== [])
    @if ($watchRemote) x-bind:disabled="disabled" @endif
    {{ $attributes->merge([
        'type' => 'button',
        'class' => $variant === 'link' ? 'button-sync-link' : 'button-sync gap-2 whitespace-nowrap',
    ]) }}
>
    @icon('refresh', 'size-4')
    @if ($watchRemote)
        <span x-show="!retry">{{ __('forms.synchronise_with_eHealth') }}</span>
        <span x-show="retry" x-cloak>{{ __('forms.sync_retry') }}</span>
    @elseif ($slot->isEmpty())
        {{ $retry ? __('forms.sync_retry') : __('forms.synchronise_with_eHealth') }}
    @else
        {{ $slot }}
    @endif
</button>

@if ($watchRemote)
        <template x-if="watching">
            <x-sync-status :entities="$entities" :batch-ids="$batchIds" />
        </template>
    </div>
@elseif ($entities || $batchIds)
    <x-sync-status :entities="$entities" :batch-ids="$batchIds" />
@endif
