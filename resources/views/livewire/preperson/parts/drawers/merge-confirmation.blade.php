@use('App\Enums\Person\AuthenticationMethod')

<x-dialog-drawer
    x-model="showMergeConfirmationDrawer"
    onCloseClick="showMergeConfirmationDrawer = false"
    maxWidth="4/5"
>
    <x-slot name="title">{{ __('preperson.merge.confirm_title', ['id' => $prepersonExternalId]) }}</x-slot>

    <div
        x-data="{ consent: false }"
        x-effect="
            if (! showMergeConfirmationDrawer) {
                consent = false;
            }
        "
    >
        <div class="mt-8 space-y-6">
            <div class="flex flex-col gap-4 rounded-xl border border-blue-100 bg-blue-50 p-6 dark:border-blue-900/30 dark:bg-blue-950/20">
                <div class="flex items-center gap-2">
                    @icon('alert-circle', 'w-5 h-5 text-blue-600 dark:text-blue-400')
                    <h4 class="text-sm font-bold tracking-wider text-blue-800 dark:text-blue-300">
                        {{ __('preperson.merge.attention') }}
                    </h4>
                </div>
                <p class="text-blue-755 text-sm leading-relaxed font-medium dark:text-blue-300">
                    {{ __('preperson.merge.attention_warning_text') }}
                </p>
            </div>

            <div class="flex gap-3.5 rounded-xl border border-gray-100 bg-gray-50 p-6 dark:border-gray-700/50 dark:bg-gray-800/40">
                @icon('alert-circle', 'w-5 h-5 text-gray-500 dark:text-gray-400 shrink-0 mt-0.5')
                <div class="text-gray-755 space-y-3.5 text-sm dark:text-gray-300">
                    <p class="flex items-center font-bold text-gray-900 dark:text-white">
                        {{ __('declarations.medical_worker_confirmation') }}
                    </p>
                    <div class="space-y-1">
                        <p class="leading-relaxed">- {{ __('declarations.patient_identified') }}</p>
                        <p class="leading-relaxed">- {{ __('preperson.merge.confirm_selected_correctly') }}</p>
                        <p class="leading-relaxed">- {{ __('preperson.merge.confirm_representative') }}</p>
                    </div>
                </div>
            </div>

            <div class="flex flex-col gap-4 rounded-xl border border-blue-100 bg-blue-50 p-6 dark:border-blue-900/30 dark:bg-blue-950/20">
                <div class="flex items-center gap-2">
                    @icon('alert-circle', 'w-5 h-5 text-blue-600 dark:text-blue-400')
                    <h4 class="text-sm font-bold tracking-wider text-blue-800 dark:text-blue-300">
                        {{ __('declarations.patient_memo') }}
                    </h4>
                </div>
                <div class="space-y-3 text-sm leading-relaxed text-blue-700 dark:text-blue-300">
                    <p class="font-semibold">{{ __('preperson.merge.sms_or_documents_note') }}</p>
                    <div class="space-y-1">
                        <p>- {{ __('preperson.merge.memo_point_1') }}</p>
                        <p>- {{ __('preperson.merge.memo_point_2') }}</p>
                    </div>
                </div>
            </div>

            @if (data_get($this->selectedAuthMethod, 'type') === AuthenticationMethod::OFFLINE->value)
                <div>
                    <button
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-4 py-2.5 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        @click="window.open('https://ehealth.gov.ua/privacy_merge.html', '_blank')"
                    >
                        @icon('printer', 'w-4 h-4 text-gray-500 dark:text-gray-400')
                        <span>{{ __('preperson.merge.print_memo') }}</span>
                    </button>
                </div>
            @endif

            <div class="flex items-center gap-3 py-2">
                <input type="checkbox" x-model="consent" id="patientConsent" class="default-checkbox" />
                <label
                    for="patientConsent"
                    class="cursor-pointer text-sm font-medium text-gray-900 select-none dark:text-gray-100"
                >
                    {{ __('patients.informed') }}
                </label>
            </div>
        </div>

        <div class="mt-10 flex gap-3">
            <button
                class="button-minor"
                type="button"
                @click="
                    showMergeConfirmationDrawer = false;
                    // A request continued after a page reload has no patient chosen to return to
                    showMergeAuthDrawer = $wire.authMethods.length > 0;
                "
            >
                {{ __('forms.back') }}
            </button>

            <button
                class="button-primary"
                type="button"
                :disabled="! consent"
                @click="
                    showMergeConfirmationDrawer = false;
                    if (currentMethod === '{{ AuthenticationMethod::OTP->value }}'
                        || currentMethod === '{{ AuthenticationMethod::THIRD_PERSON->value }}') {
                        showMergeSmsDrawer = true;
                    } else {
                        showMergeDocumentsDrawer = true;
                    }
                "
            >
                {{ __('forms.confirm') }}
            </button>
        </div>
    </div>
</x-dialog-drawer>
