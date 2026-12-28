@props(['href' => null, 'scrollable' => false, 'hideIfEmpty' => false])

@php
    if ($hideIfEmpty && !$href && !$slot->hasActualContent()) {
        return;
    }
@endphp

<div
    x-data="{
        open: false,

        toggle() {
            if (this.open) {
                return this.close();
            }

            this.$refs.button.focus();
            this.open = true;
        },

        close(focusAfter) {
            if (! this.open) return;

            this.open = false;
            focusAfter && focusAfter.focus();
        },
    }"
    @keydown.escape.prevent.stop="close($refs.button)"
    @focusin.window="! $el.contains($event.target) && close()"
    x-id="['record-actions']"
    class="relative flex justify-center"
>
    <button
        type="button"
        @click="toggle()"
        x-ref="button"
        :aria-expanded="open"
        :aria-controls="$id('record-actions')"
        aria-label="{{ __('forms.actions') }}"
        class="record-inner-action-btn"
    >
        @icon('edit-user-outline', 'svg-hover-action w-5 h-5')
    </button>

    <div
        x-show="open"
        x-cloak
        x-ref="panel"
        x-transition.origin.top.right
        @if ($scrollable)
            x-anchor.bottom-end.offset.4="$refs.button"
        @else
            x-anchor.fixed.bottom-end.offset.4="$refs.button"
        @endif
        @click.outside="close($refs.button)"
        :id="$id('record-actions')"
        @class([
            'z-50 rounded-md border border-gray-200 bg-white py-1 shadow-md dark:border-gray-600 dark:bg-gray-700',
            'w-56' => !$scrollable,
            'w-72 max-h-[calc(50dvh-2rem)] max-w-[calc(100vw-2rem)] overflow-y-auto' => $scrollable,
        ])
    >
        @if ($href)
            <a
                href="{{ $href }}"
                wire:navigate
                @click="close()"
                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
            >
                @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                {{ __('forms.view_details') }}
            </a>
        @endif

        {{ $slot }}
    </div>
</div>
