@use('App\Enums\Person\Gender')

<div
    x-show="showConfidantPersonDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    x-cloak
    @click="showConfidantPersonDrawer = false"
    class="fixed inset-0 bg-gray-900/50"
    style="z-index: 45"
></div>

<div
    x-show="showConfidantPersonDrawer"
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
    {{-- The found persons stay on the server, so an opened drawer hides those of the earlier search --}}
    x-init="
        $watch('showConfidantPersonDrawer', (isOpen) => {
            if (isOpen) showResults = false;
        })
    "
    id="legal-representative-drawer"
    tabindex="-1"
>
    <h3
        class="modal-header"
        x-text="isEditingLegalRep ? '{{ __('patients.edit_confidant_person') }}' : '{{ __('patients.add_confidant_person') }}'"
    ></h3>

    <div class="mt-4" x-data="{ showFilter: true }">
        <div class="mb-8 flex items-center gap-1 font-semibold text-gray-900 dark:text-white">
            @icon('search-outline', 'w-4.5 h-4.5')
            <p>{{ __('patients.patient_search') }}</p>
        </div>

        @include('livewire.person.parts.search-filter', ['context' => 'create'])
        <div class="mt-6 mb-9 flex gap-2">
            {{-- The earlier results stay hidden until the new ones arrive, and a failed search brings none --}}
            <x-buttons.search
                type="button"
                @click="
                    showResults = false;
                    $wire.searchForPerson().then((isSearched) => (showResults = isSearched));
                "
            />
            <button
                type="button"
                class="button-primary-outline-red"
                @click="
                    showResults = false;
                    resetSearchFilters();
                "
            >
                {{ __('forms.reset_all_filters') }}
            </button>
        </div>
    </div>

    {{-- Results of founded --}}
    <div class="mt-6 space-y-6" wire:ignore x-show="showResults" x-transition x-cloak>
        <template x-for="patient in $wire.confidantPerson" :key="patient.id">
            {{-- Marks the person the server accepted, which it shows as the chosen one --}}
            <fieldset class="fieldset" :class="{ 'ring-2 ring-blue-500': confidantPerson.id === patient.id }">
                <legend class="legend">
                    <template x-for="(patientName, index) in patient.names" :key="index">
                        <span
                            class="block"
                            x-text="
                                `${patientName.lastName ?? ''} ${patientName.firstName} ${patientName.secondName ?? ''}`.trim()
                            "
                        ></span>
                    </template>
                </legend>

                <div class="flex flex-wrap items-center justify-between gap-4 border-b border-gray-200 pb-4 dark:border-gray-700">
                    <div class="mt-2 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-gray-500">
                        <span class="flex items-center gap-1.5" x-show="patient.birthDate">
                            <svg
                                class="h-6 w-6 text-gray-800 dark:text-white"
                                aria-hidden="true"
                                xmlns="http://www.w3.org/2000/svg"
                                width="24"
                                height="24"
                                fill="none"
                                viewBox="0 0 24 24"
                            >
                                <path
                                    stroke="currentColor"
                                    stroke-linecap="round"
                                    stroke-width="2"
                                    d="M8 4H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2H8z"
                                />
                                <path
                                    stroke="currentColor"
                                    stroke-linecap="round"
                                    stroke-width="2"
                                    d="M16 2v4M8 2v4M3 10h18"
                                />
                            </svg>
                            <span x-text="patient.birthDate"></span>
                        </span>

                        <span class="flex min-w-0 items-center gap-1.5" x-show="patient.phones?.[0]?.number">
                            @icon('tabler-phone', 'w-6 h-6 text-gray-800 dark:text-white')
                            <a
                                :href="'tel:' + patient.phones?.[0]?.number"
                                class="truncate text-base font-medium text-gray-900 hover:underline dark:text-gray-200"
                                x-text="patient.phones?.[0]?.number"
                            ></a>
                        </span>

                        <span class="flex items-center gap-1.5" x-show="patient.gender">
                            @foreach (Gender::cases() as $gender)
                                <template x-if="patient.gender?.toUpperCase() === '{{ $gender->value }}'">
                                    <span class="flex items-center gap-1.5">
                                        @icon($gender->icon(), 'w-6 h-6 text-gray-800 dark:text-white')
                                        <span>{{ $gender->label() }}</span>
                                    </span>
                                </template>
                            @endforeach
                        </span>
                    </div>

                    <button
                        type="button"
                        class="button-primary text-sm"
                        @click="selectedPatient = patient"
                        wire:click.prevent="chooseConfidantPerson(patient.id)"
                    >
                        {{ __('forms.select') }}
                    </button>
                </div>

                <div class="mt-4 flow-root">
                    <div class="max-w-7xl">
                        <table class="table-input w-full table-auto">
                            <thead class="thead-input">
                                <tr>
                                    <th scope="col" class="th-input">{{ __('forms.city') }}</th>
                                    <th scope="col" class="th-input">{{ __('forms.rnokpp') }}</th>
                                    <th scope="col" class="th-input">{{ __('forms.document_type') }}</th>
                                    <th scope="col" class="th-input">{{ __('forms.document_number') }}</th>
                                    <th scope="col" class="th-input">{{ __('forms.status.label') }}</th>
                                </tr>
                            </thead>

                            <tbody>
                                <tr>
                                    <td
                                        class="td-input overflow-hidden align-top font-bold text-ellipsis whitespace-nowrap text-gray-900 dark:text-white"
                                        x-text="patient.birthSettlement || '-'"
                                    ></td>
                                    <td
                                        class="td-input overflow-hidden align-top font-bold text-ellipsis whitespace-nowrap text-gray-900 dark:text-white"
                                        x-text="patient.taxId || '-'"
                                    ></td>
                                    <td
                                        class="td-input overflow-hidden align-top font-bold text-ellipsis whitespace-nowrap text-gray-900 dark:text-white"
                                        x-text="
                                            patient.documents
                                                ?.map(
                                                    (patientDocument) =>
                                                        $wire.dictionaries.DOCUMENT_TYPE[patientDocument.type] ??
                                                        patientDocument.type,
                                                )
                                                .join(', ') || '-'
                                        "
                                    ></td>
                                    <td
                                        class="td-input overflow-hidden align-top font-bold text-ellipsis whitespace-nowrap text-gray-900 dark:text-white"
                                        x-text="
                                            patient.documents
                                                ?.map((patientDocument) => patientDocument.number)
                                                .join(', ') || '-'
                                        "
                                    ></td>
                                    <td class="td-input align-top whitespace-nowrap">
                                        <span class="badge-green">{{ __('patients.source.ehealth') }}</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div
                    x-show="$wire.invalidPersonId === patient.id"
                    x-cloak
                    class="mt-4 rounded-lg bg-red-50 p-4 dark:bg-red-900/20"
                >
                    <div class="flex items-center gap-2">
                        @icon('alert-circle', 'w-5 h-5 text-red-700 dark:text-red-400')
                        <p class="font-semibold text-red-700 dark:text-red-400" x-text="$wire.invalidPersonReason"></p>
                    </div>
                </div>
            </fieldset>
        </template>

        <template x-if="$wire.confidantPerson.length === 0">
            <x-nothing-found class="mx-auto" maxWidth="" />
        </template>
    </div>

    {{-- Documents inside drawer --}}
    @include('livewire.person.parts.drawers.modals.documents')

    {{-- Drawer for adding documents that confirm confidant --}}
    @include('livewire.person.parts.drawers.add-documents-relationship')

    <div class="mt-6 flex gap-3">
        <button class="button-minor" type="button" @click="showConfidantPersonDrawer = false">
            {{ __('forms.cancel') }}
        </button>
        <button
            x-show="isEditingLegalRep && selectedPatient"
            class="button-primary"
            type="button"
            @click="saveConfidantPerson()"
        >
            {{ __('forms.save') }}
        </button>

        @if ($canManageConfidantRelationships)
            <button
                type="button"
                class="button-primary"
                wire:click.prevent="createNewConfidantPersonRelationshipRequest"
            >
                {{ __('patients.add_confidant_person') }}
            </button>
        @else
            <button
                type="button"
                class="button-primary"
                @click="
                    addConfidantPersonToForm();
                    showConfidantPersonDrawer = false;
                "
            >
                {{ __('patients.add_confidant_person') }}
            </button>
        @endif
    </div>
</div>
