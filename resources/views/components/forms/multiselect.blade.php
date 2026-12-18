@props([
    'bind',
    'alpineModel' => null,
    'options' => [],
    'label' => null,
    'placeholder' => null,
    'live' => false,
    'id' => null,
    'showAllIfEmpty' => false,
    'initial' => null,
    'searchable' => false,
    'allowCustom' => false,
    'customValuePattern' => null,
    'customValueError' => null,
])

@php
    $elementId = $id ?? $bind;
@endphp

{{--
  Avoid $wire.entangle() for arrays/objects: Livewire clones via JSON.stringify,
  which can RPC-call missing toJSON on the $wire proxy and crash the page.
--}}
<div
    {{ $attributes->merge(['class' => 'relative w-full']) }}
    @if ($alpineModel)
        x-modelable="selected"
        x-model="{{ $alpineModel }}"
    @endif
    :class="{ 'z-50': open }"
    x-data="{
        open: false,
        selected: [],
        options: @js($options),
        searchValue: '',
        @if ($allowCustom)
        @if ($customValuePattern)
        invalidCustomValue: false,
        @endif
        addCustomValue() {
            const value = this.searchValue.trim();

            if (! value) {
                return;
            }

            @if ($customValuePattern)
            this.invalidCustomValue = ! new RegExp(@js($customValuePattern), 'i').test(value);

            if (this.invalidCustomValue) {
                return;
            }
            @endif

            const key = Object.keys(this.options).find(option => option.toLowerCase() === value.toLowerCase()) ?? value;
            this.options = { ...this.options, [key]: this.options[key] ?? value };

            if (! this.selected.includes(key)) {
                this.selected = [...this.selected, key];
            }

            this.searchValue = '';
        },
        @endif
        get filteredOptions() {
            const searchValue = this.searchValue.trim().toLowerCase();

            if (! searchValue) {
                return this.options;
            }

            return Object.fromEntries(
                Object.entries(this.options).filter(([value, label]) =>
                    String(value).toLowerCase().includes(searchValue) || String(label).toLowerCase().includes(searchValue)
                )
            );
        },
        get displayText() {
            const selectedArr = Array.isArray(this.selected) ? this.selected : [];
            if (selectedArr.length === 0) {
                return @if($showAllIfEmpty) Object.values(this.options).join(', ') @else '{{ $placeholder ?? __('forms.select') }}' @endif;
            }
            return selectedArr.map(val => this.options[val] ?? val).join(', ');
        }
    }"
    x-init="
        @if ($initial !== null || $alpineModel)
            selected = @js($initial ?? []);
        @else
            $nextTick(() => {
                const wireValue = $wire.get('{{ $bind }}');
                if (Array.isArray(wireValue)) {
                    selected = [...wireValue];
                }
            });
        @endif
        @if (!$alpineModel)
        $watch('selected', (val) => {
            const next = Array.isArray(val) ? [...val] : val;
            if (JSON.stringify(next) === JSON.stringify($wire.get('{{ $bind }}'))) {
                return;
            }
            $wire.set('{{ $bind }}', next, {{ $live ? 'true' : 'false' }});
        });
        @endif
    "
    x-effect="$dispatch('open-changed', { open })"
    @click.outside="open = false"
>
    @if ($label)
        <label for="{{ $elementId }}" class="label mb-1">{{ $label }}</label>
    @endif
    <div class="relative">
        <input
            type="text"
            id="{{ $elementId }}"
            class="input-select peer"
            :placeholder="'{{ $placeholder ?? __('forms.select') }}'"
            @click="open = ! open"
            :value="displayText"
            readonly
        />
        <span
            aria-hidden="true"
            class="pointer-events-none absolute top-1/2 right-3 h-2 w-2 -translate-y-1/2 rotate-45 border-r-2 border-b-2 border-gray-500 dark:border-gray-400"
        ></span>

        <div
            x-show="open"
            x-cloak
            x-transition:enter="transition ease-out duration-100"
            x-transition:enter-start="transform opacity-0 scale-95"
            x-transition:enter-end="transform opacity-100 scale-100"
            x-transition:leave="transition ease-in duration-75"
            x-transition:leave-start="transform opacity-100 scale-100"
            x-transition:leave-end="transform opacity-0 scale-95"
            class="multiselect-dropdown absolute z-30 mt-2 max-h-60 w-full overflow-y-auto rounded-md border border-gray-200 shadow-lg dark:border-gray-600"
        >
            {{-- Search input for filtering options --}}
            @if ($searchable || $allowCustom)
                <div class="!bg-white px-3 pt-2 dark:!bg-gray-800">
                    {{-- sr-only deliberately hides the label visually while keeping it available to screen readers --}}
                    <label for="{{ $elementId }}-search" class="sr-only">{{ __('forms.search') }}</label>
                    <input
                        type="text"
                        id="{{ $elementId }}-search"
                        x-model="searchValue"
                        @if ($allowCustom)
                            @keydown.enter.prevent="addCustomValue()"
                        @endif
                        @if ($allowCustom && $customValuePattern)
                            @input="invalidCustomValue = false"
                            :aria-invalid="invalidCustomValue"
                            aria-describedby="{{ $elementId }}-custom-error"
                        @endif
                        class="input w-full placeholder:text-gray-400 dark:placeholder:text-gray-500"
                        placeholder="{{ $allowCustom ? ($placeholder ?? __('forms.search')) : __('forms.search') }}"
                    />
                    @if ($allowCustom && $customValuePattern)
                        <p
                            id="{{ $elementId }}-custom-error"
                            x-show="invalidCustomValue"
                            x-cloak
                            role="alert"
                            class="mt-1 text-sm text-red-600 dark:text-red-400"
                        >
                            {{ $customValueError }}
                        </p>
                    @endif
                    @if ($allowCustom)
                        <button
                            type="button"
                            @click="addCustomValue()"
                            :disabled="! searchValue.trim()"
                            class="button-primary mt-2 px-4! py-2! text-xs!"
                        >
                            {{ __('forms.add_to_search') }}
                        </button>
                    @endif
                </div>
            @endif

            <ul class="space-y-2 !bg-white px-3 py-2 text-sm text-gray-700 dark:!bg-gray-800 dark:text-gray-200">
                <template x-for="(optLabel, optValue) in filteredOptions" :key="optValue">
                    <li>
                        <label class="flex cursor-pointer items-center space-x-2 rounded p-1 hover:bg-gray-50 dark:hover:bg-gray-600">
                            <input
                                type="checkbox"
                                :value="optValue"
                                x-model="selected"
                                class="rounded-sm border-gray-300 text-blue-600 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-800 dark:checked:border-transparent dark:checked:bg-blue-600"
                            />
                            <span x-text="optLabel"></span>
                        </label>
                    </li>
                </template>
            </ul>
        </div>
    </div>
</div>
