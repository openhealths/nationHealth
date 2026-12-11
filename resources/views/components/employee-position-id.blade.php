@props(['value'])

<div
    x-data="{
        copied: false,
        failed: false,
        resetTimer: null,

        async copy(value) {
            try {
                await navigator.clipboard.writeText(value);
                this.copied = true;
                this.failed = false;
                clearTimeout(this.resetTimer);
                this.resetTimer = setTimeout(() => {
                    this.copied = false;
                }, 3000);
            } catch {
                this.copied = false;
                this.failed = true;
                this.$nextTick(() => this.$refs.fullId.select());
            }
        },

        destroy() {
            clearTimeout(this.resetTimer);
        }
    }"
>
    <button
        type="button"
        data-id="{{ $value }}"
        aria-label="{{ __('employees.copy_position_id') }}: {{ $value }}"
        title="{{ __('employees.copy_position_id') }}"
        class="inline-flex cursor-pointer items-center gap-1.5 rounded-md bg-gray-100 px-2 py-1 text-xs text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600"
        @click="copy($el.dataset.id)"
    >
        <span class="inline-flex items-center gap-1 whitespace-nowrap">
            ID:
            <span class="max-w-[14ch] truncate font-mono">
                {{ $value }}
            </span>
        </span>
        <span x-show="! copied">
            @icon('copy', 'size-3.5')
        </span>
        <span x-show="copied" x-cloak>
            @icon('check', 'size-3.5')
        </span>
    </button>
    <span class="sr-only" role="status" x-text="copied ? @js(__('employees.id_copied')) : ''"></span>
    <label x-show="failed" x-cloak class="mt-1 block text-xs">
        {{ __('employees.copy_id_manually') }}
        <input x-ref="fullId" type="text" readonly value="{{ $value }}" class="input" />
    </label>
</div>
