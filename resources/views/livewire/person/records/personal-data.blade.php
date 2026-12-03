@use('App\Models\DeclarationRequest')
@use('App\Models\MedicalEvents\Sql\DiagnosticReport')
@use('App\Models\MedicalEvents\Sql\Encounter')
@use('App\Models\MedicalEvents\Sql\Episode')
@use('App\Models\MedicalEvents\Sql\Procedure')
@use('App\Models\Person\Person')
@use('App\Models\Relations\ConfidantPerson')
@use('App\Models\Relations\AuthenticationMethod', 'AuthenticationMethodModel')
@use('App\Enums\Person\AuthenticationMethod')
@use('App\Enums\Person\AuthStep')
@use('App\Enums\Person\Gender')
@use('App\Enums\Person\ConfidantPersonRelationshipRequestStatus')
@use('Carbon\Carbon')

<x-layouts.patient :personId="$personId" :patientFullName="$patientFullName" :activeTab="'personal-data'">
    <x-slot name="headerActions">
        <div class="flex flex-wrap items-center gap-2">
            @can('create', Encounter::class)
                <a
                    href="{{ route('persons.encounters.create', [legalEntity(), 'person' => $personId]) }}"
                    class="button-primary flex items-center gap-2 px-4 py-2 text-sm shadow-sm"
                >
                    @icon('plus', 'w-4 h-4')
                    {{ __('encounters.new') }}
                </a>
            @endcan

            <div x-data="{ open: false }" class="relative">
                <button
                    @click="open = ! open"
                    @click.outside="open = false"
                    class="button-primary-outline flex items-center gap-2 px-4 py-2 text-sm shadow-sm"
                    style="margin: 0 !important"
                >
                    {{ __('forms.actions') }}
                    @icon('menu', 'w-4 h-4')
                </button>

                <div
                    x-show="open"
                    x-cloak
                    x-transition:enter="transition ease-out duration-100"
                    x-transition:enter-start="transform opacity-0 scale-95"
                    x-transition:enter-end="transform opacity-100 scale-100"
                    x-transition:leave="transition ease-in duration-75"
                    x-transition:leave-start="transform opacity-100 scale-100"
                    x-transition:leave-end="transform opacity-0 scale-95"
                    class="dropdown-menu right-0 flex max-h-87.5 w-max max-w-100 min-w-65 flex-col"
                >
                    <div class="custom-scrollbar overflow-y-auto">
                        @can('create', DeclarationRequest::class)
                            <a
                                href="{{ route('declaration.create', [legalEntity(), 'person' => $personId]) }}"
                                class="dropdown-item"
                            >
                                @icon('file-text', 'w-4 h-4 shrink-0')
                                {{ __('patients.sign_declaration') }}
                            </a>
                        @endcan
                        @can('create', DiagnosticReport::class)
                            <a
                                href="{{ route('diagnostic-report.create', [legalEntity(), 'person' => $personId]) }}"
                                class="dropdown-item"
                            >
                                @icon('activity', 'w-4 h-4 shrink-0')
                                {{ __('diagnostic-reports.create') }}
                            </a>
                        @endcan
                        @can('create', Procedure::class)
                            <a
                                href="{{ route('procedure.create', [legalEntity(), 'person' => $personId]) }}"
                                class="dropdown-item"
                            >
                                @icon('settings', 'w-4 h-4 shrink-0')
                                {{ __('procedures.create') }}
                            </a>
                        @endcan
                        @can('create', Episode::class)
                            <a
                                href="{{ route('persons.episodes.create', [legalEntity(), 'person' => $personId]) }}"
                                class="dropdown-item"
                            >
                                @icon('book', 'w-4 h-4 shrink-0')
                                {{ __('episodes.create') }}
                            </a>
                        @endcan
                        @can('create', Encounter::class)
                            <a
                                href="{{ route('persons.encounters.create', [legalEntity(), 'person' => $personId, 'type' => 'discharge']) }}"
                                class="dropdown-item"
                            >
                                @icon('hospital-bed', 'w-4 h-4 shrink-0')
                                {{ __('patients.discharge_patient') }}
                            </a>
                        @endcan
                        @can('create', Encounter::class)
                            <a
                                href="{{ route('persons.encounters.create', [legalEntity(), 'person' => $personId, 'type' => 'hospitalization_refusal']) }}"
                                class="dropdown-item"
                            >
                                @icon('cancel', 'w-4 h-4 shrink-0')
                                {{ __('patients.hospitalization_refusal') }}
                            </a>
                        @endcan
                    </div>
                </div>
            </div>

            <livewire:person.records.patient-approval
                :person-id="$personId"
                :key="'patient-approval-'.$personId"
                @approval-message="$refresh"
            />

            <button
                type="button"
                class="button-sync flex items-center gap-2 px-4 py-2 text-sm shadow-sm"
                style="margin: 0 !important"
            >
                @icon('refresh', 'w-4 h-4')
                <span>{{ __('forms.synchronise_with_eHealth') }}</span>
            </button>
        </div>
    </x-slot>

    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    @php
        $patientAddresses = collect($form->person['addresses'] ?? []);
        $address = $patientAddresses->firstWhere('type', 'RESIDENCE') ?? $patientAddresses->first() ?? [];
        $documentsList = $form->person['documents'] ?? [];
    @endphp

    <div
        class="breadcrumb-form shift-content px-4 pt-4 pb-10"
        data-confidant-scope
        x-data="{
             showConfidantPersonDrawer: $wire.entangle('showConfidantPersonDrawer'),
             showDeactivateConfidantPersonDrawer: @if($canManageConfidantRelationships) $wire.entangle('showDeactivateConfidantPersonDrawer') @else false @endif,
             showDocumentDrawer: false,
             showAuthDrawer: @if($canManageConfidantRelationships) $wire.entangle('showAuthDrawer') @else false @endif,
             showSignatureDrawer: @if($canManageConfidantRelationships) $wire.entangle('showSignatureDrawer') @else false @endif,
             showTerminateModal: @if($canManageConfidantRelationships) $wire.entangle('showTerminateModal') @else false @endif,
             deactivateDocIndex: null,
             selectedPatient: null,
             confidantPerson: $wire.entangle('newConfidantPerson'),
             confidantPersons: $wire.entangle('form.person.confidantPersons'),
             selectedConfidantIndex: null,
             documentRelationshipTypes: @js($this->dictionaries['DOCUMENT_RELATIONSHIP_TYPE']),
             documentTypes: @js($this->dictionaries['DOCUMENT_TYPE']),
             phoneTypes: @js($this->dictionaries['PHONE_TYPE']),
             newDocument: {
                 type: '',
                 typeLabel: '',
                 number: '',
                 issuedBy: '',
                 issuedAt: '',
                 expiryDate: ''
             },
             isEditing: false,
             editingIndex: null,
             isEditingLegalRep: false,
             editingLegalRepIndex: null,
             resetForm() {
                 this.newDocument = {
                     type: '',
                     typeLabel: '',
                     number: '',
                     issuedBy: '',
                     issuedAt: '',
                     expiryDate: ''
                 };
                 this.isEditing = false;
                 this.editingIndex = null;
                 this.isEditingLegalRep = false;
                 this.editingLegalRepIndex = null;
                 this.showDocumentDrawer = false;
             },
             resetSearchFilters() {
                 this.selectedPatient = null;
                 $wire.form.firstName = '';
                 $wire.form.lastName = '';
                 $wire.form.noLastName = false;
                 $wire.form.birthDate = '';
                 $wire.form.secondName = '';
                 $wire.form.taxId = '';
                 $wire.form.phoneNumber = '';
                 $wire.form.documentType = '';
                 $wire.form.documentNumber = '';
                 $wire.confidantPerson = [];
             },
             editDocument(index) {
                 if (! this.confidantPerson?.documentsRelationship) {
                     return;
                 }

                 const relationshipDocument = this.confidantPerson.documentsRelationship[index];

                 this.newDocument = {
                     type: relationshipDocument.type,
                     typeLabel: relationshipDocument.type,
                     number: relationshipDocument.number,
                     issuedBy: relationshipDocument.issuedBy,
                     issuedAt: relationshipDocument.issuedAt,
                     expiryDate: relationshipDocument.activeTo || ''
                 };
                 this.isEditing = true;
                 this.editingIndex = index;
                 this.showDocumentDrawer = true;
             },
             editLegalRepresentative(index) {
                 this.isEditingLegalRep = true;
                 this.editingLegalRepIndex = index;
                 this.showConfidantPersonDrawer = true;
             },
             saveConfidantPerson() {
                 if (this.isEditingLegalRep && this.editingLegalRepIndex !== null && this.selectedPatient) {
                     this.showConfidantPersonDrawer = false;
                     this.isEditingLegalRep = false;
                     this.editingLegalRepIndex = null;
                 }
             },
             addNewConfidant() {
                 if (this.newDocument.type && this.newDocument.number && this.newDocument.issuedBy && this.newDocument.issuedAt) {
                     if (! this.confidantPerson.documentsRelationship) {
                         this.confidantPerson.documentsRelationship = [];
                     }

                     const documentData = {
                         type: this.newDocument.type,
                         number: this.newDocument.number,
                         issuedBy: this.newDocument.issuedBy,
                         issuedAt: this.newDocument.issuedAt,
                         activeTo: this.newDocument.expiryDate
                     };

                     if (this.isEditing && this.editingIndex !== null) {
                         this.confidantPerson.documentsRelationship[this.editingIndex] = documentData;
                         this.isEditing = false;
                         this.editingIndex = null;
                     } else {
                         this.confidantPerson.documentsRelationship.push(documentData);
                     }

                     this.newDocument = {
                         type: '',
                         typeLabel: '',
                         number: '',
                         issuedBy: '',
                         issuedAt: '',
                         expiryDate: ''
                     };

                     this.confidantPerson = { ...this.confidantPerson };
                 }
             }
         }"
        x-effect="
            document.body.style.overflow =
                showConfidantPersonDrawer ||
                showDeactivateConfidantPersonDrawer ||
                showDocumentDrawer ||
                showAuthDrawer ||
                showSignatureDrawer ||
                showTerminateModal
                    ? 'hidden'
                    : ''
        "
    >
        <div id="accordion-open" data-accordion="open" class="flex flex-col gap-4">
            <div
                x-data="{ open: true }"
                class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <h2>
                    <button
                        type="button"
                        class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                        @click="open = ! open"
                        :aria-expanded="open"
                    >
                        <span class="text-base font-semibold text-gray-900 dark:text-white">
                            {{ __('patients.passport_data') }}
                        </span>
                        @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
                    </button>
                </h2>
                <div x-show="open" wire:ignore.self>
                    <div class="border-t border-gray-100 px-6 pt-6 pb-6 dark:border-gray-700">
                        <div class="mb-6 flex items-center justify-end">
                            @can('syncPersonData', Person::class)
                                <button
                                    type="button"
                                    class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                    style="margin: 0 !important"
                                    wire:click="syncPersonDataFromEHealth()"
                                    wire:loading.attr="disabled"
                                    wire:target="syncPersonDataFromEHealth"
                                >
                                    @icon('refresh', 'w-4 h-4')
                                    <span>{{ $isSyncing ? __('forms.sync_retry') : __('patients.sync_personal_data') }}</span>
                                </button>
                            @endcan
                        </div>

                        @php
                            $primaryName = collect($form->person['names'] ?? [])->firstWhere('language', 'uk')
                                ?? ($form->person['names'][0] ?? []);
                        @endphp
                        <div class="form-row-3">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ $primaryName['lastName'] ?? '-' }}"
                                />
                                <label class="label">{{ __('forms.last_name') }}</label>
                            </div>
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ $primaryName['firstName'] ?? '-' }}"
                                />
                                <label class="label">{{ __('forms.first_name') }}</label>
                            </div>
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ $primaryName['secondName'] ?? '-' }}"
                                />
                                <label class="label">{{ __('forms.second_name') }}</label>
                            </div>
                        </div>

                        <div class="form-row-3">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ !empty($form->person['birthDate']) ? Carbon::parse($form->person['birthDate'])->format('d.m.Y') : '-' }}"
                                />
                                <label class="label">{{ __('forms.birth_date') }}</label>
                            </div>
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ $form->person['birthSettlement'] ?? '-' }}"
                                />
                                <label class="label">{{ __('forms.birth_settlement') }}</label>
                            </div>
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ $form->person['birthCountry'] ?? '-' }}"
                                />
                                <label class="label">{{ __('forms.birth_country') }}</label>
                            </div>
                        </div>

                        <div class="form-row-3">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    class="input peer"
                                    placeholder=" "
                                    readonly
                                    value="{{ Gender::tryFrom($form->person['gender'] ?? '')?->label() ?? '-' }}"
                                />
                                <label class="label">{{ __('forms.gender') }}</label>
                            </div>
                            @if ($this->canViewPersonalData)
                                <div class="form-group group">
                                    <input
                                        type="text"
                                        class="input peer"
                                        placeholder=" "
                                        readonly
                                        value="{{ $form->person['taxId'] ?? '-' }}"
                                    />
                                    <label class="label">{{ __('forms.rnokpp') }}</label>
                                </div>
                            @endif
                        </div>

                        @if ($this->canViewPersonalData)
                            <div class="mt-8">
                                <h3 class="mb-4 text-base font-semibold text-gray-900 dark:text-white">
                                    {{ __('patients.person_documents') }}
                                </h3>
                                <div class="table-scroll">
                                <table class="table-input w-full">
                                    <thead class="thead-input">
                                        <tr>
                                            <th scope="col" class="th-input">{{ __('forms.document_type') }}</th>
                                            <th scope="col" class="th-input">{{ __('forms.number') }}</th>
                                            <th scope="col" class="th-input">{{ __('forms.issued_by') }}</th>
                                            <th scope="col" class="th-input">{{ __('forms.issued_at') }}</th>
                                            <th scope="col" class="th-input">{{ __('forms.valid_until') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @if (!empty($documentsList))
                                            @foreach ($documentsList as $document)
                                                <tr>
                                                    <td class="td-input font-medium text-gray-900 dark:text-white">
                                                        {{ $dictionaries['DOCUMENT_TYPE'][$document['type']] ?? $document['type'] }}
                                                    </td>
                                                    <td class="td-input text-gray-700 dark:text-gray-300">
                                                        {{ $document['number'] ?? '-' }}
                                                    </td>
                                                    <td class="td-input text-gray-700 dark:text-gray-300">
                                                        {{ $document['issuedBy'] ?? '-' }}
                                                    </td>
                                                    <td class="td-input text-gray-700 dark:text-gray-300">
                                                        {{ !empty($document['issuedAt']) ? Carbon::parse($document['issuedAt'])->format('d.m.Y') : '-' }}
                                                    </td>
                                                    <td class="td-input text-gray-700 dark:text-gray-300">
                                                        {{ !empty($document['expirationDate']) ? Carbon::parse($document['expirationDate'])->format('d.m.Y') : '-' }}
                                                    </td>
                                                </tr>
                                            @endforeach
                                        @else
                                            <tr>
                                                <td colspan="5" class="td-input py-4 text-center text-gray-500">
                                                    {{ __('patients.no_documents') }}
                                                </td>
                                            </tr>
                                        @endif
                                    </tbody>
                                </table>
                                </div>
                            </div>

                            <div class="mt-8">
                                <h3 class="mb-4 text-base font-semibold text-gray-900 dark:text-white">
                                    {{ __('forms.address') }}
                                </h3>

                                <div class="form-row-3">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['area'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.area') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['region'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.region') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $dictionaries['SETTLEMENT_TYPE'][$address['settlementType'] ?? ''] ?? ($address['settlementType'] ?? '-') }}"
                                        />
                                        <label class="label">{{ __('forms.settlement_type') }}</label>
                                    </div>
                                </div>

                                <div class="form-row-3">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['settlement'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.settlement') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $dictionaries['STREET_TYPE'][$address['streetType'] ?? ''] ?? ($address['streetType'] ?? '-') }}"
                                        />
                                        <label class="label">{{ __('forms.street_type') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['street'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.street') }}</label>
                                    </div>
                                </div>

                                <div class="form-row-3">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['building'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.building') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['apartment'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.apartment') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $address['zip'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.zip_code') }}</label>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            @if ($this->canViewPersonalData || Auth::user()->can('syncPersonData', Person::class))
                <div
                    x-data="{ open: true }"
                    class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <h2>
                        <button
                            type="button"
                            class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                            @click="open = ! open"
                            :aria-expanded="open"
                        >
                            <span class="text-base font-semibold text-gray-900 dark:text-white">
                                {{ __('patients.contact_data') }}
                            </span>
                            @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
                        </button>
                    </h2>
                    <div x-show="open" wire:ignore.self>
                        <div class="border-t border-gray-100 px-6 pt-6 pb-6 dark:border-gray-700">
                            <div class="mb-6 flex items-center justify-end">
                                @can('syncPersonData', Person::class)
                                    <button
                                        type="button"
                                        class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                        style="margin: 0 !important"
                                        wire:click="syncPersonDataFromEHealth()"
                                        wire:loading.attr="disabled"
                                        wire:target="syncPersonDataFromEHealth"
                                    >
                                        @icon('refresh', 'w-4 h-4')
                                        <span>{{ $isSyncing ? __('forms.sync_retry') : __('patients.sync_personal_data') }}</span>
                                    </button>
                                @endcan
                            </div>

                            @if ($this->canViewPersonalData)
                                @php
                                    $phonesList = $form->person['phones'] ?? [];
                                    $firstPhone = $phonesList[0] ?? null;
                                    $otherPhones = array_slice($phonesList, 1);
                                @endphp

                                <div class="form-row-3">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $firstPhone ? ($dictionaries['PHONE_TYPE'][$firstPhone['type']] ?? $firstPhone['type']) : '-' }}"
                                        />
                                        <label class="label">{{ __('forms.phone_type') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $firstPhone['number'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.phone') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $form->person['email'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('patients.email_address') }}</label>
                                    </div>
                                </div>

                                @foreach ($otherPhones as $phone)
                                    <div class="form-row-3">
                                        <div class="form-group group">
                                            <input
                                                type="text"
                                                class="input peer"
                                                placeholder=" "
                                                readonly
                                                value="{{ $dictionaries['PHONE_TYPE'][$phone['type']] ?? $phone['type'] }}"
                                            />
                                            <label class="label">{{ __('forms.phone_type') }}</label>
                                        </div>
                                        <div class="form-group group">
                                            <input
                                                type="text"
                                                class="input peer"
                                                placeholder=" "
                                                readonly
                                                value="{{ $phone['number'] ?? '-' }}"
                                            />
                                            <label class="label">{{ __('forms.phone') }}</label>
                                        </div>
                                    </div>
                                @endforeach
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            @if ($this->canViewPersonalData || Auth::user()->canAny(['viewEmergencyContact', 'syncPersonData'], Person::class))
                <div
                    x-data="{ open: true }"
                    class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <h2>
                        <button
                            type="button"
                            class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                            @click="open = ! open"
                            :aria-expanded="open"
                        >
                            <span class="text-base font-semibold text-gray-900 dark:text-white">
                                {{ __('patients.emergency_contact') }}
                            </span>
                            @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
                        </button>
                    </h2>

                    <div x-show="open" wire:ignore.self>
                        <div class="border-t border-gray-100 px-6 pt-6 pb-6 dark:border-gray-700">
                            <div class="mb-6 flex items-center justify-end gap-4">
                                @can('viewEmergencyContact', Person::class)
                                    <button
                                        type="button"
                                        class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                        style="margin: 0 !important"
                                        wire:click.prevent="openEmergencyContactModal"
                                    >
                                        @icon('phone', 'w-4 h-4')
                                        <span>{{ __('patients.emergency_contact_request.get_contact') }}</span>
                                    </button>
                                @endcan

                                @can('syncPersonData', Person::class)
                                    <button
                                        type="button"
                                        class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                        style="margin: 0 !important"
                                        wire:click="syncPersonDataFromEHealth()"
                                        wire:loading.attr="disabled"
                                        wire:target="syncPersonDataFromEHealth"
                                    >
                                        @icon('refresh', 'w-4 h-4')
                                        <span>{{ $isSyncing ? __('forms.sync_retry') : __('patients.sync_personal_data') }}</span>
                                    </button>
                                @endcan
                            </div>

                            @if ($this->canViewPersonalData)
                                @php
                                    $emergency = $form->person['emergencyContact'] ?? [];
                                    $emergencyPhones = $emergency['phones'] ?? [];
                                    $firstEmergencyPhone = $emergencyPhones[0] ?? null;
                                @endphp

                                <div class="form-row-3">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $emergency['lastName'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.last_name') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $emergency['firstName'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.first_name') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $emergency['secondName'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.second_name') }}</label>
                                    </div>
                                </div>

                                <div class="form-row-3">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $firstEmergencyPhone ? ($dictionaries['PHONE_TYPE'][$firstEmergencyPhone['type']] ?? $firstEmergencyPhone['type']) : '-' }}"
                                        />
                                        <label class="label">{{ __('forms.phone_type') }}</label>
                                    </div>
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            class="input peer"
                                            placeholder=" "
                                            readonly
                                            value="{{ $firstEmergencyPhone['number'] ?? '-' }}"
                                        />
                                        <label class="label">{{ __('forms.phone') }}</label>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            @can('view', ConfidantPerson::class)
                <div
                    x-data="{ open: true, isExpired: null }"
                    class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    <h2>
                        <button
                            type="button"
                            class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                            @click="open = ! open"
                            :aria-expanded="open"
                        >
                            <span class="text-base font-semibold text-gray-900 dark:text-white">
                                {{ __('patients.patient_legal_representative') }}
                            </span>
                            @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
                        </button>
                    </h2>
                    <div x-show="open" wire:ignore.self>
                        <div class="border-t border-gray-100 px-6 pt-6 pb-6 dark:border-gray-700">
                            <div class="mb-4 flex flex-wrap items-center justify-between gap-4">
                                <h3 class="text-base font-semibold text-gray-900 dark:text-white">
                                    {{ __('patients.confidant_persons') }}
                                </h3>
                                <div class="form-group group ml-auto w-48">
                                    <x-forms.listbox :is-clearable="true">
                                        <select
                                            id="filterIsExpired"
                                            x-model.boolean="isExpired"
                                            class="input-select peer w-full"
                                        >
                                            <option value="">{{ __('forms.all') }}</option>
                                            <option value="false">{{ __('patients.active_status') }}</option>
                                            <option value="true">{{ __('patients.inactive_status') }}</option>
                                        </select>
                                    </x-forms.listbox>
                                    <label class="label" for="filterIsExpired">{{ __('forms.status.label') }}</label>
                                </div>
                                <button
                                    type="button"
                                    class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                    wire:click.prevent="syncConfidantPersons"
                                    style="margin: 0 !important"
                                >
                                    @icon('refresh', 'w-4 h-4')
                                    <span>{{ __('patients.sync_legal_representatives') }}</span>
                                </button>
                            </div>

                            <div class="table-scroll">
                            <table class="table-input w-full">
                                <thead class="thead-input">
                                    <tr>
                                        <th scope="col" class="th-input">{{ __('forms.personal_data') }}</th>
                                        <th scope="col" class="th-input">{{ __('forms.document') }}</th>
                                        <th scope="col" class="th-input">{{ __('forms.phone') }}</th>
                                        <th scope="col" class="th-input">
                                            {{ __('patients.relationship_active_to') }}
                                        </th>
                                        <th scope="col" class="th-input">
                                            {{ __('patients.relationship_confirmation_document') }}
                                        </th>
                                        <th scope="col" class="th-input">{{ __('forms.status.label') }}</th>
                                        <th scope="col" class="th-input text-center">{{ __('forms.action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @php
                                        $confidantPersons = $form->person['confidantPersons'] ?? [];
                                    @endphp
                                    @if (!empty($confidantPersons))
                                        @foreach ($confidantPersons as $key => $relationship)
                                            @php
                                                $confidant = $relationship['person'] ?? [];
                                                $confidantName = $confidant['names'][0] ?? [];
                                                $confidantPhone = $confidant['phones'][0] ?? null;
                                            @endphp
                                            <tr
                                                wire:key="confidant-{{ $key }}"
                                                x-show="isExpired === null || isExpired === {{ $relationship['isActive'] ? 'false' : 'true' }}"
                                            >
                                                <td class="td-input align-top font-medium text-gray-900 dark:text-white">
                                                    <div>
                                                        {{ $confidantName['lastName'] ?? '' }} {{ $confidantName['firstName'] ?? '' }} {{ $confidantName['secondName'] ?? '' }}
                                                    </div>
                                                    <div class="mt-1 text-xs font-normal text-gray-500">
                                                        {{ __('forms.gender') }} : {{ Gender::tryFrom($confidant['gender'] ?? '')?->label() ?? '-' }}
                                                    </div>
                                                    <div class="text-xs font-normal text-gray-500">
                                                        @if ($confidant['noTaxId'] ?? false)
                                                            {{ __('forms.rnokpp') }}: {{ __('forms.no_tax_id') }}
                                                        @else
                                                            {{ __('forms.rnokpp') }}: {{ ($confidant['taxId'] ?? null) ?: '-' }}
                                                        @endif
                                                    </div>
                                                    <div class="text-xs font-normal text-gray-500">
                                                        {{ __('patients.unzr') }}: {{ ($confidant['unzr'] ?? null) ?: '-' }}
                                                    </div>
                                                </td>
                                                <td class="td-input align-top">
                                                    @if (!empty($confidant['documents']))
                                                        @foreach ($confidant['documents'] as $doc)
                                                            <div class="mb-1">
                                                                <span
                                                                    class="font-medium"
                                                                    >{{ $dictionaries['DOCUMENT_TYPE'][$doc['type']] ?? $doc['type'] }}</span
                                                                ><br />
                                                                <span class="text-xs text-gray-500">{{ $doc['number'] ?? '' }}</span>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        -
                                                    @endif
                                                </td>
                                                <td class="td-input align-top">
                                                    @if ($confidantPhone)
                                                        <span class="font-medium">{{ $dictionaries['PHONE_TYPE'][$confidantPhone['type']] ?? $confidantPhone['type'] }}</span>
                                                        <br />
                                                        <span class="text-xs text-gray-500">{{ $confidantPhone['number'] ?? '' }}</span>
                                                    @else
                                                        -
                                                    @endif
                                                </td>
                                                <td class="td-input align-top font-medium text-gray-900 dark:text-white">
                                                    {{ !empty($relationship['activeTo']) ? Carbon::parse($relationship['activeTo'])->format('d.m.Y') : '-' }}
                                                </td>
                                                <td class="td-input align-top">
                                                    @if (!empty($relationship['documentsRelationship']))
                                                        @foreach ($relationship['documentsRelationship'] as $docRel)
                                                            <div class="mb-1">
                                                                <span
                                                                    class="font-medium"
                                                                    >{{ $dictionaries['DOCUMENT_RELATIONSHIP_TYPE'][$docRel['type']] ?? $docRel['type'] }}</span
                                                                ><br />
                                                                <span class="text-xs text-gray-500">{{ $docRel['number'] ?? '' }}</span>
                                                                <br />
                                                                <span class="text-xs text-gray-500">
                                                                    {{ $docRel['recordType'] ? $dictionaries['DOCUMENT_RELATIONSHIP_RECORD_TYPE'][$docRel['recordType']] : '-' }}
                                                                </span>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        -
                                                    @endif
                                                </td>
                                                <td class="td-input align-top">
                                                    @if ($relationship['isActive'])
                                                        <span class="rounded-full bg-green-100 px-2 py-1 text-xs font-semibold text-green-800 dark:bg-green-900 dark:text-green-200">
                                                            {{ __('patients.active_status') }}
                                                        </span>
                                                    @else
                                                        <span class="rounded-full bg-red-100 px-2 py-1 text-xs font-semibold text-red-800 dark:bg-red-900 dark:text-red-200">
                                                            {{ __('patients.inactive_status') }}
                                                        </span>
                                                    @endif
                                                    <div class="mt-2 text-xs text-gray-500">
                                                        {{ __('patients.verification_status') }}:
                                                        {{ $relationship['verificationStatus'] ? $dictionaries['PERSONS_RELATIONSHIP_VERIFICATION_STATUSES'][$relationship['verificationStatus']] : '-' }}
                                                    </div>
                                                    <div class="text-xs text-gray-500">
                                                        {{ __('patients.verification_reason') }}:
                                                        {{ $relationship['verificationReason'] ? $dictionaries['PERSONS_RELATIONSHIP_VERIFICATION_REASONS'][$relationship['verificationReason']] : '-' }}
                                                    </div>
                                                    <div class="text-xs text-gray-500">
                                                        {{ __('patients.verification_comment') }}: {{ $relationship['verificationComment'] ?: '-' }}
                                                    </div>
                                                </td>
                                                <td class="td-input text-center align-top">
                                                    <div
                                                        class="relative"
                                                        x-data="{ openDropdown: false }"
                                                        @click.outside="openDropdown = false"
                                                    >
                                                        <button
                                                            @click="openDropdown = ! openDropdown"
                                                            type="button"
                                                            class="cursor-pointer rounded-full p-1 transition-colors hover:bg-gray-100 dark:hover:bg-gray-700"
                                                        >
                                                            @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                                        </button>
                                                        <div
                                                            x-show="openDropdown"
                                                            x-transition
                                                            x-cloak
                                                            class="absolute right-0 z-10 w-56 rounded border border-gray-200 bg-white whitespace-nowrap shadow-lg dark:border-gray-600 dark:bg-gray-700"
                                                        >
                                                            <div class="py-1">
                                                                {{-- A relationship the eHealth id of which is not known locally cannot be deactivated there --}}
                                                                @if ($relationship['isActive'] && !empty($relationship['uuid']))
                                                                    @can('create', ConfidantPerson::class)
                                                                        <button
                                                                            type="button"
                                                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm whitespace-nowrap text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                                            @click.prevent="
                                                                                $wire.selectedConfidantPersonId = '{{ $confidant['uuid'] ?? '' }}';
                                                                                selectedConfidantIndex = '{{ $key }}';
                                                                                showDeactivateConfidantPersonDrawer = true;
                                                                                openDropdown = false;
                                                                            "
                                                                        >
                                                                            @icon('close-circle', 'w-4 h-4 text-gray-600 dark:text-gray-300')
                                                                            {{ __('patients.deactivate_relationship') }}
                                                                        </button>
                                                                    @endcan
                                                                @endif
                                                            </div>
                                                        </div>
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    @else
                                        <tr>
                                            <td colspan="7" class="td-input py-4 text-center text-gray-500">
                                                {{ __('patients.no_confidant_persons') }}
                                            </td>
                                        </tr>
                                    @endif
                                </tbody>
                            </table>
                            </div>

                            @can('create', ConfidantPerson::class)
                                @if (!$this->hasLegalCapacityDocument())
                                    <button
                                        type="button"
                                        @click="
                                            resetForm();
                                            resetSearchFilters();
                                            confidantPerson.documentsRelationship = [];
                                            showConfidantPersonDrawer = true;
                                        "
                                        class="mt-4 flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                    >
                                        @icon('plus', 'w-4 h-4')
                                        <span>{{ __('patients.add_confidant_person') }}</span>
                                    </button>
                                @endif
                            @endcan
                        </div>

                        @can('viewRequests', ConfidantPerson::class)
                            <div
                                x-data="{ status: '' }"
                                class="mt-8 border-t border-gray-100 px-6 pt-6 pb-6 dark:border-gray-700"
                            >
                                <div class="mb-4 flex flex-wrap items-center justify-between gap-4">
                                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">
                                        {{ __('patients.confidant_relationship_requests') }}
                                    </h3>
                                    <div class="form-group group ml-auto w-48">
                                        <x-forms.listbox :is-clearable="true">
                                            <select
                                                id="filterRequestStatus"
                                                x-model="status"
                                                class="input-select peer w-full"
                                            >
                                                <option value="" selected>{{ __('forms.select') }}</option>
                                                @foreach (ConfidantPersonRelationshipRequestStatus::awaitingUser() as $requestStatus)
                                                    <option value="{{ $requestStatus->value }}">{{ $requestStatus->label() }}</option>
                                                @endforeach
                                            </select>
                                        </x-forms.listbox>
                                        <label class="label" for="filterRequestStatus">{{ __('forms.status.label') }}</label>
                                    </div>
                                    <button
                                        wire:click.prevent="syncConfidantPersonRelationshipRequestsList"
                                        type="button"
                                        class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                        style="margin: 0 !important"
                                    >
                                        @icon('refresh', 'w-4 h-4')
                                        <span>{{ __('patients.sync_requests') }}</span>
                                    </button>
                                </div>

                                <div class="table-scroll">
                                <table class="table-input w-full">
                                    <thead class="thead-input">
                                        <tr>
                                            <th scope="col" class="th-input">{{ __('ID') }}</th>
                                            <th scope="col" class="th-input">{{ __('forms.status.label') }}</th>
                                            <th scope="col" class="th-input">{{ __('forms.action') }}</th>
                                            <th scope="col" class="th-input">{{ __('patients.channel') }}</th>
                                            <th scope="col" class="th-input text-center">{{ __('forms.action') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @if (!empty($confidantPersonRelationshipRequests))
                                            @foreach ($confidantPersonRelationshipRequests as $index => $req)
                                                <tr
                                                    data-status="{{ $req['status']->value }}"
                                                    x-show="status === '' || status === $el.dataset.status"
                                                >
                                                    <td class="td-input align-top text-sm font-medium break-all text-gray-900 dark:text-white">
                                                        {{ $req['uuid'] }}
                                                    </td>
                                                    <td class="td-input align-top">
                                                        @php
                                                            $statusClass = match ($req['status']) {
                                                                ConfidantPersonRelationshipRequestStatus::APPROVED,
                                                                ConfidantPersonRelationshipRequestStatus::COMPLETED => 'text-green-800 bg-green-100 dark:bg-green-900 dark:text-green-200',
                                                                ConfidantPersonRelationshipRequestStatus::NEW => 'text-yellow-800 bg-yellow-100 dark:bg-yellow-900 dark:text-yellow-200',
                                                                ConfidantPersonRelationshipRequestStatus::CANCELLED => 'text-red-800 bg-red-100 dark:bg-red-900 dark:text-red-200',
                                                                default => 'text-gray-800 bg-gray-100 dark:bg-gray-700 dark:text-gray-200',
                                                            };
                                                        @endphp
                                                        <span class="px-2 py-1 text-xs font-semibold rounded-full {{ $statusClass }}">
                                                            {{ $req['status']?->label() ?? '-' }}
                                                        </span>
                                                    </td>
                                                    <td class="td-input align-top font-medium text-gray-900 dark:text-white">
                                                        @if (empty($req['action']))
                                                            -
                                                        @else
                                                            {{ $req['action'] === 'INSERT' ? __('patients.activate_relationship') : __('patients.deactivate_relationship') }}
                                                        @endif
                                                    </td>
                                                    <td class="td-input align-top font-medium text-gray-900 dark:text-white">
                                                        {{ $req['channel'] === 'MIS' ? __('patients.mis_system') : $req['channel'] }}
                                                    </td>
                                                    <td class="td-input text-center align-top">
                                                        <div
                                                            class="relative"
                                                            x-data="{ openRequestDropdown: false }"
                                                            @click.outside="openRequestDropdown = false"
                                                        >
                                                            <button
                                                                @click="openRequestDropdown = ! openRequestDropdown"
                                                                type="button"
                                                                class="cursor-pointer rounded-full p-1 transition-colors hover:bg-gray-100 dark:hover:bg-gray-700"
                                                            >
                                                                @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                                            </button>

                                                            <div
                                                                x-show="openRequestDropdown"
                                                                x-transition
                                                                x-cloak
                                                                class="absolute right-0 z-10 w-44 rounded border border-gray-200 bg-white shadow-lg dark:border-gray-600 dark:bg-gray-700"
                                                            >
                                                                <div class="py-1">
                                                                    @if ($req['status'] === ConfidantPersonRelationshipRequestStatus::APPROVED)
                                                                        <button
                                                                            type="button"
                                                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                                            wire:click.prevent="signFromRequest('{{ $req['uuid'] }}')"
                                                                        >
                                                                            {{ __('forms.sign') }}
                                                                        </button>
                                                                    @else
                                                                        <button
                                                                            type="button"
                                                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                                            wire:click.prevent="approveFromRequest('{{ $req['uuid'] }}')"
                                                                        >
                                                                            {{ __('forms.confirm') }}
                                                                        </button>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        @else
                                            <tr>
                                                <td colspan="5" class="td-input py-4 text-center text-gray-500">
                                                    {{ __('patients.no_requests') }}
                                                </td>
                                            </tr>
                                        @endif
                                    </tbody>
                                </table>
                                </div>
                            </div>
                        @endcan
                    </div>
                </div>
            @endcan
        </div>

        <div
            x-data="{ open: true }"
            class="mt-4 rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
        >
            <h2>
                <button
                    type="button"
                    class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                    @click="open = ! open"
                    :aria-expanded="open"
                >
                    <span class="text-base font-semibold text-gray-900 dark:text-white">
                        {{ __('patients.authentication_methods') }}
                    </span>
                    @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
                </button>
            </h2>
            <div x-show="open" wire:ignore.self>
                <div class="border-t border-gray-100 px-6 pt-6 pb-6 dark:border-gray-700">
                    <div class="mb-6 flex items-center justify-end">
                        <button
                            type="button"
                            class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                            wire:click.prevent="syncAuthMethods"
                            style="margin: 0 !important"
                        >
                            @icon('refresh', 'w-4 h-4')
                            <span>{{ __('patients.sync_auth_methods') }}</span>
                        </button>
                    </div>

                    @if (!empty($authenticationMethods))
                        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                            @foreach ($authenticationMethods as $methodIndex => $method)
                                <div class="relative rounded-xl border border-gray-200 p-6 dark:border-gray-700">
                                    <div class="mb-4 flex items-start justify-between">
                                        <div>
                                            <h3 class="text-base font-semibold text-gray-900 dark:text-white">
                                                {{ AuthenticationMethod::from($method['type'])->label() }}
                                            </h3>
                                            <p class="mt-1 text-xs text-gray-500">
                                                {{ __('patients.authentication_method_name') }}:
                                                <span class="font-medium text-gray-700 dark:text-gray-300">{{ $method['alias'] ?: '-' }}</span>
                                            </p>
                                        </div>

                                        @can('update', AuthenticationMethodModel::class)
                                            <!-- Action Menu -->
                                            <div
                                                class="relative"
                                                x-data="{ openOptions: false }"
                                                @click.outside="openOptions = false"
                                            >
                                                <button
                                                    @click="openOptions = ! openOptions"
                                                    type="button"
                                                    class="cursor-pointer rounded-full p-1.5 transition-colors hover:bg-gray-100 dark:hover:bg-gray-700"
                                                >
                                                    @icon('edit-user-outline', 'svg-hover-action w-5 h-5')
                                                </button>
                                                <div
                                                    x-show="openOptions"
                                                    x-transition
                                                    x-cloak
                                                    class="absolute right-0 z-10 w-56 rounded border border-gray-200 bg-white whitespace-nowrap shadow-lg dark:border-gray-600 dark:bg-gray-700"
                                                >
                                                    <div class="py-1">
                                                        @if (($method['type'] ?? '') === 'OTP')
                                                            <button
                                                                type="button"
                                                                class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                                @click.prevent="
                                                                    $wire.set('showAuthMethodModal', true);
                                                                    $wire.selectAuthMethod('{{ $method['uuid'] }}', '{{ $method['type'] }}', {{ AuthStep::CHANGE_PHONE_INITIAL }});
                                                                    openOptions = false;
                                                                "
                                                            >
                                                                {{ __('patients.change_phone_number') }}
                                                            </button>
                                                        @elseif (($method['type'] ?? '') === 'OFFLINE')
                                                            <button
                                                                type="button"
                                                                class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                                @click.prevent="
                                                                    $wire.set('showAuthMethodModal', true);
                                                                    $wire.selectAuthMethod('{{ $method['uuid'] }}', '{{ $method['type'] }}', {{ AuthStep::CHANGE_PHONE_INITIAL }});
                                                                    openOptions = false;
                                                                "
                                                            >
                                                                {{ __('patients.change_method_to_sms') }}
                                                            </button>
                                                        @endif

                                                        <button
                                                            type="button"
                                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                            @click.prevent="
                                                                $wire.set('showAuthMethodModal', true);
                                                                $wire.selectAuthMethod('{{ $method['uuid'] }}', '{{ $method['type'] }}', {{ AuthStep::CHANGE_ALIAS }});
                                                                openOptions = false;
                                                            "
                                                        >
                                                            {{ __('patients.change_method_alias') }}
                                                        </button>

                                                        @if (($method['type'] ?? '') === 'THIRD_PERSON' && count($authenticationMethods) > 1)
                                                            <button
                                                                type="button"
                                                                class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-red-600 hover:bg-gray-50 dark:text-red-400 dark:hover:bg-gray-600"
                                                                @click.prevent="
                                                                    $wire.set('showAuthMethodModal', true);
                                                                    $wire.deactivateAuthMethod('{{ $method['uuid'] }}');
                                                                    openOptions = false;
                                                                "
                                                            >
                                                                {{ __('patients.deactivate_method') }}
                                                            </button>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        @endcan
                                    </div>

                                    @if (($method['type'] ?? '') === 'OTP')
                                        <div class="form-group group">
                                            <input
                                                type="text"
                                                class="input peer"
                                                placeholder=" "
                                                readonly
                                                value="{{ $method['phoneNumber'] ?? '-' }}"
                                            />
                                            <label class="label">{{ __('forms.phone_number') }}</label>
                                        </div>
                                    @elseif (($method['type'] ?? '') === 'THIRD_PERSON')
                                        <div class="space-y-4">
                                            <div class="form-group group">
                                                <input
                                                    type="text"
                                                    class="input peer"
                                                    placeholder=" "
                                                    readonly
                                                    value="{{ $method['confidantPerson']['name'] ?? '-' }}"
                                                />
                                                <label class="label">{{ __('patients.confidant_person') }}</label>
                                            </div>
                                            <div class="form-row-2">
                                                <div class="form-group group">
                                                    <input
                                                        type="text"
                                                        class="input peer"
                                                        placeholder=" "
                                                        readonly
                                                        value="{{ $method['confidantPerson']['taxId'] ?? '-' }}"
                                                    />
                                                    <label class="label">{{ __('forms.rnokpp') }}</label>
                                                </div>
                                                <div class="form-group group">
                                                    <input
                                                        type="text"
                                                        class="input peer"
                                                        placeholder=" "
                                                        readonly
                                                        value="{{ $method['confidantPerson']['unzr'] ?? '-' }}"
                                                    />
                                                    <label class="label">{{ __('patients.unzr') }}</label>
                                                </div>
                                            </div>
                                            @foreach ($method['confidantPerson']['documentsPerson'] ?? [] as $documentIndex => $document)
                                                <div
                                                    class="space-y-4"
                                                    wire:key="confidant-document-{{ $methodIndex }}-{{ $documentIndex }}"
                                                >
                                                    <div class="form-group group">
                                                        <input
                                                            type="text"
                                                            class="input peer"
                                                            placeholder=" "
                                                            readonly
                                                            value="{{ __('patients.documents.' . $document['type']) }}"
                                                        />
                                                        <label class="label">{{ __('forms.document_type') }}</label>
                                                    </div>
                                                    <div class="form-group group">
                                                        <input
                                                            type="text"
                                                            class="input peer"
                                                            placeholder=" "
                                                            readonly
                                                            value="{{ $document['number'] }}"
                                                        />
                                                        <label class="label">{{ __('forms.document_number') }}</label>
                                                    </div>
                                                </div>
                                            @endforeach
                                            @if (!empty($method['confidantPerson']['phones']))
                                                <div class="form-group group">
                                                    <input
                                                        type="text"
                                                        class="input peer"
                                                        placeholder=" "
                                                        readonly
                                                        value="{{ $method['confidantPerson']['phones']['number'] ?? '-' }}"
                                                    />
                                                    <label class="label">{{ __('forms.phone') }}</label>
                                                </div>
                                            @endif
                                        </div>
                                    @elseif (($method['type'] ?? '') === 'OFFLINE')
                                        <p class="text-sm text-gray-500">
                                            {{ __('patients.offline_auth_method_description') }}
                                        </p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="py-4 text-sm text-gray-500">{{ __('patients.no_auth_methods') }}</p>
                    @endif

                    @can('update', AuthenticationMethodModel::class)
                        <div class="relative mt-4" x-data="{ openAdd: false }" @click.outside="openAdd = false">
                            @if ($this->canAddSelfAuthenticationMethod() || $this->canAddThirdPersonAuthenticationMethod())
                                <button
                                    @click="openAdd = ! openAdd"
                                    type="button"
                                    class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 hover:text-blue-800"
                                >
                                    @icon('plus', 'w-4 h-4')
                                    <span>{{ __('patients.add_authentication_method') }}</span>
                                </button>
                            @endif

                            <div
                                x-show="openAdd"
                                x-transition
                                x-cloak
                                class="absolute left-0 z-50 mt-2 w-72 rounded border border-gray-200 bg-white shadow-lg dark:border-gray-600 dark:bg-gray-700"
                            >
                                <div class="py-1">
                                    @if ($this->canAddSelfAuthenticationMethod())
                                        <button
                                            type="button"
                                            @click="
                                                $wire.set('authStep', {{ AuthStep::ADD_NEW_BY_SMS }});
                                                $wire.set('showAuthMethodModal', true);
                                                openAdd = false;
                                            "
                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                        >
                                            {{ AuthenticationMethod::OTP->label() }}
                                        </button>

                                        <button
                                            type="button"
                                            wire:click.prevent="createOfflineAuthMethod"
                                            @click="openAdd = false"
                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                        >
                                            {{ AuthenticationMethod::OFFLINE->label() }}
                                        </button>
                                    @endif

                                    @if ($this->canAddThirdPersonAuthenticationMethod())
                                        <button
                                            type="button"
                                            @click="
                                                $wire.set('authStep', {{ AuthStep::ADD_NEW_BY_THIRD_PERSON }});
                                                $wire.set('showAuthMethodModal', true);
                                                openAdd = false;
                                            "
                                            class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                        >
                                            {{ AuthenticationMethod::THIRD_PERSON->label() }}
                                        </button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endcan
                </div>
            </div>
        </div>

        <div class="mt-8 flex items-center gap-4">
            <a href="{{ route('persons.index', [legalEntity()]) }}" class="button-minor" style="margin: 0 !important">
                {{ __('forms.back') }}
            </a>

            @can('create', PersonRequest::class)
                <a
                    href="{{ route('persons.update', [legalEntity(), $personId]) }}"
                    class="button-primary"
                    style="margin: 0 !important"
                >
                    {{ __('patients.edit_data') }}
                </a>
            @endcan
        </div>

        @if ($canManageConfidantRelationships)
            @include('livewire.person.parts.drawers.add-auth-verification')
            @include('livewire.person.parts.modals.terminate-relationship')
            @include('livewire.person.parts.drawers.deactivate-confidant-person')
        @endif

        @include('livewire.person.parts.drawers.add-confidant-person')

        @if ($showAuthMethodModal)
            @include('livewire.person.parts.modals.choose-auth-method')
        @endif

        @if ($showConfirmationUpdateModal)
            @include('livewire.person.parts.modals.person-update-authentication')
        @endif

        @if ($showEmergencyContactModal)
            @include('livewire.person.parts.modals.emergency-contact')
        @endif
    </div>
    <x-forms.loading />
</x-layouts.patient>
