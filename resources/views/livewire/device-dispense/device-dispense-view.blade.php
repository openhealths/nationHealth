@use(App\Models\MedicalEvents\Sql\Encounter)

@php
    [$dispenseDate, $dispenseTime] = array_pad(explode(' ', (string) $deviceDispense->whenHandedOver, 2), 2, '-');
    $insertedAt = $deviceDispense->ehealthInsertedAt ?? $deviceDispense->createdAt?->format('d.m.Y H:i');
    [$insertedDate, $insertedTime] = array_pad(explode(' ', (string) $insertedAt, 2), 2, '-');
    $updatedAt = $deviceDispense->ehealthUpdatedAt ?? $deviceDispense->updatedAt?->format('d.m.Y H:i');
    [$updatedDate, $updatedTime] = array_pad(explode(' ', (string) $updatedAt, 2), 2, '-');

    $dispenseDate = $dispenseDate ?: '-';
    $insertedDate = $insertedDate ?: '-';
    $updatedDate = $updatedDate ?: '-';

    $supportingTypes = [
        'episode' => __('episodes.label'),
        'episode_of_care' => __('episodes.label'),
        'encounter' => __('encounters.label'),
        'procedure' => __('procedures.label'),
        'diagnostic_report' => __('diagnostic-reports.label'),
        'condition' => __('conditions.label'),
        'observation' => __('observations.label'),
    ];
@endphp

