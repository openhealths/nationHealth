@use('App\Enums\Status')

@php
    $action = 'show';

    $divisionId = $divisionForm->division['id'] ?? null;

    // Resolve only divisions of the legal entity authorized for this request.
    $division = legalEntity()->divisions()->findOrFail($divisionId);
    $divisionType = $dictionaries['DIVISION_TYPE'][$divisionForm->division['type']] ?? '';
@endphp

@extends('livewire.division.template.division')

@section('title')
    {{ $divisionType }} "{{ $divisionForm->division["name"] }}"
@endsection

@section('additional-buttons')
    <div
        wire:key="division-actions-{{ $divisionForm->division['id'] }}-{{ $statusLabel }}"
        class="flex items-center gap-2"
    >
        @can('update', $division)
            <a
                role="button"
                class="default-button inline-flex cursor-pointer items-center leading-none"
                href="{{ route('division.edit', [legalEntity(), $divisionForm->division['id']]) }}"
            >
                {{ __('forms.edit') }}
            </a>
        @endcan

        @can('activate', $division)
            <button
                x-on:click.prevent="
                    divisionId={{ $divisionId }};
                    textConfirmation=@js(__('divisions.modals.activate.confirmation_text'));
                    actionType='activate';
                    actionTitle=@js(__('divisions.modals.activate.title'));
                    actionButtonText=@js(__('forms.activate'));
                "
                class="alternative-button inline-flex cursor-pointer items-center leading-none"
            >
                {{ __('forms.activate') }}
            </button>
        @endcan

        @can('deactivate', $division)
            <button
                x-on:click.prevent="
                    divisionId={{ $divisionId }};
                    textConfirmation=@js(__('divisions.modals.deactivate.confirmation_text') . ($division->status === Status::UNSYNCED ? ' ' . __('divisions.modals.deactivate.unsynced_warning') : ''));
                    actionType='deactivate';
                    actionTitle=@js(__('divisions.modals.deactivate.title'));
                    actionButtonText=@js(__('forms.deactivate'));
                "
                class="alternative-button inline-flex cursor-pointer items-center leading-none"
            >
                {{ __('forms.deactivate') }}
            </button>
        @endcan

        @can('delete', $division)
            <button
                x-on:click.prevent="
                    divisionId={{ $divisionId }};
                    textConfirmation=@js(__('divisions.modals.delete.confirmation_text'));
                    actionType='delete';
                    actionTitle=@js(__('divisions.modals.delete.title'));
                    actionButtonText=@js(__('forms.delete'));
                "
                class="alternative-button inline-flex cursor-pointer items-center leading-none"
            >
                {{ __('forms.delete') }}
            </button>
        @endcan
    </div>
@endsection
