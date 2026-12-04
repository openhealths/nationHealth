{{--
    Blade Component: <x-forms.combobox>

    Description:
    This component renders an autocomplete input field (combobox) using Alpine.js.
    It allows selecting an option from a dropdown list of objects with customizable
    value and display keys.

    Parameters:
    - options (array, required):
        An array of objects to populate the dropdown. Each object must contain at least
        a "value" field (e.g. 'id', 'uuid') and a "label" field (e.g. 'name', 'description').
        Example:
            [
                ['uuid' => 'abc-123', 'name' => 'Legal Entity A'],
                ['uuid' => 'def-456', 'name' => 'Legfal Entity B'],
            ]

            or it may be looks as:

            [
                ['id' => 'abc-123', 'description' => 'Legal Entity A'],
                ['id' => 'def-456', 'description' => 'Legfal Entity B'],
            ]

    - bind (string, required):
        The Livewire model binding name (used for $wire.entangle). The selected value
        will be assigned to this Livewire property.
        Example: bind="selectedLegalEntityUUID"

    - bindValue (string, required):
        The key in each option object that represents the actual value to be stored
        in the Livewire model when an item is selected.
        Example: bindValue="uuid"

    - bindParam (string, required):
        The key in each option object that represents the label to display in the
        dropdown and inside the input. The list is also filtered on this key.
        Example: bindParam="name"

    - model (string, optional):
        Alpine expression of an object to bind into instead of a Livewire property.
        Use this inside an Alpine x-for when there is no Livewire property to entangle.
        When provided, `bind` is ignored and the selected value is written to model[modelKey].
        Example: model="usedReference"

    - modelKey (string, optional):
        The key on the `model` object that receives the selected value. Pairs with `model`.
        Example: modelKey="id"

    - label (string, not required):
        The floating label rendered for the input.
        Example: label="Episode"

    - limit (int, not required):
        Maximum number of options rendered in the dropdown at once (default 50).
        Filtering still runs over the full options list; only the displayed slice is capped.
        Example: limit="50"

    - isRequired (boolean, not required):
        This value responds for requirement combobox field if it shown
        and set no requirement if combobox has been hidden
        Example: isRequired=false (default)

    - allowCustom (boolean, optional):
        Allow adding a typed identifier to the bound value without a local option.
        The dropdown still supports selecting local records by label or identifier.
        Example: allow-custom

    Example usage:
        <x-forms.combobox
            :options="$legalEntities"
            bind="selectedLegalEntityUUID"
            bindValue="uuid"
            bindParam="name"
        />

    Notes:
    - The input is required by default. You can remove the `required` attribute if optional.
    - If no matches are found, a non-selectable "No results" message will be shown.
    - Selecting an option sets the input text (search) to the label, and the bound Livewire
      model (via `bind`) to the actual value (`bindValue`).
--}}

@props([
    'options' => [],
    'bind' => '',
    'model' => null,
    'modelKey' => '',
    'bindValue' => '',
    'bindParam' => '',
    'label' => '',
    'placeholder' => null,
    'limit' => 50,
    'isRequired' => false,
    'allowCustom' => false,
    'showChevron' => false
])

@php
    $hasSearchError = $errors->has($bind);
@endphp

<div {{ $attributes->merge(['class' => "form-group group"]) }}
     :class="{ '!z-30': open }"
     x-id="['input', 'listbox']"
     x-data="combobox({
         options: @js($options),
         entangled: @if($bind !== '')$wire.entangle('{{ $bind }}')@else null @endif,
         model: @if($model !== null && $model !== '') {{ $model }} @else null @endif,
         modelKey: '{{ $modelKey }}',
         value: '{{ $bindValue }}',
         param: '{{ $bindParam }}',
         limit: {{ (int) $limit }},
         allowCustom: @js((bool) $allowCustom),
         showChevron: @js((bool) $showChevron)
     })"
     @reset-comboboxes.window="reset()"
