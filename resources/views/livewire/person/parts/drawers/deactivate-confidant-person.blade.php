<div
    x-show="showDeactivateConfidantPersonDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    x-cloak
    @click="showDeactivateConfidantPersonDrawer = false"
    class="fixed inset-0 bg-gray-900/50"
    style="z-index: 45"
></div>

<div
    x-show="showDeactivateConfidantPersonDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="translate-x-full"
    x-transition:enter-end="translate-x-0"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="translate-x-0"
    x-transition:leave-end="translate-x-full"
    x-cloak
    class="fixed top-0 right-0 h-screen w-4/5 overflow-y-auto bg-white p-4 pt-20 shadow-2xl transition-transform dark:bg-gray-800"
    style="z-index: 45"
    x-data="{
        showResults: false,
        showDocumentDrawer: false,
    }"
    tabindex="-1"
>
    <h3 class="modal-header">{{ __('patients.deactivate_confidant_person') }}</h3>

    {{-- Documents inside drawer --}}
    @include('livewire.person.parts.drawers.modals.documents', [
        'title' => __('patients.confidant_person_termination_documents'),
        'withActiveTo' => false,
    ])

    {{-- Drawer for adding documents that confirm confidant --}}
    @include('livewire.person.parts.drawers.add-documents-relationship', ['withActiveTo' => false])

    <div class="mt-6 flex gap-3">
        <button class="button-minor" type="button" @click="showDeactivateConfidantPersonDrawer = false">
            {{ __('forms.cancel') }}
        </button>

        <button
            type="button"
            class="button-primary"
            @click="
                $wire.deactivateConfidantPerson(
                    confidantPersons[selectedConfidantIndex].uuid,
                    confidantPerson.documentsRelationship,
                );
                openDropdown = false;
            "
        >
            {{ __('patients.deactivate_confidant_person') }}
        </button>
    </div>
</div>
