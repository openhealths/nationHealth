@use(App\Enums\Person\Gender)

<div
    x-data="{
        documentsOpen: false,
        selectedRelationship: null,
        relationshipTypes: @js($this->dictionaries['DOCUMENT_RELATIONSHIP_TYPE']),
        documentRows: [],
        nextKey: 0,
        editingKey: null,
        draft: {},
        attempted: false,
        editorOpen: false,
        today: '{{ now()->toDateString() }}',

        init() {
            this.$watch('documentsOpen', (visible) => {
                this.resetDraft();
                if (! visible) this.editorOpen = false;
            });
        },

        openRelationship({ uuid }) {
            const relationship = Object.values(this.patient.confidantPersons ?? {}).find(entry => entry.uuid === uuid && entry.isActive);
            if (! relationship) return;
            const person = relationship.person;
            const identity = person.documents?.[0];
            this.selectedRelationship = {
                uuid: relationship.uuid,
                name: person.name,
                personId: person.uuid,
                birthDate: person.birthDate,
                birthPlace: [person.birthCountry, person.birthSettlement].filter(Boolean).join(', '),
                gender: person.gender,
                phone: person.phones?.[0]?.number,
                taxId: person.taxId,
                identity: identity && this.$wire.dictionaries.DOCUMENT_TYPE[identity.type],
                identityNumber: identity?.number,
                proofDocuments: relationship.documentsRelationship ?? [],
            };
            this.documentsOpen = true;
        },

        get patient() {
            return this.$wire.form.person;
        },

        get patientName() {
            const names = this.patient.names ?? [];
            const name = names.find((entry) => entry.language === 'uk') ?? names[0];
            return [name?.lastName, name?.firstName, name?.secondName].filter(Boolean).join(' ');
        },

        get hasChanges() {
            const storedRows = this.documentRows.filter((row) => row.original);
            return this.documentRows.some((row) => row.changed)
                || storedRows.length < (this.selectedRelationship?.proofDocuments ?? []).length;
        },

        resetDraft() {
            this.documentRows = (this.selectedRelationship?.proofDocuments ?? []).map((document, key) => ({
                key, original: { ...document }, value: { ...document }, changed: false,
            }));
            this.nextKey = this.documentRows.length;
        },

        editDocument(row = null) {
            this.editingKey = row?.key ?? null;
            const value = row?.value ?? {};
            this.draft = {
                ...value,
                // The registry returns a stored number masked, so a document taken over is typed in whole again
                number: row && ! row.changed ? '' : value.number,
                issuedAt: value.issuedAt?.split('-').reverse().join('.') ?? '',
                expirationDate: value.expirationDate?.split('-').reverse().join('.') ?? '',
            };
            this.attempted = false;
            this.editorOpen = true;
        },

        sendDocuments() {
            // The request replaces all documents of the relationship, so every document left in the table is sent. A
            // stored one comes back from the registry without its full number and issuer, so if it is kept without
            // being entered anew it is sent empty and the validation asks to enter it or remove it
            const documents = this.documentRows.map(({ value, changed }) => (changed ? {
                type: value.type,
                number: value.number,
                issuedBy: value.issuedBy,
                issuedAt: value.issuedAt.split('-').reverse().join('.'),
                activeTo: value.expirationDate?.split('-').reverse().join('.') ?? '',
            } : { type: value.type, number: '', issuedBy: '', issuedAt: '', activeTo: '' }));
            this.$wire.updateConfidantPersonDocuments(this.selectedRelationship.uuid, documents).then(() => {
                if (this.$wire.showAuthDrawer) this.documentsOpen = false;
            });
        },

        isoDate(value) {
            if (! /^\d{2}\.\d{2}\.\d{4}$/.test(value)) return '';
            const iso = value.split('.').reverse().join('-');
            const date = new Date(iso + 'T00:00:00Z');
            return ! Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === iso ? iso : '';
        },

        get datesValid() {
            const issuedAt = this.isoDate(this.draft.issuedAt);
            return issuedAt && issuedAt <= this.today && (! this.draft.expirationDate || this.isoDate(this.draft.expirationDate) > this.today);
        },

        get canStage() {
            const { type, number, issuedBy } = this.draft;
            return Boolean(type && number?.trim() && issuedBy?.trim() && this.datesValid);
        },

        stageDocument() {
            this.attempted = true;
            if (! this.canStage) return;
            const value = {
                ...this.draft,
                issuedAt: this.isoDate(this.draft.issuedAt),
                expirationDate: this.isoDate(this.draft.expirationDate),
            };
            const row = this.documentRows.find((entry) => entry.key === this.editingKey);
            if (row) Object.assign(row, { value, changed: true });
            else this.documentRows.push({ key: this.nextKey++, original: null, value, changed: true });
            this.editorOpen = false;
        },

        undoDocument(row) {
            // A changed stored document gets its stored values back, any other one leaves the request
            if (row.original && row.changed) Object.assign(row, { value: { ...row.original }, changed: false });
            else this.documentRows = this.documentRows.filter((entry) => entry.key !== row.key);
        }
    }"
    @open-relationship-documents.window="openRelationship($event.detail)"
