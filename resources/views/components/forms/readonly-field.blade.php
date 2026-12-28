@props(['label', 'value' => null])
<div {{ $attributes->class('min-w-0 self-end') }}>
    <div class="text-xs text-gray-700 dark:text-gray-300">{{ $label }}</div>
    <div class="input wrap-anywhere">{{ filled($value) ? $value : '—' }}</div>
</div>
