@props(['icon', 'href' => null, 'danger' => false])

@php
    $attributes = $attributes->class([
        'flex w-full cursor-pointer flex-nowrap items-center gap-2 px-4 py-2.5 text-left text-sm transition-colors dark:hover:bg-gray-600',
        'text-gray-600 hover:bg-gray-50 dark:text-gray-200' => !$danger,
        'text-red-600 hover:bg-red-50 dark:text-red-400' => $danger,
    ]);
@endphp

@if ($href)
    <a href="{{ $href }}" @click="close($refs.button)" {{ $attributes }}>
        @icon($icon, 'size-5 shrink-0')
        {{ $slot }}
    </a>
@else
    <button type="button" @click="close($refs.button)" {{ $attributes }}>
        @icon($icon, 'size-5 shrink-0')
        {{ $slot }}
    </button>
@endif
