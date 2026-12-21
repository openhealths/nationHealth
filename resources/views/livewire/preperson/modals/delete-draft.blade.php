<template x-teleport="body">
    <div
        x-show="showDeleteDraftModal"
        style="display: none"
        @keydown.escape.prevent.stop="showDeleteDraftModal = false"
        role="dialog"
        aria-modal="true"
        class="modal"
    >
        <div x-transition.opacity class="fixed inset-0 bg-black/30"></div>
        <div x-transition @click="showDeleteDraftModal = false" class="modal-wrapper">
            <div
                @click.stop
                x-trap.noscroll.inert="showDeleteDraftModal"
                class="modal-content mx-auto w-full max-w-lg rounded-xl bg-white p-8 dark:bg-gray-800"
            >
                <div class="flex flex-col gap-6">
                    <h3 class="text-xl font-bold text-gray-900 dark:text-white">{{ __('preperson.delete_draft') }}</h3>

                    <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('preperson.delete_draft_confirm') }}</p>

                    <div class="flex items-center justify-start gap-4">
                        <button type="button" @click="showDeleteDraftModal = false" class="button-minor m-0!">
                            {{ __('forms.back') }}
                        </button>
                        <button
                            type="button"
                            @click="
                                showDeleteDraftModal = false;
                                $wire.deleteDraft(deleteDraftId);
                            "
                            class="button-danger m-0!"
                        >
                            {{ __('forms.delete') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
