<x-modal id="equipment-delete-draft-modal" alpine-model="deletingId" maxWidth="lg">
    <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="equipment-delete-draft-title"
        class="bg-white p-6 text-left dark:bg-gray-800"
    >
        <h3 id="equipment-delete-draft-title" class="mb-4 text-xl font-bold text-gray-900 dark:text-white">
            {{ __('equipments.modals.delete.title') }}
        </h3>

        <p class="mb-6 text-sm text-gray-600 dark:text-gray-300">
            {{ __('equipments.modals.delete.confirmation_text') }}
        </p>

        <div class="flex justify-end gap-3">
            <button type="button" @click="deletingId = 0" class="button-minor">{{ __('forms.cancel') }}</button>

            <button
                type="button"
                @click="
                    $wire.delete(deletingId);
                    deletingId = 0;
                "
                wire:loading.attr="disabled"
                class="button-danger"
            >
                {{ __('forms.delete') }}
            </button>
        </div>
    </div>
</x-modal>
