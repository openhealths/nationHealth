@props(['href' => null, 'anchor' => null])

<div
    x-data="{
        open: false,

        close(focusAfter) {
            if (!this.open) return;

            this.open = false;
            focusAfter && focusAfter.focus();
        }
    }"
    @keydown.escape.prevent.stop="close($refs.button)"
    @focusin.window="!$el.contains($event.target) && close()"
    x-id="['record-actions']"
    class="relative flex justify-center"
>
    <button
        type="button"
        @click="open = !open"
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
        @click.outside="if (! $refs.button.contains($event.target)) close()"
        :id="$id('record-actions')"
        @if ($anchor)
            x-anchor.fixed.bottom-end.offset.4="{{ $anchor }}"
        @endif
        @class([
            'z-50 border border-gray-200 bg-white dark:border-gray-600 dark:bg-gray-700',
            'w-max min-w-40 max-w-[calc(100vw-1rem)] overflow-hidden rounded-md shadow-sm [&>.dropdown-item]:whitespace-nowrap' => $anchor,
            'absolute right-0 top-full mt-2 w-56 rounded-md py-1 shadow-md' => !$anchor,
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
