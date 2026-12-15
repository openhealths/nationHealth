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

    - alpineModel (string, optional):
        An Alpine expression to bind to. In this mode, bind supplies the validation key.
        Example: alpine-model="address.area"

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

    - isClearable (boolean, optional):
        Show a button that clears the typed text and the selected value.
        Example: :is-clearable="true"

    - disabled (boolean, optional):
        Disable the input while keeping the selected label visible.

    - selectOnly (boolean, optional):
        Set the bound value when an option is selected and clear it when the input is emptied.
        Restore the selected label on blur.

    - caseInsensitive (boolean, optional):
        Match string option values without regard to letter case when restoring the
        selected label and navigating from the selected option. Defaults to false.
        The bound value retains its original spelling until an option is selected.
        Example: case-insensitive

    - showUnlistedValue (boolean, optional):
        Display the bound value when no matching option supplies a label.
        Example: show-unlisted-value

    - searchAction (string, optional)
        Name of a public action on the owning Livewire component that accepts the
        search query as its only argument. The action (request to the API) returns a list
        of options containing the keys configured by bindValue and bindParam. Return []
        for no matches and null for a handled search failure.

        Requests are debounced by 400 ms, and outdated responses are ignored. The action
        owns filtering, while limit caps the number of displayed results.

        When both options and searchAction are supplied, opening the dropdown displays
        the initial options. Typing a non-empty query calls the action and displays its
        returned options. Clearing the search query restores the initial options.
        With searchAction omitted, the component filters the supplied options locally
        by bindParam using a case-insensitive substring match.

        An action marked #[Renderless] can return options directly for Alpine to display.

        Example usage: search-action="searchEmployees".

    - searchErrorMessage (string, optional)
        Translated text displayed when remote search fails. Defaults to
        __('errors.ehealth.messages.request_error'). Pass the translated message through
        :search-error-message to customize it for the current field.

    Backspace behavior
    - With searchAction, deleting text cancels any pending debounce and invalidates
      older responses. While Backspace is pressed, each deletion updates the input.
      If the text changed and the trimmed query is non-empty, releasing Backspace
      schedules one search for the remaining text after 400 ms.
    - Clearing the query with Backspace restores the initial options and clears the
      bound value without a server request, including in selectOnly mode.
    - In selectOnly mode, a partial deletion keeps the selected value. Blurring
      the input restores its label if the selection still exists.
    - With local search, each deletion immediately filters the supplied options.

    Example usage:
        <x-forms.combobox
            :options="$legalEntities"
            bind="selectedLegalEntityUUID"
            bindValue="uuid"
            bindParam="name"
        />

    Remote search example
        <x-forms.combobox
            :options="$employees"
            bind="selectedEmployeeUuid"
            bind-value="uuid"
            bind-param="name"
            search-action="searchEmployees"
            :search-error-message="__('Cannot perform search of employees')"
            :label="__('Employee')"
            select-only
        />

        The searchEmployees(string $query): ?array action returns options such as
        [
            ['uuid' => 'abc-123', 'name' => 'Employee A'],
            ['uuid' => 'def-456', 'name' => 'Employee B'],
        ]
        Selecting an option assigns its uuid to selectedEmployeeUuid and displays its name.

    Notes:
    - The input is required by default. You can remove the `required` attribute if optional.
    - If no matches are found, a non-selectable "No results" message will be shown.
    - Selecting an option sets the input text (search) to the label, and the bound Livewire
      model (via `bind`) to the actual value (`bindValue`).
    - The combobox-selected event carries the complete selected option in its detail.
--}}

@props([
    'options' => [],
    'bind' => '',
    'model' => null,
    'modelKey' => '',
    'alpineModel' => null,
    'bindValue' => '',
    'bindParam' => '',
    'label' => '',
    'limit' => 50,
    'isRequired' => false,
    'allowCustom' => false,
    'isClearable' => false,
    'disabled' => false,
    'selectOnly' => false,
    'caseInsensitive' => false,
    'showUnlistedValue' => false,
    'searchAction' => null,
    'searchErrorMessage' => __('errors.ehealth.messages.request_error'),
])

@php
    $hasSearchError = $errors->has($bind);
@endphp

