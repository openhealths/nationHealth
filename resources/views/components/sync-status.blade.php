@props(['batchIds' => [], 'entities' => [], 'action' => 'checkSyncStatus'])

@php($realtime = realtimeUpdatesEnabled())
<div
    {{ $attributes }}
    @if ($realtime)
        @if ($slot->isEmpty()) hidden @endif
        data-livewire-background-actions="{{ $action }}"
        x-data="syncStatus({{ legalEntity()->id }})"
        @if ($entities)
            data-sync-entities="{{ implode(',', $entities) }}"
        @else
            data-sync-batches="{{ implode(',', $batchIds) }}"
        @endif
        wire:poll.30s="{{ $action }}"
    @endif
>
    {{ $slot }}
    @if (!$realtime)
        <x-buttons.check-status :action="$action" />
    @endif
</div>
