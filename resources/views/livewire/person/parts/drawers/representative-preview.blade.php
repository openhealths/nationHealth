<x-dialog-drawer x-model="drawerOpen" maxWidth="4/5" topClass="top-[57px]" overlayWidth="100%" zIndex="44">
    <x-slot name="title">
        {{ __('patients.patient_legal_representative') }}
    </x-slot>

    <div x-show="selectedRow" class="max-w-280">
        <fieldset class="fieldset">
            <legend class="legend" x-text="selectedRow?.name"></legend>
            <dl class="grid gap-5 sm:grid-cols-3">
                @foreach ([
                    'personId' => __('forms.ehealth_id'),
                    'taxId' => __('forms.rnokpp'),
                    'unzr' => __('patients.unzr'),
                ] as $field => $label)
                    <div>
                        <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                        <dd x-text="selectedRow?.{{ $field }} || '—'"></dd>
                    </div>
                @endforeach
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('forms.phone') }}</dt>
                    <dd x-text="selectedRow?.phones.map(phone => phone.number).join(', ') || '—'"></dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('patients.representative_preview.identity') }}</dt>
                    <dd x-text="selectedRow?.documents.map(doc => [($wire.dictionaries.DOCUMENT_TYPE?.[doc.type] ?? doc.type), doc.number].filter(Boolean).join(' ')).join(', ') || '—'"></dd>
                </div>
            </dl>
        </fieldset>
        <fieldset class="fieldset">
            <legend class="legend">
                {{ __('patients.relationship_confirmation_document') }}
            </legend>
            <template x-for="(doc, index) in (selectedRow?.proofDocuments ?? [])" :key="index">
                <div class="mb-3">
                    <p><span x-text="relationshipTypes[doc.type] || doc.type"></span> <span x-text="doc.number"></span></p>
                    <p>{{ __('forms.issued_by') }}: <span x-text="doc.issuedBy || '—'"></span></p>
                    <p>{{ __('forms.valid_until') }}: <span x-text="doc.expirationDate?.split('-').reverse().join('.') || '—'"></span></p>
                </div>
            </template>
        </fieldset>
        <button type="button" class="button-minor" @click="drawerOpen = false">
            {{ __('forms.back') }}
        </button>
    </div>

</x-dialog-drawer>
