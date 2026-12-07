@props([
    'options' => [],
    'bind',
    'label',
    'isDisabled' => 'false',
    'isRequired' => false,
    'isClearable' => false,
    'placeholder' => null,
])

<div
    {{ $attributes->merge(['class' => 'form-group group min-w-0']) }}
    x-data="{ selectedValue: $wire.entangle('{{ $bind }}'), labels: @js($options) }"
>
    <div
        x-listbox
        class="relative"
        x-model="selectedValue"
        :disabled="{{ $isDisabled }}"
        :class="{ 'z-50': $listbox.isOpen }"
    >
        <button
            x-listbox:button
            x-ref="trigger"
            type="button"
            :disabled="{{ $isDisabled }}"
            @class([
                'input-select peer relative h-auto min-h-10.5 text-left whitespace-normal! overflow-visible! wrap-break-word disabled:cursor-default',
                'pr-16!' => $isClearable,
                'input-error' => $errors->has($bind),
            ])
            aria-invalid="{{ $errors->has($bind) ? 'true' : 'false' }}"
            @if ($errors->has($bind)) aria-describedby="{{ $bind }}-error" @endif
        >
            {{-- The placeholder is rendered on the server, so the button isn't empty until Alpine starts. --}}
            <span x-text="labels[selectedValue] || @js($placeholder ?? __('forms.select'))">
                {{ $placeholder ?? __('forms.select') }}
            </span>
            <span
                aria-hidden="true"
                class="pointer-events-none absolute top-1/2 right-3 h-2 w-2 -translate-y-1/2 rotate-45 border-r-2 border-b-2 border-gray-500 dark:border-gray-400"
            ></span>
        </button>

        <span x-listbox:label class="label">
            {{ $label }}
            @if ($isRequired)
                <span aria-hidden="true"> *</span>
            @endif
        </span>

        @if ($isClearable)
            <button
                type="button"
                x-cloak
                x-show="selectedValue != null && selectedValue !== ''"
                :disabled="{{ $isDisabled }}"
                @click="
                    selectedValue = '';
                    $refs.trigger.focus();
                "
                aria-label="{{ __('forms.clear_selection') }}"
                class="absolute top-1/2 right-7 grid size-7 -translate-y-1/2 cursor-pointer place-items-center rounded-sm text-gray-500 hover:bg-gray-100 disabled:hidden dark:text-gray-400 dark:hover:bg-gray-700"
            >
                @icon('close', 'size-4')
            </button>
        @endif

        <ul
            x-listbox:options
            x-cloak
            aria-required="{{ $isRequired ? 'true' : 'false' }}"
            class="dropdown-panel max-h-80 w-full overflow-y-auto py-1"
        >
            @foreach (['' => $placeholder ?? __('forms.select')] + $options as $value => $text)
                <li
                    x-listbox:option
                    :value="@js((string) $value)"
                    :class="{
                        'bg-gray-100 dark:bg-gray-600': $listboxOption.isActive,
                        'font-medium': $listboxOption.isSelected,
                    }"
                    class="cursor-pointer px-3 py-2 text-sm wrap-break-word whitespace-normal"
                >
                    {{ $text }}
                </li>
            @endforeach
        </ul>
    </div>

    @error($bind)
        <p id="{{ $bind }}-error" class="text-error">{{ $message }}</p>
    @enderror
</div>