>
    <input :id="$id('input')"
           :required="{{ $isRequired ?: 'false' }}"
           :name="{{ $isRequired ? "'$bind'" : 'null' }}"
           type="text"
           placeholder="{{ $placeholder ?? ' ' }}"
           x-model="search"
           autocomplete="off"
           aria-describedby="{{ $hasSearchError ? 'hasSearchErrorHelp' : '' }}"
           @class([
               'input peer',
               'cursor-pointer pe-9' => $showChevron,
               'placeholder:text-current placeholder:opacity-100' => filled($placeholder),
               'input-error border-red-500 focus:border-red-500' => $hasSearchError,
           ])
           @focus="open = true"
           @input="typing = true; value = ''"
           @if ($allowCustom)
               @keydown.enter.prevent="addCustomValue()"
           @endif
           @mousedown="open = !open"
           @keydown.escape.window="open = false;"
           @blur="typing = false; setTimeout(() => open = false, 100)"
           x-init="if (search) $el.classList.add('not-empty')"
           x-effect="$el.classList.toggle('not-empty', !!search)"
    />

    @if ($showChevron)
        <span
            aria-hidden="true"
            class="pointer-events-none absolute right-3 top-1/2 size-2 -translate-y-1/2 rotate-45 border-b-2 border-r-2 border-gray-500 dark:border-gray-400"
        ></span>
    @endif

    {{-- wire:ignore keeps Livewire from morphing the Alpine x-for items; otherwise a parent re-render
         (e.g. resetFilters) re-evaluates "option" after its loop scope is gone → "option is not defined". --}}
    <ul x-show="open"
        x-cloak
        wire:ignore
        :id="$id('listbox')"
        @class([
            'w-full max-h-60 overflow-auto',
            'dropdown-panel py-1' => $showChevron,
            'py-2 text-sm text-gray-700 dark:text-gray-200 absolute z-50 mt-1 bg-white dark:bg-gray-700 border border-gray-400 dark:border-gray-600 rounded shadow' => !$showChevron,
        ])
    >
        @if ($allowCustom)
            <li class="px-4 py-2">
                <button
                    type="button"
                    @mousedown.prevent
                    @click="addCustomValue()"
                    :disabled="! search.trim()"
                    class="button-primary px-4! py-2! text-xs!"
                >
                    {{ __('forms.add_to_search') }}
                </button>
            </li>
        @endif

        <template x-if="filtered.length > 0">
            <template x-for="option in filtered" :key="option.index">
                <li @mousedown.prevent="select(option.label, option.index)"
                    x-text="option.label"
                    tabindex=0
                    :id="`option-${option.index}`"
                    class="cursor-pointer px-4 py-2 hover:bg-gray-100 dark:hover:text-gray-200 dark:hover:bg-blue-800"
                ></li>
            </template>
        </template>

        <template x-if="filtered.length === 0">
            <li class="px-4 py-2 text-red-400 cursor-not-allowed">
                {{ __('forms.nothing_found') }}
            </li>
        </template>
    </ul>

    @if($hasSearchError)
        <p id="hasSearchErrorHelp" class="text-error">
            {{ $errors->first($bind) }}
        </p>
    @endif

    <label
        :for="$id('input')"
        @class([
            'label z-10',
            'peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!' => filled($placeholder),
        ])
    >
        {{ $label }}
    </label>
</div>

@push('scripts')
    <script>
        function combobox({ options, entangled, model, modelKey, value, param, limit, allowCustom = false, showChevron = false }) {
            const usesModel = model !== null && model !== undefined;

            return {
                options,
                search: '',
                usesModel: usesModel,
                model: model,
                modelKey: modelKey,
                value: usesModel ? model[modelKey] : entangled,
                valueName: value,
                param: param,
                limit: limit,
                allowCustom: allowCustom,
                open: false,
                typing: false,

                init() {
                    if (this.value) {
                        const selected = this.options.find((option) => option[this.valueName] === this.value);

                        if (selected) {
                            this.search = selected[this.param];
                        } else if (this.allowCustom) {
                            this.search = this.value;
                        }
                    }

                    this.$watch('value', (newValue) => {
                        if (this.usesModel) {
                            this.model[this.modelKey] = newValue ?? '';
                        }

                        if (!newValue && !this.typing) {
                            this.search = '';
                        }
                    });
                },

                get filtered() {
                    if (!this.search || (showChevron && !this.typing && this.value != null && this.value !== '')) {
                        return this.options.slice(0, this.limit).map((option, index) => ({ label: option[this.param], index }));
                    }

                    const matches = this.options
                        .map((option, index) => ({ label: option[this.param], index }))
                        .filter((item) => {
                            const option = this.options[item.index];
                            const search = this.allowCustom ? this.search.trim().toLowerCase() : this.search.toLowerCase();

                            return String(option[this.param] ?? '').toLowerCase().includes(search)
                                || (this.allowCustom && String(option[this.valueName] ?? '').toLowerCase().includes(search));
                        });

                    if (matches.length === 0 && !this.allowCustom) {
                        this.value = '';
                    }

                    return matches.slice(0, this.limit);
                },

                select(label, index) {
                    this.search = label;
                    this.value = this.options.find((option, currentIndex) => currentIndex === index && option[this.param] === label)[this.valueName];
                    this.open = false;
                    this.typing = false;
                },

                addCustomValue() {
                    const value = this.search.trim();

                    if (!this.allowCustom || !value) {
                        return;
                    }

                    const selected = this.options.find((option) =>
                        String(option[this.valueName] ?? '').toLowerCase() === value.toLowerCase()
                    );

                    this.value = selected ? selected[this.valueName] : value;
                    this.search = selected ? selected[this.param] : value;
                    this.open = false;
                    this.typing = false;
                },

                reset() {
                    this.search = '';
                    this.value = '';
                    this.open = false;
                    this.typing = false;
                }
            }
        }
    </script>
@endpush
