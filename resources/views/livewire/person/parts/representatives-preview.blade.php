@use(App\Models\Relations\ConfidantPerson)

<fieldset
    @class(['min-w-0', 'fieldset' => !($embedded ?? false)])
    x-data="{
        filter: '',
        drawerOpen: false,
        selectedKey: null,
        today: @js(now()->toDateString()),
        relationshipTypes: @js($this->dictionaries['DOCUMENT_RELATIONSHIP_TYPE'] ?? []),

        get rows() {
            const dictionaries = this.$wire.dictionaries;
            return Object.entries(this.$wire.form.person.confidantPersons ?? {}).map(([index, relationship]) => {
                const person = relationship.person;
                const name = person.names?.[0];
                const until = relationship.activeTo?.slice(0, 10) ?? '';
                return {
                    index, key: relationship.uuid || index, uuid: relationship.uuid,
                    personId: person.uuid, name: person.name || [name?.lastName, name?.firstName, name?.secondName].filter(Boolean).join(' '),
                    gender: ({ MALE: @js(__('patients.male')), FEMALE: @js(__('patients.female')) })[person.gender],
                    taxId: person.noTaxId ? @js(__('forms.no_tax_id')) : person.taxId, unzr: person.unzr,
                    documents: person.documents ?? [], phones: person.phones ?? [],
                    proofDocuments: relationship.documentsRelationship ?? [],
                    until: until.includes('.') ? until.split('.').reverse().join('-') : until,
                    active: relationship.isActive, verified: relationship.verificationStatus === 'VERIFIED',
                    status: dictionaries.PERSONS_RELATIONSHIP_VERIFICATION_STATUSES?.[relationship.verificationStatus] ?? relationship.verificationStatus,
                    reason: dictionaries.PERSONS_RELATIONSHIP_VERIFICATION_REASONS?.[relationship.verificationReason] ?? relationship.verificationReason,
                    comment: relationship.verificationComment,
                };
            });
        },

        get filteredRows() {
            return this.rows.filter(row => !this.filter || Boolean(row.until && row.until < this.today) === (this.filter === 'expired'));
        },

        get selectedRow() {
            return this.rows.find(row => row.key === this.selectedKey);
        }
    }"
