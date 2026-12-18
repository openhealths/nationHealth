<x-dialog-drawer
    x-model="showMergeFinalConsentDrawer"
    onCloseClick="showMergeFinalConsentDrawer = false"
    maxWidth="4/5"
>
    <x-slot name="title">{{ __('preperson.merge.consent_form_title') }}</x-slot>

    <div>
        <div class="mt-8 space-y-6">
            <div class="space-y-3.5">
                <div class="rounded-lg border border-gray-100 bg-gray-50 p-4 text-sm text-gray-700 dark:border-gray-700/50 dark:bg-gray-800/40 dark:text-gray-300">
                    {{ __('preperson.merge.consent_step_1') }}
                </div>
                <div>
                    <button
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-4 py-2.5 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        @click="showConsentFormModal = true"
                    >
                        @icon('printer', 'w-4 h-4 text-gray-600 dark:text-gray-400')
                        <span>{{ __('preperson.merge.print_consent_form') }}</span>
                    </button>
                </div>
            </div>

            <div class="space-y-4">
                <div class="rounded-lg border border-gray-100 bg-gray-50 p-4 text-sm text-gray-700 dark:border-gray-700/50 dark:bg-gray-800/40 dark:text-gray-300">
                    {{ __('preperson.merge.consent_step_2') }}
                </div>

                <div class="flex items-start">
                    <div class="flex h-5 items-center">
                        <input
                            id="consentSigned"
                            type="checkbox"
                            wire:model="form.patientSigned"
                            class="default-checkbox"
                        />
                    </div>
                    <label
                        for="consentSigned"
                        class="ml-2 cursor-pointer text-sm font-medium text-gray-900 select-none dark:text-gray-300"
                    >
                        {{ __('preperson.merge.consent_form_signed_checkbox') }}
                    </label>
                </div>
            </div>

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
        </div>

        <p class="mt-8 text-sm text-gray-500 dark:text-gray-400">{{ __('preperson.merge.reject_request_hint') }}</p>

        <div class="mt-4 flex gap-3">
            <button
                class="button-danger"
                type="button"
                wire:loading.attr="disabled"
                wire:target="reject"
                @click="
                    $wire.reject().then((rejected) => {
                        if (rejected) {
                            $wire.$parent.$refresh();
                            showMergeFinalConsentDrawer = false;
                            showMergePatientDrawer = true;
                        }
                    })
                "
            >
                {{ __('preperson.merge.reject_request') }}
            </button>

            <button
                class="button-primary"
                type="button"
                :disabled="! $wire.form.patientSigned"
                @click="
                    showMergeFinalConsentDrawer = false;
                    showMergeSignatureDrawer = true;
                "
            >
                {{ __('forms.confirm') }}
            </button>
        </div>
    </div>
</x-dialog-drawer>
