@use(Carbon\CarbonImmutable)

<x-dialog-drawer x-model="drawerOpen" maxWidth="4/5" topClass="top-[57px]" overlayWidth="100%" zIndex="44">
    <x-slot name="title">
        <x-ehealth-marker />
        {{ __('patients.patient_legal_representative') }}
    </x-slot>

    <div class="max-w-280">
        @foreach ($confidantPersons as $key => $relationship)
            @php
                $confidant = $relationship['person'];
            @endphp
            <div data-key="{{ $key }}" x-show="selectedKey === $el.dataset.key">
                <fieldset class="fieldset">
                    <legend class="legend">{{ $confidant['name'] }}</legend>
                    <dl class="grid gap-5 sm:grid-cols-3">
                        <div>
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('forms.ehealth_id') }}</dt>
                            <dd>{{ $confidant['uuid'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('forms.rnokpp') }}</dt>
                            <dd>{{ $confidant['noTaxId'] ? __('forms.no_tax_id') : ($confidant['taxId'] ?? '—') }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('patients.unzr') }}</dt>
                            <dd>{{ $confidant['unzr'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('forms.phone') }}</dt>
                            <dd>
                                @forelse ($confidant['phones'] as $phone)
                                    <div>{{ $phone['number'] }}</div>
                                @empty
                                    —
                                @endforelse
                            </dd>
                        </div>
                        <div>
                            <dt class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('patients.representative_preview.identity') }}
                            </dt>
                            <dd>
                                @forelse ($confidant['documents'] as $document)
                                    <div>
                                        {{ $dictionaries['DOCUMENT_TYPE'][$document['type']] }} {{ $document['number'] }}
                                    </div>
                                @empty
                                    —
                                @endforelse
                            </dd>
                        </div>
                    </dl>
                </fieldset>
                <fieldset class="fieldset">
                    <legend class="legend">{{ __('patients.relationship_confirmation_document') }}</legend>
                    @foreach ($relationship['documentsRelationship'] as $document)
                        <div class="mb-3">
                            <p>
                                {{ $dictionaries['DOCUMENT_RELATIONSHIP_TYPE'][$document['type']] }} {{ $document['number'] }}
                            </p>
                            <p>{{ __('forms.issued_by') }}: {{ $document['issuedBy'] ?? '—' }}</p>
                            <p>
                                {{ __('forms.valid_until') }}: {{ isset($document['expirationDate']) ? CarbonImmutable::parse($document['expirationDate'])->format('d.m.Y') : '—' }}
                            </p>
                        </div>
                    @endforeach
                </fieldset>
            </div>
        @endforeach
        <button type="button" class="button-minor" @click="drawerOpen = false">{{ __('forms.back') }}</button>
    </div>
</x-dialog-drawer>
