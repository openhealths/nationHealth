@use(App\Enums\Party\VerificationStatus)

@props([
    'status' => null,
    'prefix' => '',
    'label' => null,
])

@php
    $verificationStatus = $status instanceof VerificationStatus ? $status : VerificationStatus::tryFrom((string) $status);
    $isEmpty = $status === null || $status === '' || $status === '-';
    $text = $isEmpty ? '-' : ($label ?: ($verificationStatus?->label() ?? $status));
@endphp

@if (!$isEmpty)
    <span class="{{ $verificationStatus?->color() ?? 'badge-dark' }} whitespace-nowrap">
        @if($prefix)
            <span class="opacity-75 mr-1">{{ $prefix }}</span>
        @endif
        {{ $text }}
    </span>
@else
    <span class="text-gray-400">-</span>
@endif