<div>
    <section class="section-form p-6">
        <x-header-navigation class="breadcrumb-form" title="{{ __('device-dispenses.medical_device') }}">
            <x-slot name="titleMarker">
                <x-ehealth-marker scope="mixed" />
            </x-slot>
            <x-slot name="title">{{ __('device-dispenses.medical_device') }}</x-slot>

            <x-slot name="actions">
                <x-buttons.sync wire:click.prevent="sync" wire:loading.attr="disabled" wire:target="sync" />
            </x-slot>
        </x-header-navigation>

        <div class="form shift-content">
            @if ($encounter !== null)
                <livewire:components.submission-status
                    :key="'submission-status-' . $encounter->id"
                    :recordType="Encounter::class"
                    :recordId="$encounter->id"
                    :recordStatusLabel="'-'"
                />
            @endif

            <fieldset disabled @class(['mt-8' => $encounter !== null])>
                <div class="relative">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.general_information') }}</legend>

                        <div class="form-row-2">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseStatus"
                                    class="input peer"
                                    value="{{ $deviceDispense->status?->label() ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseStatus" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('forms.status.label') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseStatusReason"
                                    class="input peer"
                                    value="{{ $deviceDispense->statusReason?->text ?: ($deviceDispense->statusReason?->coding->first()?->code ?? '-') }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseStatusReason" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('device-dispenses.status_reason') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 mt-6">
                            <div class="form-group group relative flex justify-between">
                                <div class="flex-1">
                                    <x-forms.date
                                        id="deviceDispenseWhenHandedOverDate"
                                        class="rounded-r-none border-r-0"
                                        :value="$dispenseDate"
                                        disabled
                                    >
                                        <x-slot:label>
                                            <span title="{{ __('ehealth-marking.label') }}">
                                                {{ __('device-dispenses.date_and_time') }}
                                            </span>
                                        </x-slot:label>
                                    </x-forms.date>
                                </div>

                                <div class="-ml-px w-32">
                                    <x-forms.time
                                        id="deviceDispenseWhenHandedOverTime"
                                        class="rounded-l-none"
                                        :value="$dispenseTime"
                                        :aria-label="__('forms.time')"
                                        disabled
                                    />
                                </div>
                            </div>

                            <div class="form-group group relative flex justify-between">
                                <div class="flex-1">
                                    <x-forms.date
                                        id="deviceDispenseInsertedAtDate"
                                        class="rounded-r-none border-r-0"
                                        :value="$insertedDate"
                                        disabled
                                    >
                                        <x-slot:label>
                                            <span title="{{ ((bool) $deviceDispense->ehealthInsertedAt) ? __('ehealth-marking.label') : '' }}">
                                                {{ __('device-dispenses.created_date_time') }}
                                            </span>
                                        </x-slot:label>
                                    </x-forms.date>
                                </div>

                                <div class="-ml-px w-32">
                                    <x-forms.time
                                        id="deviceDispenseInsertedAtTime"
                                        class="rounded-l-none"
                                        :value="$insertedTime"
                                        :aria-label="__('forms.time')"
                                        disabled
                                    />
                                </div>
                            </div>
                        </div>

                        <div class="form-row-2 mt-6">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseProgram"
                                    class="input peer"
                                    value="{{ $programName ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseProgram" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('device-dispenses.program') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseBasedOn"
                                    class="input peer"
                                    value="{{ $deviceRequestNumber ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseBasedOn" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('device-dispenses.prescription_erequest') }}
                                </label>
                            </div>
                        </div>
                    </fieldset>
                </div>

                <div class="relative mt-10">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.medical_device') }}</legend>

                        @forelse ($deviceDispense->details as $detail)
                            <div
                                wire:key="device-dispense-detail-{{ $detail->id }}"
                                @class(['mt-6 border-t border-gray-200 pt-6 dark:border-gray-700' => !$loop->first])
                            >
                                <div class="form-row-2">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            id="deviceDispenseMedicalDevice-{{ $detail->id }}"
                                            class="input peer"
                                            value="{{ $deviceNames->get($detail->id) ?? '-' }}"
                                            placeholder=" "
                                            disabled
                                        />

                                        <label for="deviceDispenseMedicalDevice-{{ $detail->id }}" class="label">
                                            {{ __('device-dispenses.device_type_or_model') }}
                                        </label>
                                    </div>

                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            id="deviceDispenseQuantity-{{ $detail->id }}"
                                            class="input peer"
                                            value="{{ $detail->quantity?->value === null ? '-' : trim($detail->quantity->value . ' ' . ($deviceUnits[$detail->quantity?->code] ?? $detail->quantity?->unit ?? $detail->quantity?->code ?? '')) }}"
                                            placeholder=" "
                                            disabled
                                        />

                                        <label for="deviceDispenseQuantity-{{ $detail->id }}" class="label">
                                            {{ __('device-dispenses.quantity') }}
                                        </label>
                                    </div>
                                </div>

                                @if ($detail->programDevice?->value || $detail->programDevice?->displayValue)
                                    <div class="form-row-1 mt-6">
                                        <div class="form-group group">
                                            <input
                                                type="text"
                                                id="deviceDispenseProgramDevice-{{ $detail->id }}"
                                                class="input peer"
                                                value="{{ $detail->programDevice?->displayValue ?: ($detail->programDevice?->value ?? '-') }}"
                                                placeholder=" "
                                                disabled
                                            />

                                            <label for="deviceDispenseProgramDevice-{{ $detail->id }}" class="label">
                                                {{ __('device-dispenses.program_device') }}
                                            </label>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @empty
                            <p class="default-p">-</p>
                        @endforelse
                    </fieldset>
                </div>

                <div class="relative mt-10">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.issuer_information') }}</legend>

                        <div class="form-row-2">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseLegalEntity"
                                    class="input peer"
                                    value="{{ $legalEntityName ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseLegalEntity" class="label">
                                    {{ __('device-dispenses.issuer_legal_entity') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseLocation"
                                    class="input peer"
                                    value="{{ $locationName ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseLocation" class="label">
                                    {{ __('device-dispenses.issuer_location') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 mt-6">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispensePerformer"
                                    class="input peer"
                                    value="{{ $performerName ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispensePerformer" class="label">
                                    {{ __('device-dispenses.employee') }}
                                </label>
                            </div>

                            @if ($deviceDispense->externalPerformer !== null)
                                <div class="form-group group">
                                    <input
                                        type="text"
                                        id="deviceDispenseExternalPerformer"
                                        class="input peer"
                                        value="{{ $deviceDispense->externalPerformer }}"
                                        placeholder=" "
                                        disabled
                                    />

                                    <label for="deviceDispenseExternalPerformer" class="label">
                                        {{ __('device-dispenses.external_performer') }}
                                    </label>
                                </div>
                            @endif
                        </div>
                    </fieldset>
                </div>

                {{--
                <div class="relative mt-10">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.payment') }}</legend>

                        @foreach ($deviceDispense->details as $detail)
                            <div
                                wire:key="device-dispense-payment-{{ $detail->id }}"
                                @class(['mt-6 border-t border-gray-200 pt-6 dark:border-gray-700' => !$loop->first])
                            >
                                @if ($deviceDispense->details->count() > 1)
                                    <p class="default-p mb-6 font-medium">
                                        {{ $deviceNames->get($detail->id) ?? '-' }}
                                    </p>
                                @endif

                                <div class="form-row-2">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            id="deviceDispenseSellPrice-{{ $detail->id }}"
                                            class="input peer"
                                            value="{{ $detail->sellPrice ?? '-' }}"
                                            placeholder=" "
                                            disabled
                                        />

                                        <label for="deviceDispenseSellPrice-{{ $detail->id }}" class="label">
                                            {{ __('device-dispenses.sell_price') }}
                                        </label>
                                    </div>

                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            id="deviceDispenseReimbursementAmount-{{ $detail->id }}"
                                            class="input peer"
                                            value="{{ $detail->reimbursementAmount ?? '-' }}"
                                            placeholder=" "
                                            disabled
                                        />

                                        <label for="deviceDispenseReimbursementAmount-{{ $detail->id }}" class="label">
                                            {{ __('device-dispenses.reimbursement_amount') }}
                                        </label>
                                    </div>
                                </div>

                                <div class="form-row-2 mt-6">
                                    <div class="form-group group">
                                        <input
                                            type="text"
                                            id="deviceDispenseDiscountAmount-{{ $detail->id }}"
                                            class="input peer"
                                            value="{{ $detail->discountAmount ?? '-' }}"
                                            placeholder=" "
                                            disabled
                                        />

                                        <label for="deviceDispenseDiscountAmount-{{ $detail->id }}" class="label">
                                            {{ __('device-dispenses.discount_amount') }}
                                        </label>
                                    </div>
                                </div>
                            </div>
                        @endforeach

                        <div class="form-row-2 mt-6">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispensePaymentAmount"
                                    class="input peer"
                                    value="{{ $deviceDispense->paymentAmount ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispensePaymentAmount" class="label">
                                    {{ __('device-dispenses.payment_amount') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispensePaymentId"
                                    class="input peer"
                                    value="{{ $deviceDispense->paymentId ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispensePaymentId" class="label">
                                    {{ __('device-dispenses.payment_id') }}
                                </label>
                            </div>
                        </div>
                    </fieldset>
                </div>
                --}}

                <div class="relative mt-10">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.supporting_info') }}</legend>

                        @forelse (array_chunk($supportingInfo, 2) as $supportingRow)
                            <div @class(['form-row-2', 'mt-6' => !$loop->first])>
                                @foreach ($supportingRow as $supporting)
                                    <div
                                        class="form-group group"
                                        wire:key="device-dispense-supporting-{{ $supporting['uuid'] }}-{{ $loop->parent->index }}-{{ $loop->index }}"
                                    >
                                        <input
                                            type="text"
                                            id="deviceDispenseSupporting-{{ $loop->parent->index }}-{{ $loop->index }}"
                                            class="input peer"
                                            value="{{ implode(' - ', array_filter([$supporting['recordDate'], $supporting['name']])) ?: '-' }}"
                                            placeholder=" "
                                            disabled
                                        />

                                        <label
                                            for="deviceDispenseSupporting-{{ $loop->parent->index }}-{{ $loop->index }}"
                                            class="label"
                                        >
                                            {{ $supportingTypes[$supporting['type'] ?? ''] ?? '-' }}
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                        @empty
                            <p class="default-p">-</p>
                        @endforelse
                    </fieldset>
                </div>

                <div class="relative mt-10">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.additional') }}</legend>

                        <div class="form-row-1">
                            <div>
                                <label for="deviceDispenseNote" class="label-modal mb-2 block">
                                    {{ __('device-dispenses.note') }}
                                </label>

                                <textarea
                                    id="deviceDispenseNote"
                                    class="textarea min-h-10 resize-none field-sizing-content"
                                    rows="1"
                                    disabled
                                >{{ $deviceDispense->note ?? '-' }}</textarea>
                            </div>
                        </div>

                        <div class="form-row-2 mt-6">
                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseEncounter"
                                    class="input peer"
                                    value="{{ $encounterName ?? ($deviceDispense->encounter?->displayValue ?: ($deviceDispense->encounter?->value ?? '-')) }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseEncounter" class="label">
                                    {{ __('encounters.label') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseProcedure"
                                    class="input peer"
                                    value="{{ $procedureName ?? '-' }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseProcedure" class="label">
                                    {{ __('procedures.label') }}
                                </label>
                            </div>
                        </div>

                        {{--
                        <div class="form-row-2 mt-6">
                            <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                                <h2 class="default-p font-bold">{{ __('medical-events.information_source') }}</h2>

                                <div class="flex items-center">
                                    <input
                                        id="deviceDispenseSourcePerformer"
                                        type="radio"
                                        name="deviceDispensePrimarySource"
                                        class="default-radio"
                                        @checked($deviceDispense->primarySource === true)
                                        disabled
                                    />

                                    <label
                                        for="deviceDispenseSourcePerformer"
                                        class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300"
                                    >
                                        {{ __('medical-events.performer') }}
                                    </label>
                                </div>

                                <div class="flex items-center">
                                    <input
                                        id="deviceDispenseSourceOther"
                                        type="radio"
                                        name="deviceDispensePrimarySource"
                                        class="default-radio"
                                        @checked($deviceDispense->primarySource === false)
                                        disabled
                                    />

                                    <label
                                        for="deviceDispenseSourceOther"
                                        class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300"
                                    >
                                        {{ __('medical-events.other_source') }}
                                    </label>
                                </div>
                            </div>

                            @if ($deviceDispense->primarySource === false)
                                <div class="form-group group">
                                    <input
                                        type="text"
                                        id="deviceDispenseReportOrigin"
                                        class="input peer"
                                        value="{{ $reportOriginName ?? '-' }}"
                                        placeholder=" "
                                        disabled
                                    />

                                    <label for="deviceDispenseReportOrigin" class="label">
                                        {{ __('device-dispenses.source_reference') }}
                                    </label>
                                </div>
                            @endif
                        </div>

                        @if ($deviceDispense->externalProvider !== null)
                            <div class="relative mt-6">
                                <fieldset class="fieldset">
                                    <legend class="legend">{{ __('device-dispenses.external_provider') }}</legend>

                                    <div class="form-row-2">
                                        <div class="form-group group">
                                            <input
                                                type="text"
                                                id="deviceDispenseExternalProviderName"
                                                class="input peer"
                                                value="{{ $deviceDispense->externalProvider['provider_legal_entity_name'] ?? '-' }}"
                                                placeholder=" "
                                                disabled
                                            />

                                            <label for="deviceDispenseExternalProviderName" class="label">
                                                {{ __('device-dispenses.provider_legal_entity_name') }}
                                            </label>
                                        </div>

                                        <div class="form-group group">
                                            <input
                                                type="text"
                                                id="deviceDispenseExternalProviderEdrpou"
                                                class="input peer"
                                                value="{{ $deviceDispense->externalProvider['provider_legal_entity_edrpou'] ?? '-' }}"
                                                placeholder=" "
                                                disabled
                                            />

                                            <label for="deviceDispenseExternalProviderEdrpou" class="label">
                                                {{ __('device-dispenses.provider_legal_entity_edrpou') }}
                                            </label>
                                        </div>
                                    </div>
                                </fieldset>
                            </div>
                        @endif
                        --}}

                        @if ($deviceDispense->explanatoryLetter)
                            <div class="form-row-1 mt-6">
                                <div class="form-group group">
                                    <input
                                        type="text"
                                        id="deviceDispenseExplanatoryLetter"
                                        class="input peer"
                                        value="{{ $deviceDispense->explanatoryLetter }}"
                                        placeholder=" "
                                        disabled
                                    />

                                    <label for="deviceDispenseExplanatoryLetter" class="label">
                                        {{ __('device-dispenses.explanatory_letter') }}
                                    </label>
                                </div>
                            </div>
                        @endif
                    </fieldset>
                </div>

                <div class="relative mt-10">
                    <fieldset class="fieldset">
                        <legend class="legend">{{ __('device-dispenses.audit_information') }}</legend>

                        <div class="form-row-2">
                            <div class="form-group group relative flex justify-between">
                                <div class="flex-1">
                                    <x-forms.date
                                        id="deviceDispenseAuditInsertedDate"
                                        class="rounded-r-none border-r-0"
                                        :value="$insertedDate"
                                        disabled
                                    >
                                        <x-slot:label>
                                            <span title="{{ ((bool) $deviceDispense->ehealthInsertedAt) ? __('ehealth-marking.label') : '' }}">
                                                {{ __('forms.created_at') }}
                                            </span>
                                        </x-slot:label>
                                    </x-forms.date>
                                </div>

                                <div class="-ml-px w-32">
                                    <x-forms.time
                                        id="deviceDispenseAuditInsertedTime"
                                        class="rounded-l-none"
                                        :value="$insertedTime"
                                        :aria-label="__('forms.time')"
                                        disabled
                                    />
                                </div>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseInsertedBy"
                                    class="input peer"
                                    value="{{ $deviceDispense->insertedByUser?->party?->fullName ?: ($deviceDispense->ehealthInsertedBy ?? '-') }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseInsertedBy" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('forms.created_by') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 mt-6">
                            <div class="form-group group relative flex justify-between">
                                <div class="flex-1">
                                    <x-forms.date
                                        id="deviceDispenseAuditUpdatedDate"
                                        class="rounded-r-none border-r-0"
                                        :value="$updatedDate"
                                        disabled
                                    >
                                        <x-slot:label>
                                            <span title="{{ ((bool) $deviceDispense->ehealthUpdatedAt) ? __('ehealth-marking.label') : '' }}">
                                                {{ __('forms.updated_at') }}
                                            </span>
                                        </x-slot:label>
                                    </x-forms.date>
                                </div>

                                <div class="-ml-px w-32">
                                    <x-forms.time
                                        id="deviceDispenseAuditUpdatedTime"
                                        class="rounded-l-none"
                                        :value="$updatedTime"
                                        :aria-label="__('forms.time')"
                                        disabled
                                    />
                                </div>
                            </div>

                            <div class="form-group group">
                                <input
                                    type="text"
                                    id="deviceDispenseUpdatedBy"
                                    class="input peer"
                                    value="{{ $deviceDispense->updatedByUser?->party?->fullName ?: ($deviceDispense->ehealthUpdatedBy ?? '-') }}"
                                    placeholder=" "
                                    disabled
                                />

                                <label for="deviceDispenseUpdatedBy" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('forms.updated_by') }}
                                </label>
                            </div>
                        </div>
                    </fieldset>
                </div>
            </fieldset>

            <div class="mt-8">
                <a
                    href="{{ $personId ? route('persons.device-dispenses', [legalEntity(), 'person' => $personId]) : route('prepersons.device-dispenses', [legalEntity(), 'preperson' => $prepersonId]) }}"
                    class="button-minor px-6 py-2"
                >{{ __('forms.back') }}</a>
            </div>
        </div>
    </section>

    <livewire:components.x-message :key="(string) str()->uuid()" />
</div>
