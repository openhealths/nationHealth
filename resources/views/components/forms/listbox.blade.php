@props([
    'options' => [],
    'bind' => null,
    'label' => null,
    'isDisabled' => 'false',
    'isRequired' => false,
    'isClearable' => false,
    'placeholder' => null,
    'valueKey' => null,
    'labelKey' => null,
    'panel' => null
])

{{-- A custom panel keeps the caller’s search or multiselect state; an ordinary field uses the Alpine listbox below. --}}
@if ($panel !== null)
    @isset($clear)
        <button
            type="button"
            x-cloak
            @mousedown.prevent
            aria-label="{{ __('forms.clear_selection') }}"
            {{ $clear->attributes->class('selection-clear') }}
        >
            @icon('close', 'size-4')
        </button>
    @endisset

    @php
        $panelTag = $panel === 'ul' ? 'ul' : 'div';
    @endphp
    <{{ $panelTag }} {{ $attributes->class('selection-menu') }}>
        {{ $slot }}
    </{{ $panelTag }}>
@elseif ($valueKey !== null)
    <div
        class="relative free-text-picker"
        x-id="['suggestions']"
        x-data="{
            showing: false,
            query: '',

            show() {
                this.query = this.$refs.entry.value;
                this.showing = !this.$refs.entry.matches(':disabled, [readonly]');
            },

            choose(value) {
                const input = this.$refs.entry;
                if (input.matches(':disabled, [readonly]')) return;
                if (input.value !== value) {
                    input.value = value;
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
                input.focus();
                this.showing = false;
            },

            get visibleChoices() {
                return Array.from(this.$refs.choices.querySelectorAll('button')).filter(button => button.getClientRects().length);
            },

            move(event, backwards) {
                if (event.target === this.$refs.entry) {
                    this.show();
                    this.$nextTick(() => backwards ? this.$focus.within(this.visibleChoices).last() : this.$focus.within(this.visibleChoices).first());
                } else if (backwards) {
                    this.$focus.within(this.visibleChoices).wrap().previous();
                } else {
                    this.$focus.within(this.visibleChoices).wrap().next();
                }
            }
        }"
        @click.outside="showing = false"
        @focusout="if (!$el.contains($event.relatedTarget)) showing = false"
        @keydown.arrow-down.prevent="move($event, false)"
        @keydown.arrow-up.prevent="move($event, true)"
        @keydown.escape="if (showing) { $event.stopPropagation(); $refs.entry.focus(); showing = false }"
    >
        {{ $slot }}

        <span aria-hidden="true" class="selection-chevron"></span>

        <x-forms.listbox
            panel="ul"
            ::id="$id('suggestions')"
            x-ref="choices"
            x-cloak
            x-show="showing"
            role="listbox"
            ::aria-label="$refs.entry.labels?.[0]?.textContent.trim()"
        >
            <x-slot:clear
                class="free-text-clear"
                @click="choose('')"
            ></x-slot:clear>

            @foreach ($options as $option)
                @php
                    $value = data_get($option, $valueKey);
                    $description = data_get($option, $labelKey ?? $valueKey);
                @endphp
                <li role="presentation" data-search="{{ $value }} {{ $description }}" x-show="$el.dataset.search.toLocaleLowerCase().includes(query.toLocaleLowerCase())">
                    <button
                        type="button"
                        role="option"
                        tabindex="-1"
                        data-value="{{ $value }}"
                        :aria-selected="$el.dataset.value === query"
                        @mousedown.prevent
                        @click="choose($el.dataset.value)"
                        class="selection-option"
                    >
                        {{ $value }}
                        @if ($description !== $value)
                            <span class="block text-xs">{{ $description }}</span>
                        @endif
                    </button>
                </li>
            @endforeach
        </x-forms.listbox>
    </div>
