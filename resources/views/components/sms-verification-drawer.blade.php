@props([
    'model',
    'idPrefix',
    'onBack',
    'onConfirm',
    'onResend',
    'phone' => null,
    'preview' => false,
    'noTeleport' => false,
])

<x-dialog-drawer
    :noTeleport="$noTeleport"
    x-model="{{ $model }}"
    onCloseClick="{{ $model }} = false"
    :topClass="$preview ? 'top-[57px]' : 'top-0'"
    :customWidth="$preview ? 'w-full sm:w-[68%]' : null"
    :overlayWidth="$preview ? '100%' : null"
    :zIndex="$preview ? '46' : '40'"
    :stopClickPropagation="$preview"
    maxWidth="4/5"
>
    <x-slot name="title">{{ __('patients.authentication_SMS') }}</x-slot>

    <div x-data="{
        code: '',
        timer: 60,
        alreadyResent: false,
        smsInterval: null,
        choosingMethod: false,

        startTimer() {
            this.timer = 60;
            if (this.smsInterval) clearInterval(this.smsInterval);
            this.smsInterval = setInterval(() => {
                if (--this.timer === 0) clearInterval(this.smsInterval);
            }, 1000);
        },

        init() {
            @unless ($preview)
                this.startTimer();
                return;
            @endunless
            this.$watch('{{ $model }}', (visible) => {
                if (visible) {
                    this.code = '';
                    this.alreadyResent = false;
                    this.choosingMethod = false;
                    this.startTimer();
                } else {
                    clearInterval(this.smsInterval);
                    this.code = '';
                }
            });
            if (this.{{ $model }}) this.startTimer();
        },

        destroy() {
            clearInterval(this.smsInterval);
        },
    }">

        @if ($preview)
            <div x-show="choosingMethod" class="space-y-6">
                <h4 class="legend">{{ __('patients.authentication_methods') }}</h4>
                <button type="button" class="button-minor" @click="choosingMethod = false">
                    {{ __('patients.authentication_SMS') }}
                </button>
            </div>
        @endif

        <div x-show="!choosingMethod" class="mt-8 space-y-8">
            @if ($phone)
                <div
                    class="flex max-w-4xl items-start gap-2 rounded-lg bg-gray-100 p-4 text-sm text-gray-800 dark:bg-gray-700 dark:text-gray-200"
                >
                    @icon('alert-circle', 'w-5 h-5 text-gray-500 dark:text-gray-400 shrink-0 mt-0.5')
                    <p>
                        {{ __('patients.please_check_patient_number') }}
                        <span class="whitespace-nowrap">{{ $phone }}</span>
                    </p>
                </div>
            @endif

            <div class="space-y-6">
                <h4 class="text-lg font-bold text-gray-900 dark:text-white">
                    {{ __('patients.code_sms') }}
                </h4>

                <div class="flex flex-wrap items-end gap-6">
                    <div class="form-group group !mb-0 max-w-xs flex-1">
                        <input
                            type="text"
                            inputmode="numeric"
                            maxlength="4"
                            placeholder=" "
                            class="peer input !py-2.5"
                            @if ($preview) x-model="code" @else x-model.number="code" @endif
                            id="{{ $idPrefix }}SmsCode"
                            autocomplete="off"
                        >
                        <label class="label" for="{{ $idPrefix }}SmsCode">
                            {{ __('forms.confirmation_code_from_SMS') }}
                        </label>
                    </div>

                    <div>
                        <button
                            type="button"
                            :disabled="timer > 0 || alreadyResent"
                            class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-lg px-4 py-2.5 flex items-center gap-2 text-sm transition-colors disabled:opacity-70 whitespace-nowrap"
                            :class="(timer > 0 || alreadyResent) ? 'cursor-not-allowed' : 'hover:bg-gray-50 dark:hover:bg-gray-700'"
                            @click="{{ $onResend }}"
                        >
                            @icon('mail', 'w-4 h-4 text-gray-600 dark:text-gray-400')
                            <span class="text-gray-700 dark:text-gray-200">
                            <span x-show="timer > 0">{{ __('patients.resend_again_in_seconds') }}
                            <span x-text="timer"></span> {{ __('patients.seconds_short') }}</span>
                            <span x-show="timer === 0">{{ __('forms.send_again') }}</span>
                        </span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div x-show="!choosingMethod" class="mt-12 flex flex-wrap gap-3">
            <button
                class="button-minor"
                type="button"
                @click="{{ $onBack }}"
            >
                {{ __('forms.back') }}
            </button>

            @if ($preview)
                <button type="button" class="button-outline-primary" @click="choosingMethod = true">
                    {{ __('patients.to_authentication_methods') }}
                </button>
            @endif

            <button
                class="button-primary"
                type="button"
                :disabled="{{ $preview ? '!/^[0-9]{4}$/.test(code)' : '!code' }}"
                @click="{{ $onConfirm }}"
            >
                {{ __('forms.confirm') }}
            </button>
        </div>
    </div>
</x-dialog-drawer>
