@props(['href' => null])

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class('button-primary gap-2') }}>
        @icon('plus', 'size-4')
        {{ $slot }}
    </a>
@else
    <button {{ $attributes->merge(['type' => 'button'])->class('button-primary gap-2') }}>
        @icon('plus', 'size-4')
        {{ $slot }}
    </button>
@endif
