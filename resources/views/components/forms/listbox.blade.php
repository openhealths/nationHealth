@props([
    'options' => [],
    'optionsExpression' => null,
    'bind' => null,
    'id' => null,
    'label' => null,
    'modal' => false,
    'numeric' => false,
    'optionDisabled' => null,
    'isDisabled' => 'false',
    'isRequired' => false,
    'requiredWhen' => null,
    'isClearable' => false,
    'placeholder' => __('forms.select'),
])

@php
    $model = $attributes->get('x-model', 'selectedValue');
    $buttonId = $attributes->get(':id', $id === null ? null : json_encode($id));
@endphp

<div
    {{ $attributes->except(['x-model', ':id'])->class(['form-group group min-w-0' => $bind !== null]) }}
    x-data="{
        @if ($bind !== null) selectedValue: $wire.entangle(@js($bind)), @endif
        optionsMounted: false,
        @if ($optionsExpression === null)
            labels: @js($options)
        @else
            get labels() {
                return {{ $optionsExpression }};
            }
        @endif
    }"
>
    <div
        x-listbox
        x-model="{{ $model }}"
        @class(['form-listbox', 'encounter-listbox' => $bind === null])
        @if ($bind === null || $optionsExpression !== null) x-effect="if ($listbox.isOpen) optionsMounted = true" @endif
        :disabled="{{ $isDisabled }}"
        :class="{ 'z-50': $listbox.isOpen }"
    >
        <button
            x-listbox:button
            x-ref="trigger"
            type="button"
            :disabled="{{ $isDisabled }}"
            @if ($buttonId !== null)
                :id="{{ $buttonId }}"
                @if ($label === null) :aria-labelledby="null" @endif
            @endif
            @class([
                'peer',
                'input-modal' => $modal,
                'input-select' => !$modal,
                'h-auto min-h-10.5 overflow-visible!' => $bind !== null,
                'has-clear' => $isClearable,
                'input-error' => $bind !== null && $errors->has($bind),
            ])
            @if ($bind !== null)
                aria-invalid="{{ $errors->has($bind) ? 'true' : 'false' }}"
                @if ($errors->has($bind)) aria-describedby="{{ $bind }}-error" @endif
            @endif
        >
            <span x-text="labels[$listbox.value] ?? @js($placeholder)">
                {{ $placeholder }}
            </span>
            <span aria-hidden="true" class="dropdown-chevron"></span>
        </button>

        @if ($label !== null)
            <span x-listbox:label class="label">
                {{ $label }}
                @if ($isRequired)
                    <span aria-hidden="true"> *</span>
                @endif
            </span>
        @endif

        @if ($isClearable)
            <button
                type="button"
                x-cloak
                x-show="$listbox.value != null && $listbox.value !== ''"
                :disabled="{{ $isDisabled }}"
                @click="
                    {{ $model }} = @js($numeric ? null : '');
                    $refs.trigger.focus();
                "
                aria-label="{{ __('forms.clear_selection') }}"
                class="dropdown-clear"
            >
                @icon('close', 'size-4')
            </button>
        @endif

        <ul
            x-listbox:options
            x-cloak
            @if ($buttonId !== null) :aria-labelledby="{{ $buttonId }}" @endif
            @if ($requiredWhen !== null)
                x-required-choice="{{ $requiredWhen }}"
            @else
                aria-required="{{ $isRequired ? 'true' : 'false' }}"
            @endif
            class="dropdown-panel"
        >
            @if ($isClearable || $bind !== null)
                <li
                    x-listbox:option
                    :value="@js($numeric ? null : '')"
                    :class="{ active: $listboxOption.isActive }"
                >
                    {{ $placeholder }}
                </li>
            @endif
            @if ($bind !== null && $optionsExpression === null)
                @foreach ($options as $value => $text)
                    @continue($value === '')
                    <li
                        x-listbox:option
                        :value="@js((string) $value)"
                        :class="{ active: $listboxOption.isActive }"
                    >
                        {{ $text }}
                    </li>
                @endforeach
            @else
                <template
                    x-for="[key, text] in (optionsMounted ? Object.entries(labels) : [])"
                    :key="{{ $optionDisabled === null ? 'key' : 'JSON.stringify([key, ' . $optionDisabled . '])' }}"
                >
                    <li
                        x-listbox:option
                        :value="{{ $numeric ? 'Number(key)' : 'key' }}"
                        @if ($optionDisabled !== null)
                            :disabled="{{ $optionDisabled }}"
                            :aria-disabled="{{ $optionDisabled }}"
                        @endif
                        :class="{ active: $listboxOption.isActive }"
                        x-text="text"
                    ></li>
                </template>
            @endif
        </ul>
    </div>

    @if ($bind !== null)
        @error($bind)
            <p id="{{ $bind }}-error" class="text-error">
                {{ $message }}
            </p>
        @enderror
    @endif
</div>
