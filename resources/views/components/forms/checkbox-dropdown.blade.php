@props([
    'options' => [],
    'optionText' => null,
    'label' => null,
    'isRequired' => false,
    'button' => null,
    'submit' => null,
])

{{--
  A searchable list of checkboxes that opens from a form field when label is given, otherwise from a button with the
  button text. The field is bound with wire:model and shows the errors of that property and of its items.
  Options are value => label; optionText is a translation key that gets the label as :name for the option text.
  The submit button under the options dispatches submit-selection with the chosen values.
--}}
<div
    {{ $attributes->class(['relative', 'form-group group min-w-0' => $label]) }}
    x-data="{
        open: false,
        search: '',
        selected: [],

        get selectedLabels() {
            const selectedValues = new Set(this.selected.map(String));

            return this.optionElements()
                .filter((option) => selectedValues.has(option.dataset.optionValue))
                .map((option) => option.dataset.optionLabel);
        },

        get hasMatches() {
            return this.optionElements().some((option) => this.matchesSearch(option.dataset.optionLabel));
        },

        optionElements() {
            return Array.from(this.$root.querySelectorAll('[data-option-label]'));
        },

        matchesSearch(label) {
            return label.toLowerCase().includes(this.search.trim().toLowerCase());
        },

        toggle() {
            if (this.open) {
                this.close();

                return;
            }

            this.open = true;
            this.$nextTick(() => this.$refs.search.focus());
        },

        close() {
            this.open = false;
            this.search = '';
        },
    }"
    x-modelable="selected"
    x-id="['checkbox-dropdown', 'checkbox-dropdown-trigger', 'checkbox-dropdown-search']"
    :class="{ 'z-50!': open }"
    @click.outside="close()"
    @keydown.escape.prevent.stop="
        close();
        $refs.trigger.focus();
    "
>
    <button
        type="button"
        x-ref="trigger"
        @click="toggle()"
        :id="$id('checkbox-dropdown-trigger')"
        :aria-expanded="open"
        :aria-controls="$id('checkbox-dropdown')"
        @class([
            'input-select peer relative h-auto min-h-10.5 text-left whitespace-normal! overflow-visible! wrap-break-word' => $label,
            'input-error' => $label && $errors->hasAny([$attributes->wire('model')->value(), $attributes->wire('model')->value() . '.*']),
            'button-primary gap-2' => !$label,
        ])
    >
        @if ($label)
            <span x-show="selected.length === 0"> {{ __('forms.select') }} </span>
            <span x-text="selectedLabels.join(', ')"></span>
            <span
                aria-hidden="true"
                class="pointer-events-none absolute top-1/2 right-3 h-2 w-2 -translate-y-1/2 rotate-45 border-r-2 border-b-2 border-gray-500 dark:border-gray-400"
            ></span>
        @else
            @icon('plus', 'size-4')
            {{ $button }}
        @endif
    </button>

    @if ($label)
        <label :for="$id('checkbox-dropdown-trigger')" class="label">
            {{ $label }}
            @if ($isRequired)
                <span aria-hidden="true"> *</span>
            @endif
        </label>
        @error($attributes->wire('model')->value())
            <p class="text-error">{{ $message }}</p>
        @enderror
        @error($attributes->wire('model')->value() . '.*')
            <p class="text-error">{{ $message }}</p>
        @enderror
    @endif

    <div
        x-show="open"
        x-cloak
        :id="$id('checkbox-dropdown')"
        x-anchor.{{ $label ? 'bottom-end' : 'bottom-start' }}.offset.4="$refs.trigger"
        class="dropdown-menu mt-0! w-80 max-w-[calc(100vw-2rem)]"
    >
        <div class="p-4">
            <div class="relative">
                @icon('search', 'pointer-events-none absolute start-3 top-1/2 size-5 -translate-y-1/2 text-blue-600 dark:text-blue-400')
                <input
                    type="search"
                    :id="$id('checkbox-dropdown-search')"
                    x-model="search"
                    x-ref="search"
                    @keydown.enter.prevent
                    class="h-9 w-full rounded-lg border border-blue-400 bg-white ps-10 pe-3 text-sm text-gray-900 focus:border-blue-600 focus:ring-blue-600 dark:bg-gray-700 dark:text-white"
                    aria-label="{{ __('forms.search_placeholder') }}"
                    placeholder="{{ __('forms.search_placeholder') }}"
                />
            </div>

            <div class="custom-scrollbar my-2 max-h-40 overflow-y-auto overscroll-contain">
                @foreach ($options as $value => $optionLabel)
                    <label
                        x-show="matchesSearch($el.dataset.optionLabel)"
                        data-option-value="{{ $value }}"
                        data-option-label="{{ $optionLabel }}"
                        class="relative flex h-10 cursor-pointer items-center gap-2 rounded-md pe-1 text-sm text-gray-900 hover:bg-gray-50 dark:text-white dark:hover:bg-gray-600"
                    >
                        <input type="checkbox" x-model="selected" value="{{ $value }}" class="peer sr-only" />
                        <span
                            aria-hidden="true"
                            class="flex size-5 shrink-0 items-center justify-center rounded-md border border-blue-300 text-transparent peer-checked:border-blue-700 peer-checked:bg-blue-700 peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-blue-400 peer-focus-visible:ring-inset dark:border-blue-400"
                        >
                            @icon('check', 'size-4')
                        </span>
                        <span
                            class="line-clamp-2 leading-5"
                            title="{{ $optionText ? __($optionText, ['name' => $optionLabel]) : $optionLabel }}"
                        >
                            {{ $optionText ? __($optionText, ['name' => $optionLabel]) : $optionLabel }}
                        </span>
                    </label>
                @endforeach
            </div>
            <p x-show="! hasMatches" class="mb-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('forms.nothing_found') }}
            </p>

            @if ($submit)
                <button
                    type="button"
                    class="button-primary"
                    :disabled="selected.length === 0"
                    @click="$dispatch('submit-selection', selected)"
                >
                    {{ $submit }}
                </button>
            @endif
        </div>
    </div>
</div>
