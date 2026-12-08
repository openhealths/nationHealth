@use(App\Models\Relations\ConfidantPerson)
@use(App\Enums\Person\Gender)
@use(Carbon\Carbon)

<div class="mb-4 flex flex-wrap items-center justify-between gap-4">
    <h3 class="text-base font-semibold text-gray-900 dark:text-white">
        {{ __('patients.confidant_persons') }}
    </h3>
    <div class="form-group group ml-auto w-48">
        <select
            id="filterIsExpired"
            x-model.boolean="isExpired"
            class="input-select peer w-full"
        >
            <option value="">{{ __('forms.all') }}</option>
            <option value="false">{{ __('patients.active_status') }}</option>
            <option value="true">{{ __('patients.inactive_status') }}</option>
        </select>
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
                            @if ($relationship['isActive'] && !empty($relationship['uuid']))
                                @can('create', ConfidantPerson::class)
                                    <x-patient.record-actions anchor="$refs.button">
                                        @if (app()->isLocal())
                                            <button
                                                type="button"
                                                class="dropdown-item"
                                                @click="close(); $dispatch('open-relationship-documents', { uuid: @js($relationship['uuid']) })"
                                            >
                                                @icon('edit2', 'size-4 shrink-0')
                                                {{ __('patients.representative_preview.update') }}
                                            </button>
                                        @endif
                                        <button
                                            type="button"
                                            class="dropdown-item dropdown-delete"
                                            @click.prevent="
                                                $wire.selectedConfidantPersonId = @js($confidant['uuid'] ?? '');
                                                selectedConfidantIndex = @js((string) $key);
                                                showDeactivateConfidantPersonDrawer = true;
                                                close();
                                            "
                                        >
                                            @icon('close-circle', 'size-4 shrink-0')
                                            {{ __('patients.deactivate_relationship') }}
                                        </button>
                                    </x-patient.record-actions>
                                @endcan
                            @endif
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
