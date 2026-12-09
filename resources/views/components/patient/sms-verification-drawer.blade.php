@props([
    'model',
    'idPrefix',
    'onBack',
    'onConfirm',
    'onResend',
    'phone' => null,
])

{{-- The drawer placement (width, offset, stacking) is passed through to x-dialog-drawer --}}
<x-dialog-drawer {{ $attributes }} x-model="{{ $model }}" onCloseClick="{{ $model }} = false">
    <x-slot name="title">{{ __('patients.authentication_SMS') }}</x-slot>

    <div
        x-data="{
        code: '',
        timer: 60,
        alreadyResent: false,
        smsInterval: null,

        startTimer() {
            this.timer = 60;
            if (this.smsInterval) clearInterval(this.smsInterval);
            this.smsInterval = setInterval(() => {
                if (--this.timer === 0) clearInterval(this.smsInterval);
            }, 1000);
        },

        init() {
            // The drawer stays rendered while it is closed, so each opening starts with an empty code and a new timer
            this.$watch('{{ $model }}', (visible) => {
                if (! visible) {
                    clearInterval(this.smsInterval);

                    return;
                }

                this.code = '';
                this.alreadyResent = false;
                this.startTimer();
            });

            if (this.{{ $model }}) {
                this.startTimer();
            }
        },

        destroy() {
            clearInterval(this.smsInterval);
        }
    }"
    >
        <div class="mt-8 space-y-8">
            @if ($phone)
                <div class="flex max-w-4xl items-start gap-2 rounded-lg bg-gray-100 p-4 text-sm text-gray-800 dark:bg-gray-700 dark:text-gray-200">
                    @icon('alert-circle', 'w-5 h-5 text-gray-500 dark:text-gray-400 shrink-0 mt-0.5')
                    <p>
                        {{ __('patients.please_check_patient_number') }}
                        <span class="whitespace-nowrap">{{ $phone }}</span>
                    </p>
                </div>
            @endif

            <div class="space-y-6">
                <h4 class="text-lg font-bold text-gray-900 dark:text-white">{{ __('patients.code_sms') }}</h4>

                <div class="flex flex-wrap items-end gap-6">
                    <div class="form-group group !mb-0 max-w-xs flex-1">
                        <input
                            type="text"
                            inputmode="numeric"
                            maxlength="4"
                            x-mask="9999"
                            placeholder=" "
                            class="peer input !py-2.5"
                            x-model="code"
                            id="{{ $idPrefix }}SmsCode"
                            autocomplete="off"
                        />
                        <label class="label" for="{{ $idPrefix }}SmsCode">
                            {{ __('forms.confirmation_code_from_SMS') }}
                        </label>
                    </div>

                    <div>
                        <button
                            type="button"
                            :disabled="timer > 0 || alreadyResent"
                            class="flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2.5 text-sm whitespace-nowrap transition-colors disabled:opacity-70 dark:border-gray-700 dark:bg-gray-800"
                            :class="timer > 0 || alreadyResent
                                ? 'cursor-not-allowed'
                                : 'hover:bg-gray-50 dark:hover:bg-gray-700'"
                            @click="{{ $onResend }}"
                        >
                            @icon('mail', 'w-4 h-4 text-gray-600 dark:text-gray-400')
                            <span class="text-gray-700 dark:text-gray-200">
                                <span x-show="timer > 0"
                                    >{{ __('patients.resend_again_in_seconds') }}
                                    <span x-text="timer"></span> {{ __('patients.seconds_short') }}</span>
                                <span x-show="timer === 0">{{ __('forms.send_again') }}</span>
                            </span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-12 flex flex-wrap gap-3">
            <button class="button-minor" type="button" @click="{{ $onBack }}">{{ __('forms.back') }}</button>

            <button class="button-primary" type="button" :disabled="! /^[0-9]{4}$/.test(code)" @click="{{ $onConfirm }}">
                {{ __('forms.confirm') }}
            </button>
        </div>
    </div>
</x-dialog-drawer>
