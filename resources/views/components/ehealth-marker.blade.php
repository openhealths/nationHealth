@props(['scope' => 'form'])

@php($description = __($scope === 'mixed' ? 'ehealth-marking.mixed' : 'ehealth-marking.form'))

<span
    x-data="{ open: false, description: @js($description) }"
    x-id="['ehealth-tip']"
    class="inline-flex shrink-0 align-middle"
>
    <button
        type="button"
        x-ref="mark"
        @pointerenter="if ($event.pointerType !== 'touch') open = true"
        @pointerleave="if ($event.pointerType !== 'touch') open = false"
        @focus="if ($el.matches(':focus-visible')) open = true"
        @blur="open = false"
        @pointerup="if ($event.pointerType === 'touch') open = !open"
        @keydown.enter.prevent="open = true"
        @keydown.space.prevent="open = true"
        @keydown.escape="if (open) { $event.stopPropagation(); open = false }"
        @click.outside="open = false"
        aria-label="{{ __('ehealth-marking.label') }}"
        :aria-describedby="open ? $id('ehealth-tip') : null"
        class="inline-flex cursor-help rounded-sm focus-visible:outline-2"
    >
        <img src="{{ asset('images/nhsu-mark.svg') }}" alt="" class="h-7 w-auto" />
    </button>
    <template x-if="open">
        <template x-teleport="body">
            <span
                :id="$id('ehealth-tip')"
                role="tooltip"
                x-text="description"
                x-anchor.fixed.bottom-start.offset.6="$refs.mark"
                class="pointer-events-none z-[100] max-w-64 rounded-lg border border-gray-200 bg-white px-3 py-2 text-start text-sm font-normal leading-snug text-gray-600 shadow-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
            ></span>
        </template>
    </template>
</span>