@else
    @php
        // Keep the original select for HTML validation, dynamic options and Livewire/Alpine bindings.
        $hasSelect = $slot->isNotEmpty();
        $menuLabel = $hasSelect
            ? "pickerField?.getAttribute('aria-label') || pickerField?.labels?.[0]?.textContent.trim() || pickerField?.selectedOptions[0]?.label"
            : 'null';
    @endphp

    <div
        {{ $attributes->class($hasSelect ? 'native-listbox' : 'form-group group min-w-0') }}
        @if ($hasSelect)
            x-data="{
                pickerField: null,
                pickerRows: [],
                pickerIndex: null,

                isPickerOptionVisible(option) {
                    const group = option.closest('optgroup');

                    return !option.hidden && option.style.display !== 'none'
                        && (!group || (!group.hidden && group.style.display !== 'none'));
                },

                preparePicker(event) {
                    this.pickerField = event.currentTarget.querySelector('select');
                    if (this.pickerField.matches(':disabled, [readonly]')) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        return;
                    }

                    this.pickerIndex = String(this.pickerField.selectedIndex);
                    this.pickerRows = Array.from(this.pickerField.options)
                        .filter(option => this.isPickerOptionVisible(option))
                        .map(option => ({
                            option,
                            value: option.value,
                            label: option.label,
                            key: String(option.index),
                            group: option.closest('optgroup')?.label,
                            disabled: option.matches(':disabled')
                        }));
                },

                handlePickerKey(event, open) {
                    const openingKeys = [' ', 'Enter', 'ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight'];

                    // WebKit can leave focus on the select until Alpine focuses the open menu.
                    if (open && event.target === this.pickerField && !event.isComposing
                        && !event.ctrlKey && !event.metaKey && !event.altKey
                        && (openingKeys.includes(event.key) || ['Home', 'End', 'Escape', 'PageDown', 'PageUp'].includes(event.key)
                            || event.key.length === 1)) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        const menu = this.$refs.pickerMenu;
                        menu.focus({ preventScroll: true });
                        menu.dispatchEvent(new KeyboardEvent('keydown', event));
                    } else if (openingKeys.includes(event.key)) {
                        this.preparePicker(event);
                    }
                },

                get pickerChoice() {
                    return this.pickerIndex;
                },

                set pickerChoice(index) {
                    const row = this.pickerRows.find(row => row.key === index);
                    if (row && row.option.value === row.value && row.option.label === row.label) this.pickOption(row.option);
                },

                clearPicker() {
                    const field = this.pickerField;
                    if (!field || field.matches(':disabled, [readonly]') || field.value === '') return;

                    const placeholder = Array.from(field.options).find(option => option.value === ''
                        && !option.closest('optgroup:disabled, optgroup[hidden]'));
                    if (!placeholder) return;

                    this.selectPickerIndex(placeholder.index);
                    field.focus();
                },

                pickOption(option) {
                    const field = this.pickerField;
                    if (!option || !field.contains(option) || field.matches(':disabled, [readonly]')
                        || option.matches(':disabled') || !this.isPickerOptionVisible(option)) return;

                    this.selectPickerIndex(option.index);
                },

                selectPickerIndex(index) {
                    const field = this.pickerField;
                    this.pickerIndex = String(index);
                    if (field.selectedIndex === index) return;

                    field.selectedIndex = index;
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                    field.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }"
        @else
            x-data="{ selectedValue: $wire.entangle('{{ $bind }}'), labels: @js($options) }"
        @endif
    >
        <div
            x-listbox
            class="relative"
            x-model="{{ $hasSelect ? 'pickerChoice' : 'selectedValue' }}"
            @if ($hasSelect)
                x-effect="
                    if (pickerField) {
                        pickerField.setAttribute('aria-expanded', $listbox.isOpen);
                        if ($listbox.isOpen) pickerField.setAttribute('aria-controls', $refs.pickerMenu.id);
                        else pickerField.removeAttribute('aria-controls');
                    }
                "
            @else
                :class="{ 'z-50': $listbox.isOpen }"
                :disabled="{{ $isDisabled }}"
            @endif
        >
            @if ($hasSelect)
                <div
                    x-listbox:button
                    tabindex="-1"
                    :aria-labelledby="null"
                    x-ref="pickerTrigger"
                    x-init="pickerField = $el.querySelector('select')"
                    @focus.self="pickerField.focus()"
                    @pointerdown="if ($event.button === 0 && !pickerField.matches(':disabled, [readonly]')) { $event.preventDefault(); pickerField.focus(); }"
                    @click.capture.prevent="preparePicker($event)"
                    @keydown.capture="handlePickerKey($event, $listbox.isOpen)"
                >
                    {{ $slot }}
                    <span class="selection-chevron" aria-hidden="true"></span>
                </div>
            @else
                <button
                    x-listbox:button
                    x-ref="trigger"
                    type="button"
                    :disabled="{{ $isDisabled }}"
                    @class([
                        'input-select peer relative h-auto min-h-10.5 text-left whitespace-normal! overflow-visible! wrap-break-word disabled:cursor-default',
                        'pr-16!' => $isClearable,
                        'input-error' => $errors->has($bind)
                    ])
                    aria-invalid="{{ $errors->has($bind) ? 'true' : 'false' }}"
                    @if ($errors->has($bind)) aria-describedby="{{ $bind }}-error" @endif
                >
                    <span x-text="labels[selectedValue] || @js($placeholder ?? __('forms.select'))"></span>
                    <span aria-hidden="true" class="selection-chevron"></span>
                </button>

                <label x-listbox:label class="label">
                    {{ $label }}@if ($isRequired)<span aria-hidden="true"> *</span>@endif
                </label>
            @endif

            <x-forms.listbox
                panel="ul"
                x-listbox:options
                x-cloak
                x-ref="pickerMenu"
                ::aria-required="{{ $hasSelect ? 'pickerField?.required || false' : ($isRequired ? 'true' : 'false') }}"
                ::aria-label="{{ $menuLabel }}"
            >
                @if ($isClearable)
                    @if ($hasSelect)
                        <x-slot:clear class="native-selection-clear" @click="clearPicker()"></x-slot:clear>
                    @else
                        <x-slot:clear
                            x-show="selectedValue != null && selectedValue !== ''"
                            ::disabled="{{ $isDisabled }}"
                            @click="selectedValue = ''; $refs.trigger.focus()"
                        ></x-slot:clear>
                    @endif
                @endif

                @if ($hasSelect)
                    <template x-for="(row, index) in pickerRows" :key="row.key + ':' + row.disabled">
                        <li
                            x-listbox:option
                            :value="row.key"
                            :disabled="row.disabled"
                            :aria-disabled="row.disabled || null"
                            class="selection-option"
                            :class="{ 'selection-active': $listboxOption.isActive, 'font-medium': $listboxOption.isSelected }"
                        >
                            <span
                                x-show="row.group && pickerRows[index - 1]?.option.parentElement !== row.option.parentElement"
                                x-text="row.group"
                                class="block font-semibold"
                            ></span>
                            <span x-text="row.label"></span>
                        </li>
                    </template>
                @else
                    @foreach (['' => $placeholder ?? __('forms.select')] + $options as $value => $text)
                        <li
                            x-listbox:option
                            :value="@js((string) $value)"
                            :class="{ 'selection-active': $listboxOption.isActive, 'font-medium': $listboxOption.isSelected }"
                            class="selection-option"
                        >
                            {{ $text }}
                        </li>
                    @endforeach
                @endif
            </x-forms.listbox>
        </div>

        @unless ($hasSelect)
            @error($bind)
                <p id="{{ $bind }}-error" class="text-error">{{ $message }}</p>
            @enderror
        @endunless
    </div>
@endif