<div {{ $attributes->merge(['class' => "form-group group"]) }}
     :class="{ '!z-30': open }"
     x-id="['input', 'listbox', 'option', 'error']"
     @if ($alpineModel)
         x-modelable="value"
         x-model="{{ $alpineModel }}"
     @endif
     x-data="combobox({
         options: @js($options),
         entangled: @if($bind !== '' && !$alpineModel)$wire.entangle('{{ $bind }}')@else null @endif,
         model: @if($model !== null && $model !== '') {{ $model }} @else null @endif,
         modelKey: '{{ $modelKey }}',
         value: '{{ $bindValue }}',
         param: '{{ $bindParam }}',
         limit: {{ (int) $limit }},
         allowCustom: @js((bool) $allowCustom),
         usesAlpineModel: @js((bool) $alpineModel),
         selectOnly: @js((bool) $selectOnly),
         caseInsensitive: @js((bool) $caseInsensitive),
         showUnlistedValue: @js((bool) $showUnlistedValue),
         fetchOptions: @if ($searchAction) query => $wire.call(@js($searchAction), query) @else null @endif
     })"
     @unless ($disabled)
         @reset-comboboxes.window="reset()"
     @endunless
>
    {{-- Keep the input controls aligned when a validation message is shown below. --}}
    <div class="relative">
        <input :id="$id('input')"
               :required="{{ $isRequired ?: 'false' }}"
               :name="{{ $isRequired ? "'$bind'" : 'null' }}"
               type="text"
               placeholder="{{ $allowCustom ? ' ' : __('forms.select') }}"
               x-model="search"
               autocomplete="off"
               @disabled($disabled)
               @if ($hasSearchError)
                   :aria-describedby="$id('error')"
               @endif
               @class([
                   'input-select peer',
                   'placeholder:text-current placeholder:opacity-100' => !$allowCustom,
                   'pr-16!' => $isClearable,
                   'input-error border-red-500 focus:border-red-500' => $hasSearchError,
               ])
               @focus="focusSearch()"
               x-on:input="startSearch($el.value)"
               @if ($searchAction)
                   @keydown.backspace="backspaceStartValue ??= $el.value"
                   @keyup.backspace="finishBackspace($el.value)"
               @endif
               @if ($selectOnly)
                   role="combobox"
                   aria-autocomplete="list"
                   :aria-expanded="open"
                   :aria-controls="$id('listbox')"
                   :aria-activedescendant="open && activeOptionIndex !== null ? $id('option', activeOptionIndex) : null"
                   @keydown.down.prevent="moveActiveOption(1)"
                   @keydown.up.prevent="moveActiveOption(-1)"
                   @keydown.enter.prevent="selectFromList()"
               @elseif ($allowCustom)
                   @keydown.enter.prevent="addCustomValue()"
               @endif
               @mousedown="open = !open"
               @keydown.escape.window="open = false; if (selectOnly) finishSearch()"
               @blur="
                   finishSearch();
                   setTimeout(() => {
                       if (document.activeElement !== $el) open = false;
                   }, 100);
               "
               x-init="if (search) $el.classList.add('not-empty')"
               x-effect="
                   $el.classList.toggle('not-empty', !!search);
                   @if ($selectOnly)
                       $el.setCustomValidity(search && (value == null || value === '') ? @js(__('forms.select')) : '');
                   @endif
               "
        />

        <span
            aria-hidden="true"
            class="pointer-events-none absolute top-1/2 right-3 h-2 w-2 -translate-y-1/2 rotate-45 border-r-2 border-b-2 border-gray-500 dark:border-gray-400"
        ></span>

        @if ($isClearable)
            {{-- mousedown.prevent keeps the focus where it was: focusing the input would open the list again. --}}
            <button
                type="button"
                x-cloak
                @disabled($disabled)
                x-show="search"
                @mousedown.prevent
                @click="reset()"
                aria-label="{{ __('forms.clear_selection') }}"
                class="absolute top-1/2 right-7 grid size-7 -translate-y-1/2 cursor-pointer place-items-center rounded-sm text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-700"
            >
                @icon('close', 'size-4')
            </button>
        @endif

        {{-- wire:ignore keeps Livewire from morphing the Alpine x-for items; otherwise a parent re-render
             (e.g. resetFilters) re-evaluates "option" after its loop scope is gone → "option is not defined". --}}
        <ul x-show="open"
            x-cloak
            wire:ignore
            :id="$id('listbox')"
            @if ($selectOnly)
                role="listbox"
            @endif
            class="dropdown-panel max-h-60 w-full overflow-auto py-1"
        >
            @if ($allowCustom && !$selectOnly)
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

            <template x-for="option in displayedOptions" :key="option.index">
                <li @mousedown.prevent="select(option.label, option.index)"
                    x-text="option.label"
                    :id="$id('option', option.index)"
                    @if ($selectOnly)
                        role="option"
                        :aria-selected="activeOptionIndex === option.index"
                        :class="{ 'bg-gray-100 dark:bg-blue-800 dark:text-gray-200': activeOptionIndex === option.index }"
                    @else
                        tabindex="0"
                    @endif
                    class="cursor-pointer px-4 py-2 hover:bg-gray-100 dark:hover:text-gray-200 dark:hover:bg-blue-800"
                ></li>
            </template>

            @if ($searchAction)
                <li x-show="searching" role="status" class="px-4 py-2">
                    {{ __('forms.loading') }}
                </li>
                <li x-show="searchFailed" role="status" class="px-4 py-2 text-red-400">
                    {{ $searchErrorMessage }}
                </li>
            @endif

            <template x-if="!searching && !searchFailed && displayedOptions.length === 0">
                <li class="px-4 py-2 text-red-400 cursor-not-allowed">
                    {{ __('forms.nothing_found') }}
                </li>
            </template>
        </ul>

        <label
            :for="$id('input')"
            @class([
                'label z-10',
                'peer-placeholder-shown:-translate-y-6! peer-placeholder-shown:scale-75!' => !$allowCustom,
            ])
        >
            {{ $label }}
        </label>
    </div>

    @if ($hasSearchError)
        <p :id="$id('error')" class="text-error">
            {{ $errors->first($bind) }}
        </p>
    @endif
