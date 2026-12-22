@use(App\Enums\Person\Gender)
@use(App\Enums\Person\VerificationStatus)
@use(App\Models\Relations\ConfidantPerson)

@php
    $confidantPersons = $form->person['confidantPersons'];
    $activeCount = count(array_filter(array_column($confidantPersons, 'isActive')));
@endphp

<fieldset
    @class(['min-w-0', 'fieldset' => !($embedded ?? false)])
    x-data="{ filter: '', drawerOpen: false, selectedKey: null }"
>
    <legend @class(['legend' => !($embedded ?? false), 'sr-only' => $embedded ?? false])>
        {{ __('patients.confidant_persons') }}
    </legend>

    <div class="mb-5 flex justify-end">
        <x-buttons.sync variant="link" wire:click.prevent="syncConfidantPersons">
            {{ __('patients.sync_legal_representatives') }}
        </x-buttons.sync>
    </div>

    <div class="form-group group mb-8 w-full max-w-sm">
        <select id="representativeTerm" class="input-select peer" x-model="filter">
            <option value="">{{ __('patients.representative_preview.all_terms') }}</option>
            <option value="current">{{ __('patients.representative_preview.current') }}</option>
            <option value="expired">{{ __('patients.representative_preview.expired') }}</option>
        </select>
        <label for="representativeTerm" class="label"> {{ __('patients.representative_preview.term') }} </label>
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
        @foreach ($confidantPersons as $key => $relationship)
            @php
                $confidant = $relationship['person'];
            @endphp
            <tr
                wire:key="confidant-person-{{ $key }}"
                data-term="{{ $relationship['isActive'] ? 'current' : 'expired' }}"
                x-show="! filter || filter === $el.dataset.term"
            >
                <td>
                    <strong class="text-gray-900 dark:text-white">{{ $confidant['name'] }}</strong>
                    @if ($confidant['gender'])
                        <div class="text-xs">{{ Gender::from($confidant['gender'])->label() }}</div>
                    @endif
                    <div class="text-xs">
                        {{ __('forms.rnokpp') }}: {{ $confidant['noTaxId'] ? __('forms.no_tax_id') : ($confidant['taxId'] ?? '—') }}
                    </div>
                    <div class="text-xs">{{ __('patients.unzr') }}: {{ $confidant['unzr'] ?? '—' }}</div>
                    <div class="mt-2 text-xs break-all">
                        {{ __('forms.ehealth_id') }}: {{ $confidant['uuid'] ?? '—' }}
                    </div>
                </td>
                <td>
                    @forelse ($confidant['documents'] as $document)
                        <div>
                            <span>{{ $dictionaries['DOCUMENT_TYPE'][$document['type']] }}</span>
                            <div>{{ $document['number'] }}</div>
                        </div>
                    @empty
                        —
                    @endforelse
                </td>
                <td>
                    @forelse ($confidant['phones'] as $phone)
                        <div>
                            <span>{{ $dictionaries['PHONE_TYPE'][$phone['type']] }}</span>
                            <div>{{ $phone['number'] }}</div>
                        </div>
                    @empty
                        —
                    @endforelse
                </td>
                <td class="whitespace-nowrap!">{{ $relationship['activeTo'] ?? '—' }}</td>
                <td>
                    @forelse ($relationship['documentsRelationship'] as $document)
                        <div class="mb-1">
                            <div>{{ $dictionaries['DOCUMENT_RELATIONSHIP_TYPE'][$document['type']] }}</div>
                            <div>{{ $document['number'] }}</div>
                            @if ($document['recordType'])
                                <div class="text-xs">
                                    {{ $dictionaries['DOCUMENT_RELATIONSHIP_RECORD_TYPE'][$document['recordType']] }}
                                </div>
                            @endif
                        </div>
                    @empty
                        —
                    @endforelse
                </td>
                <td>
                    <span class="{{ $relationship['verificationStatus'] === VerificationStatus::VERIFIED->value ? 'badge-green' : 'badge-dark' }}">
                        {{ $relationship['verificationStatus'] ? $dictionaries['PERSONS_RELATIONSHIP_VERIFICATION_STATUSES'][$relationship['verificationStatus']] : '—' }}
                    </span>
                </td>
                <td>
                    <div>
                        {{ $relationship['verificationReason'] ? $dictionaries['PERSONS_RELATIONSHIP_VERIFICATION_REASONS'][$relationship['verificationReason']] : '—' }}
                    </div>
                    <div class="mt-1">{{ $relationship['verificationComment'] }}</div>
                </td>
                <td>
                    @if ($relationship['isActive'])
                        <span class="badge-green">{{ __('patients.active_status') }}</span>
                    @else
                        <span class="badge-red">{{ __('patients.inactive_status') }}</span>
                    @endif
                </td>
                <td class="index-table-td-actions">
                    <x-patient.record-actions>
                        <button
                            type="button"
                            class="dropdown-item"
                            data-key="{{ $key }}"
                            @click="
                                close();
                                selectedKey = $el.dataset.key;
                                drawerOpen = true;
                            "
                        >
                            @icon('eye', 'size-4 shrink-0')
                            {{ __('forms.view') }}
                        </button>
                        @if ($relationship['isActive'] && $relationship['uuid'])
                            @can('create', ConfidantPerson::class)
                                <button
                                    type="button"
                                    class="dropdown-item"
                                    data-uuid="{{ $relationship['uuid'] }}"
                                    @click="
                                        close();
                                        $dispatch('open-relationship-documents', { uuid: $el.dataset.uuid });
                                    "
                                >
                                    @icon('edit2', 'size-4 shrink-0')
                                    {{ __('patients.representative_preview.update') }}
                                </button>
                                <button
                                    type="button"
                                    class="dropdown-item dropdown-delete border-t border-gray-200 text-red-600! dark:border-gray-600 dark:text-red-400!"
                                    data-index="{{ $key }}"
                                    @click="
                                        close();
                                        selectedConfidantIndex = $el.dataset.index;
                                        confidantPerson = { documentsRelationship: [] };
                                        showDeactivateConfidantPersonDrawer = true;
                                    "
                                >
                                    @icon('delete', 'size-4 shrink-0')
                                    {{ __('forms.deactivate') }}
                                </button>
                            @endcan
                        @endif
                    </x-patient.record-actions>
                </td>
            </tr>
        @endforeach
        {{-- Keyed by the counts, so that a changed list renders the row anew and its visibility is checked again --}}
        <tr
            wire:key="confidant-persons-empty-{{ count($confidantPersons) }}-{{ $activeCount }}"
            data-all="{{ count($confidantPersons) }}"
            data-current="{{ $activeCount }}"
            data-expired="{{ count($confidantPersons) - $activeCount }}"
            x-show="$el.dataset[filter || 'all'] === '0'"
            x-cloak
        >
            <td colspan="9" class="py-4 text-center">{{ __('patients.no_confidant_persons') }}</td>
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
                    confidantPerson = { documentsRelationship: [] };
                    $wire.set('invalidPersonId', null, false);
                    showConfidantPersonDrawer = true;
                "
            >
                {{ __('patients.add_confidant_person') }}
            </button>
        @endif
    @endcan

    @include('livewire.person.parts.drawers.representative-preview')

    @if (!($embedded ?? false))
        @can('viewRequests', ConfidantPerson::class)
            @include('livewire.person.parts.relationship-requests')
        @endcan
    @endif
</fieldset>