>
    <legend @class(['legend' => !($embedded ?? false), 'sr-only' => $embedded ?? false])>
        {{ __('patients.confidant_persons') }}
    </legend>

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <h3 class="text-base font-semibold text-gray-900 dark:text-white">
            {{ __('patients.confidant_persons') }}
        </h3>
        <button type="button" class="button-sync" wire:click.prevent="syncConfidantPersons">
            @icon('refresh', 'mr-2 size-4')
            {{ __('patients.sync_legal_representatives') }}
        </button>
    </div>

    <div class="form-group group mb-8 w-full max-w-sm">
        <select id="representativeTerm" class="input-select peer" x-model="filter">
            <option value="">{{ __('patients.representative_preview.all_terms') }}</option>
            <option value="current">{{ __('patients.representative_preview.current') }}</option>
            <option value="expired">{{ __('patients.representative_preview.expired') }}</option>
        </select>
        <label for="representativeTerm" class="label">
            {{ __('patients.representative_preview.term') }}
        </label>
    </div>

    <x-tables.index
        :fieldset="true"
        class="rounded-lg border border-gray-200 shadow-sm dark:border-gray-700"
        tableClass="min-w-[58rem] table-auto! [&_td]:px-2! [&_th]:px-2! [&_td]:align-middle!"
        :columns="[
            ['label' => __('forms.personal_data')],
            ['label' => __('patients.representative_preview.identity')],
            ['label' => __('forms.phone')],
            ['label' => __('patients.relationship_active_to')],
            ['label' => __('patients.relationship_confirmation_document')],
            ['label' => __('patients.representative_preview.verification')],
            ['label' => __('patients.representative_preview.details')],
            ['label' => __('patients.representative_preview.state')],
            ['label' => __('forms.action'), 'class' => 'text-center'],
        ]"
    >
        <template x-for="row in filteredRows" :key="row.key">
            <tr>
                <td>
                    <strong class="text-gray-900 dark:text-white" x-text="row.name"></strong>
                    <div class="text-xs" x-text="row.gender"></div>
                    <div class="text-xs">{{ __('forms.rnokpp') }}: <span x-text="row.taxId || '—'"></span></div>
                    <div class="text-xs">{{ __('patients.unzr') }}: <span x-text="row.unzr || '—'"></span></div>
                    <div class="mt-2 break-all text-xs">{{ __('forms.ehealth_id') }}: <span x-text="row.personId || '—'"></span></div>
                </td>
                <td>
                    <template x-for="(doc, index) in row.documents" :key="index">
                        <div>
                            <span x-text="$wire.dictionaries.DOCUMENT_TYPE?.[doc.type] ?? doc.type"></span>
                            <div x-text="doc.number"></div>
                        </div>
                    </template>
                    <span x-show="!row.documents.length">—</span>
                </td>
                <td>
                    <template x-for="(phone, index) in row.phones" :key="index">
                        <div>
                            <span x-text="$wire.dictionaries.PHONE_TYPE?.[phone.type] ?? phone.type"></span>
                            <div x-text="phone.number"></div>
                        </div>
                    </template>
                    <span x-show="!row.phones.length">—</span>
                </td>
                <td class="whitespace-nowrap!" x-text="row.until.split('-').reverse().join('.') || '—'"></td>
                <td>
                    <template x-for="(doc, index) in row.proofDocuments" :key="index">
                        <div class="mb-1">
                            <div x-text="relationshipTypes[doc.type] || doc.type"></div>
                            <div x-text="doc.number"></div>
                            <div class="text-xs" x-text="$wire.dictionaries.DOCUMENT_RELATIONSHIP_RECORD_TYPE?.[doc.recordType] ?? doc.recordType"></div>
                        </div>
                    </template>
                    <span x-show="!row.proofDocuments.length">—</span>
                </td>
                <td>
                    <span :class="row.verified ? 'badge-green' : 'badge-gray'" x-text="row.status || '—'"></span>
                </td>
                <td>
                    <div x-text="row.reason || '—'"></div>
                    <div class="mt-1" x-text="row.comment"></div>
                </td>
                <td>
                    <span :class="row.active ? 'badge-green' : 'badge-gray'" x-text="row.active ? @js(__('patients.active_status')) : @js(__('patients.inactive_status'))"></span>
                </td>
                <td class="index-table-td-actions">
                    <x-patient.record-actions anchor="$refs.button">
                        <button type="button" class="dropdown-item" @click="close(); selectedKey = row.key; drawerOpen = true">
                            @icon('eye', 'size-4 shrink-0')
                            {{ __('forms.view') }}
                        </button>
                        @can('create', ConfidantPerson::class)
                            <button x-show="row.active && row.uuid" type="button" class="dropdown-item" @click="close(); $dispatch('open-relationship-documents', { uuid: row.uuid })">
                                @icon('edit2', 'size-4 shrink-0')
                                {{ __('patients.representative_preview.update') }}
                            </button>
                            <button x-show="row.active && row.uuid" type="button" class="dropdown-item dropdown-delete border-t border-gray-200 text-red-600! dark:border-gray-600 dark:text-red-400!" @click="
                                    close();
                                    $wire.selectedConfidantPersonId = row.personId;
                                    selectedConfidantIndex = row.index;
                                    showDeactivateConfidantPersonDrawer = true;
                                ">
                                @icon('delete', 'size-4 shrink-0')
                                {{ __('forms.deactivate') }}
                            </button>
                        @endcan
                    </x-patient.record-actions>
                </td>
            </tr>
        </template>
        <tr x-show="!filteredRows.length" x-cloak>
            <td colspan="9" class="py-4 text-center">
                {{ __('patients.no_confidant_persons') }}
            </td>
        </tr>
    </x-tables.index>

    @can('create', ConfidantPerson::class)
        @if (!($embedded ?? false) || !$this->hasLegalCapacityDocument())
            <button
                type="button"
                class="item-add mt-6"
                @click="
                    resetForm();
                    resetSearchFilters();
                    confidantPerson.documentsRelationship = [];
                    showConfidantPersonDrawer = true;
                "
            >
                {{ __('patients.add_confidant_person') }}
            </button>
        @endif
    @endcan

    @include('livewire.person.parts.drawers.representative-preview')
</fieldset>