</div>

@assets
    <script>
        function combobox({ options, entangled, model, modelKey, value, param, limit, allowCustom = false, usesAlpineModel = false, selectOnly = false, caseInsensitive = false, showUnlistedValue = false, fetchOptions = null }) {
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
                selectOnly: selectOnly,
                open: false,
                typing: false,
                activeOptionIndex: null,
                displayedOptions: [],
                searchResults: [],
                searchTimer: null,
                searchRequest: 0,
                backspaceStartValue: null,
                searching: false,
                searchFailed: false,
                selectedSearchOption: null,

                init() {
                    if (this.value != null && this.value !== '') {
                        this.restoreSearch();
                    }

                    this.displayedOptions = this.filtered;
                    this.$watch('filtered', () => {
                        // Read the final options after Alpine has applied category and search changes.
                        this.displayedOptions = this.filtered;
                    });

                    this.$watch('value', (newValue) => {
                        if (this.usesModel) {
                            this.model[this.modelKey] = newValue ?? '';
                        }

                        if (usesAlpineModel && !this.typing) {
                            this.restoreSearch();
                        } else if ((newValue == null || newValue === '') && !this.typing) {
                            this.search = '';
                        }
                    });
                },

                matchesValue(optionValue) {
                    return optionValue === this.value
                        || (caseInsensitive && typeof optionValue === 'string' && typeof this.value === 'string'
                            && optionValue.toLowerCase() === this.value.toLowerCase());
                },

                get selectedLabel() {
                    if (this.selectedSearchOption && this.matchesValue(this.selectedSearchOption[this.valueName])) {
                        return this.selectedSearchOption[this.param];
                    }

                    const selected = this.options.find((option) => this.matchesValue(option[this.valueName]));

                    if (selected) {
                        return selected[this.param];
                    }

                    return (this.allowCustom || showUnlistedValue) ? this.value ?? '' : '';
                },

                restoreSearch() {
                    this.search = this.selectedLabel;
                },

                focusSearch() {
                    this.open = true;

                    if (fetchOptions && !this.selectOnly && (this.value == null || this.value === '')) {
                        const query = this.search.trim();

                        if (query) {
                            this.typing = true;
                            this.scheduleSearch(query);
                        }
                    }
                },

                startSearch(input) {
                    const query = input.trim();

                    this.typing = true;
                    this.activeOptionIndex = null;

                    if (this.selectOnly) {
                        this.open = true;
                    }

                    if (!this.selectOnly || query === '') {
                        this.value = '';
                    }

                    if (fetchOptions) {
                        this.scheduleSearch(query);
                    }
                },

                finishBackspace(input) {
                    const startValue = this.backspaceStartValue;
                    this.backspaceStartValue = null;

                    if (this.typing && startValue !== null && input !== startValue) {
                        this.scheduleSearch(input.trim());
                    }
                },

                scheduleSearch(query) {
                    this.cancelSearch();

                    if (!query || this.backspaceStartValue !== null) {
                        return;
                    }

                    this.searching = true;
                    const request = this.searchRequest;
                    this.searchTimer = setTimeout(async () => {
                        let results = null;

                        try {
                            results = await fetchOptions(query);
                        } catch (error) {
                            console.error(error);
                        }

                        if (request !== this.searchRequest) {
                            return;
                        }

                        this.searching = false;
                        this.searchFailed = !Array.isArray(results);
                        this.searchResults = this.searchFailed ? [] : results;
                    }, 400);
                },

                cancelSearch() {
                    clearTimeout(this.searchTimer);
                    this.searchRequest++;
                    this.searchResults = [];
                    this.searching = false;
                    this.searchFailed = false;
                },

                destroy() {
                    if (fetchOptions) {
                        this.cancelSearch();
                    }
                },

                finishSearch() {
                    this.backspaceStartValue = null;

                    if (fetchOptions) {
                        this.cancelSearch();
                    }

                    this.typing = false;
                    this.activeOptionIndex = null;

                    if (this.selectOnly) {
                        this.restoreSearch();
                    }
                },

                get activeOptions() {
                    return fetchOptions && this.typing && this.search.trim()
                        ? this.searchResults
                        : this.options;
                },

                get filtered() {
                    return this.matchingOptions(this.limit);
                },

                matchingOptions(limit) {
                    if (fetchOptions) {
                        return this.activeOptions.slice(0, limit).map((option, index) => ({ label: option[this.param], index }));
                    }

                    if (
                        !this.search
                        || (this.selectOnly && this.search === this.selectedLabel)
                        || (!this.typing && this.value != null && this.value !== '')
                    ) {
                        return this.options.slice(0, limit).map((option, index) => ({ label: option[this.param], index }));
                    }

                    const matches = this.options
                        .map((option, index) => ({ label: option[this.param], index }))
                        .filter((item) => {
                            const option = this.options[item.index];
                            const search = this.allowCustom
                                ? this.search.trim().toLowerCase()
                                : this.search.toLowerCase();

                            return (
                                String(option[this.param] ?? '')
                                    .toLowerCase()
                                    .includes(search) ||
                                (this.allowCustom &&
                                    String(option[this.valueName] ?? '')
                                        .toLowerCase()
                                        .includes(search))
                            );
                        });

                    if (matches.length === 0 && !this.allowCustom && !this.selectOnly) {
                        this.value = '';
                    }

                    return matches.slice(0, limit);
                },

                moveActiveOption(step) {
                    this.open = true;
                    const options = this.filtered;

                    if (!options.length) {
                        return;
                    }

                    const currentIndex = options.findIndex((option) => {
                        if (this.activeOptionIndex === null && !this.typing) {
                            return this.matchesValue(this.activeOptions[option.index][this.valueName]);
                        }

                        return option.index === this.activeOptionIndex;
                    });
                    const nextIndex = currentIndex === -1
                        ? (step > 0 ? 0 : options.length - 1)
                        : Math.max(0, Math.min(currentIndex + step, options.length - 1));

                    this.activeOptionIndex = options[nextIndex].index;
                    this.$nextTick(() => {
                        this.$root.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
                    });
                },

                selectFromList() {
                    if (!this.open) {
                        this.open = true;

                        return;
                    }

                    const matches = this.matchingOptions(Infinity);
                    const options = matches.slice(0, this.limit);
                    const activeOption = options.find((option) => option.index === this.activeOptionIndex);

                    if (activeOption) {
                        this.select(activeOption.label, activeOption.index);

                        return;
                    }

                    if (!this.typing && this.value != null && this.value !== '') {
                        this.open = false;

                        return;
                    }

                    const search = String(this.search ?? '').trim().toLowerCase();
                    const exactMatches = matches.filter((option) => String(option.label).toLowerCase() === search);
                    const match = exactMatches.length === 1 ? exactMatches[0] : (matches.length === 1 ? matches[0] : null);

                    if (match && options.includes(match)) {
                        this.select(match.label, match.index);
                    }
                },

                select(label, index) {
                    const option = this.activeOptions[index];

                    if (!option || option[this.param] !== label) {
                        return;
                    }

                    if (fetchOptions) {
                        this.selectedSearchOption = option;
                        this.cancelSearch();
                    }

                    this.search = label;
                    this.value = option[this.valueName];
                    this.open = false;
                    this.typing = false;
                    this.activeOptionIndex = null;
                    this.$dispatch('combobox-selected', option);
                },

                addCustomValue() {
                    const value = this.search.trim();

                    if (!this.allowCustom || !value) {
                        return;
                    }

                    const selected = this.options.find(
                        (option) => String(option[this.valueName] ?? '').toLowerCase() === value.toLowerCase(),
                    );

                    this.value = selected ? selected[this.valueName] : value;
                    this.search = selected ? selected[this.param] : value;
                    this.open = false;
                    this.typing = false;
                },

                reset() {
                    this.backspaceStartValue = null;

                    if (fetchOptions) {
                        this.cancelSearch();
                        this.selectedSearchOption = null;
                    }

                    this.search = '';
                    this.value = '';
                    this.open = false;
                    this.typing = false;
                    this.activeOptionIndex = null;
                }
            }
        }
    </script>
@endassets
