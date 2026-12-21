@php
    $informWith = $record ? $record->informWithUuid : $form->informWithUuid;
    $methods = $readonly ? collect($authMethods)->whereStrict('uuid', $informWith) : collect($authMethods);
@endphp
<div id="composition-auth-method" @class([
    'space-y-6',
    'mb-10 sm:mb-14' => $form->sectionFocusUuid && (!$readonly || $methods->isNotEmpty()),
])>
    @if ($readonly && $methods->isEmpty())
        <x-forms.section outlined :title="__($labels . '.steps.auth_method')">
            <x-forms.readonly-field
                :label="__('compositions.detail.inform_with')"
                :value="$informWith ?: __('patients.authentication_method.na')"
            />
        </x-forms.section>
    @elseif ($form->sectionFocusUuid)
        @if (!$readonly && !$this->hasAuthenticationChoice && $methods->isNotEmpty())
            <p class="text-sm text-gray-700 dark:text-gray-300">{{ __($labels . '.auth_method_hint') }}</p>
        @endif
        @foreach ($methods as $method)
            <div
                class="fieldset-outlined flex flex-wrap items-start justify-between gap-4 p-5 sm:p-8"
                wire:key="auth-{{ $method['uuid'] }}"
            >
                <div class="min-w-0 grow space-y-4">
                    <h3 class="text-xl font-semibold text-gray-900 dark:text-white">
                        {{ __($labels . '.steps.auth_method') }} {{ \Illuminate\Support\Str::lcfirst(__('patients.authentication_method.' . strtolower($method['type']))) }}
                    </h3>
                    @if (filled($method['alias']))
                        <p class="text-lg font-semibold wrap-anywhere text-gray-500 dark:text-gray-300">
                            {{ $method['alias'] }}
                        </p>
                    @endif
                    @if ($method['phone_number'])
                        <x-forms.readonly-field
                            class="max-w-xs"
                            :label="__('forms.phone_number')"
                            :value="$method['phone_number']"
                        />
                    @endif
                </div>
                @if ($informWith === $method['uuid'])
                    <button type="button" disabled class="button-primary">
                        {{ __('compositions.wizard.selected') }}
                    </button>
                @elseif (!$readonly)
                    <button
                        type="button"
                        wire:click="selectAuthMethod('{{ $method['uuid'] }}')"
                        wire:loading.attr="disabled"
                        class="button-primary"
                    >
                        {{ __('forms.select') }}
                    </button>
                @endif
            </div>
        @endforeach
        @unless ($readonly)
            @if (!$newborn && $methods->contains(fn($method) => $method['uuid'] === $informWith && $method['type'] === 'OTP'))
                <p class="text-sm text-gray-700 dark:text-gray-300">{{ __($labels . '.auth_method_sms_timing') }}</p>
            @endif
            @if ($methods->isEmpty() || $acknowledgedMissingAuthMethod)
                <p class="status-alert-yellow">{{ __($labels . '.no_auth_method_warning') }}</p>
            @endif
            <button
                type="button"
                wire:click="skipAuthMethod"
                wire:loading.attr="disabled"
                @class(['button-outline-primary', 'ring-2 ring-blue-500' => $acknowledgedMissingAuthMethod])
                aria-pressed="{{ $acknowledgedMissingAuthMethod ? 'true' : 'false' }}"
            >
                {{ __($labels . '.skip_auth_method') }}
            </button>
        @endunless
    @endif
    @error('form.informWithUuid')
        <p class="text-error">{{ $message }}</p>
    @enderror
</div>
