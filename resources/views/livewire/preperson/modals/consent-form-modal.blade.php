<template x-teleport="body">
    <div
        x-show="showConsentFormModal"
        style="display: none"
        @keydown.escape.prevent.stop="showConsentFormModal = false"
        role="dialog"
        aria-modal="true"
        class="modal"
    >
        <div x-transition.opacity class="fixed inset-0 bg-black/30"></div>
        <div x-transition @click="showConsentFormModal = false" class="modal-wrapper">
            <div
                @click.stop
                x-trap.noscroll.inert="showConsentFormModal"
                class="modal-content mx-auto w-full max-w-4xl space-y-6 overflow-hidden rounded-2xl border border-gray-200 bg-white p-8 shadow-lg dark:border-gray-700 dark:bg-gray-800"
            >
                {{-- The document has its own styles for tables and headings, which must not reach the page --}}
                <iframe
                    x-ref="consentForm"
                    title="{{ __('preperson.merge.print_consent_form') }}"
                    srcdoc="{{ data_get($this->dataToBeSigned, 'content') }}"
                    class="block w-full rounded-lg border-0 bg-white"
                    style="height: 70vh; color-scheme: only light"
                    sandbox="allow-same-origin allow-modals"
                ></iframe>

                <div class="flex gap-4 border-t border-gray-200 pt-6 dark:border-gray-700">
                    <button type="button" @click="showConsentFormModal = false" class="button-minor">
                        {{ __('forms.close') }}
                    </button>
                    <button
                        type="button"
                        @click="$refs.consentForm.contentWindow.print()"
                        class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-blue-600 px-4 py-2.5 text-sm font-semibold text-blue-600 transition-colors hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-blue-950/20"
                    >
                        @icon('printer', 'w-4 h-4')
                        <span>{{ __('preperson.print') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
