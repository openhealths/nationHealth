@props(['ids', 'action'])

@php($submissionIds = implode(',', array_filter($ids)))
@if ($submissionIds !== '' && realtimeUpdatesEnabled())
    <span
        hidden
        wire:key="submission-updates-{{ $action }}-{{ $submissionIds }}"
        x-data="submissionUpdates({{ auth()->id() }}, '{{ $action }}')"
        data-submission-ids="{{ $submissionIds }}"
        data-livewire-background-actions="{{ $action }}"
    ></span>
@endif