>
    <x-dialog-drawer x-model="documentsOpen" maxWidth="4/5" topClass="top-[57px]" overlayWidth="100%" zIndex="44">
        <x-slot name="title">
            <x-ehealth-marker />
            <span x-show="! hasChanges">{{ __('patients.representative_preview.update') }}</span>
            <span x-show="hasChanges"
                >{{ __('patients.document_preview.review') }} <span x-text="patientName"></span
            ></span>
        </x-slot>

        <p x-show="! hasChanges" class="mb-6 font-semibold text-gray-900 dark:text-white">
            {{ __('forms.patient') }}:
            <span x-text="patientName || '—'"></span>
        </p>

        <fieldset class="fieldset min-w-0">
            <legend class="legend">
                {{ __('patients.patient_legal_representative') }}: <span x-text="selectedRelationship?.name"></span>
            </legend>

            <p class="mb-5 break-words text-gray-900 dark:text-white">
                {{ __('forms.ehealth_id') }}:
                <span x-text="selectedRelationship?.personId || '—'"></span>
            </p>

            <div class="mb-6 flex flex-wrap items-center gap-x-8 gap-y-3 text-sm text-gray-800 dark:text-gray-200">
                <span class="inline-flex items-center gap-2">
                    @icon('calendar-outline', 'size-6 shrink-0')
                    <span class="sr-only">{{ __('forms.birth_date') }}</span>
                    <span x-text="selectedRelationship?.birthDate || '—'"></span>
                </span>
                <span class="inline-flex items-center gap-2">
                    @icon('tabler-phone', 'size-6 shrink-0')
                    <span class="sr-only">{{ __('forms.phone_number') }}</span>
                    <span x-text="selectedRelationship?.phone || '—'"></span>
                </span>
                <span class="inline-flex items-center gap-2">
                    <span class="sr-only">{{ __('forms.gender') }}</span>
                    @icon('person', 'size-6 shrink-0')
                    @foreach (Gender::cases() as $gender)
                        <span
                            data-gender="{{ $gender->value }}"
                            x-show="selectedRelationship?.gender === $el.dataset.gender"
                        >
                            {{ $gender->label() }}
                        </span>
                    @endforeach
                    <span x-show="! selectedRelationship?.gender">—</span>
                </span>
            </div>

            <x-tables.index
                :fieldset="true"
                class="rounded-lg border border-gray-200 shadow-sm dark:border-gray-700"
                tableClass="min-w-[36rem] table-auto!"
                :columns="[
                    ['label' => __('patients.birth_country_and_settlement')],
                    ['label' => __('forms.rnokpp')],
                    ['label' => __('forms.document_type')],
                    ['label' => __('forms.document_number')],
                ]"
            >
                <tr>
                    <td x-text="selectedRelationship?.birthPlace || '—'"></td>
                    <td x-text="selectedRelationship?.taxId || '—'"></td>
                    <td x-text="selectedRelationship?.identity || '—'"></td>
                    <td x-text="selectedRelationship?.identityNumber || '—'"></td>
                </tr>
            </x-tables.index>
        </fieldset>

        <fieldset class="fieldset min-w-0">
            <legend class="legend">{{ __('patients.confidant_person_documents_relationship') }}</legend>

            <x-tables.index
                :fieldset="true"
                class="rounded-lg border border-gray-200 shadow-sm dark:border-gray-700"
                tableClass="min-w-[44rem] table-auto!"
                :columns="[
                    ['label' => __('forms.document_type')],
                    ['label' => __('forms.number')],
                    ['label' => __('forms.issued_by')],
                    ['label' => __('forms.issued_at')],
                    ['label' => __('forms.valid_until')],
                    ['label' => '', 'class' => 'w-px px-2!'],
                    ['label' => __('forms.action'), 'class' => 'w-px px-3! text-center whitespace-nowrap'],
                ]"
            >
                <template x-for="row in documentRows" :key="row.key">
                    <tr>
                        <td x-text="relationshipTypes[row.value.type]"></td>
                        <td x-text="row.value.number"></td>
                        <td x-text="row.value.issuedBy || '—'"></td>
                        <td x-text="row.value.issuedAt?.split('-').reverse().join('.') || '—'"></td>
                        <td x-text="row.value.expirationDate?.split('-').reverse().join('.') || '—'"></td>
                        <td class="px-2! align-middle!">
                            <span
                                x-show="row.changed"
                                :class="row.original
                                    ? 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200'
                                    : 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-300'"
                                class="inline-block rounded px-2 py-1 text-xs whitespace-nowrap"
                                x-text="row.original ? @js(__('patients.document_preview.changed')) : @js(__('patients.document_preview.new'))"
                            ></span>
                        </td>
                        <td class="index-table-td-actions px-3!">
                            <x-patient.record-actions>
                                <button
                                    type="button"
                                    class="dropdown-item py-3! whitespace-nowrap"
                                    @click="
                                        close();
                                        editDocument(row);
                                    "
                                >
                                    @icon('edit2', 'size-4 shrink-0')
                                    {{ __('forms.update') }}
                                </button>
                                <button
                                    type="button"
                                    class="dropdown-item dropdown-delete border-t border-gray-200 py-3! whitespace-nowrap text-red-600! dark:border-gray-600 dark:text-red-400!"
                                    @click="
                                        close();
                                        undoDocument(row);
                                    "
                                >
                                    @icon('delete', 'size-4 shrink-0')
                                    {{ __('patients.document_preview.remove_or_undo') }}
                                </button>
                            </x-patient.record-actions>
                        </td>
                    </tr>
                </template>
                <tr x-show="! documentRows.length">
                    <td colspan="7" class="px-6 py-4 text-center">{{ __('patients.no_documents') }}</td>
                </tr>
            </x-tables.index>

            <button type="button" class="item-add mt-6" @click="editDocument()">{{ __('forms.add_document') }}</button>
        </fieldset>

        <div x-show="hasChanges" class="max-w-280">
            <p class="status-alert-yellow mb-6 flex items-center gap-2">
                @icon('alert-circle', 'size-5 shrink-0')
                {{ __('patients.document_preview.pending') }}
            </p>
            <div class="flex flex-wrap gap-3">
                <button type="button" class="button-primary-outline-red" @click="resetDraft()">
                    {{ __('patients.document_preview.reset') }}
                </button>
                <button
                    type="button"
                    class="button-primary"
                    wire:loading.attr="disabled"
                    wire:target="updateConfidantPersonDocuments"
                    @click="sendDocuments()"
                >
                    {{ __('patients.document_preview.update') }}
                </button>
            </div>
        </div>

        <button x-show="! hasChanges" type="button" class="button-minor" @click="documentsOpen = false">
            {{ __('forms.back') }}
        </button>

        {{-- The code from the SMS, the scanned copies and the signature are asked by the drawers the request continues in --}}
        @include('livewire.person.parts.drawers.relationship-document-editor')
    </x-dialog-drawer>
</div>
