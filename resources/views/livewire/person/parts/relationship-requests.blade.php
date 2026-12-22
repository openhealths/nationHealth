@use(App\Enums\Person\ConfidantPersonRelationshipRequestAction, 'RequestAction')
@use(App\Enums\Person\ConfidantPersonRelationshipRequestStatus, 'RequestStatus')
@use(App\Models\Relations\ConfidantPerson)

@php
    $operations = [
        RequestAction::INSERT->value => [
            'label' => __('patients.relationship_request.create'),
            'title' => __('patients.relationship_request.create_title'),
            'documents' => __('patients.confidant_person_documents_relationship'),
        ],
        RequestAction::DEACTIVATE->value => [
            'label' => __('patients.relationship_request.deactivate'),
            'title' => __('patients.relationship_request.deactivate_title'),
            'documents' => __('patients.relationship_request.deactivation_documents'),
            'hasRelationship' => true,
        ],
        RequestAction::UPDATE->value => [
            'label' => __('patients.relationship_request.update'),
            'title' => __('patients.relationship_request.update_title'),
            'documents' => __('patients.relationship_request.updated_documents'),
            'hasRelationship' => true,
            'showChanges' => true,
        ],
    ];
    $statusOptions = collect(RequestStatus::awaitingUser())
        ->mapWithKeys(static fn(RequestStatus $status) => [$status->value => $status->label()]);
    $statusCounts = array_count_values(array_map(static fn(array $row) => $row['status']->value, $confidantPersonRelationshipRequests));
    $statusCounts[''] = count($confidantPersonRelationshipRequests);
@endphp

<div
    @class(['mt-8 border-t border-gray-100 pt-6 dark:border-gray-700', 'px-6 pb-6' => $embedded ?? false])
    x-data="{
        status: '',
        requestOpen: false,
        current: {},
        operations: @js($operations),

        get operation() {
            return this.operations[this.current.action];
        },

        get selectedRelationship() {
            const match = Object.values(this.confidantPersons ?? {}).find((relationship) =>
                this.current.relationshipId
                    ? relationship.uuid === this.current.relationshipId
                    : this.current.personId && relationship.person?.uuid === this.current.personId
            );
            return match ?? { person: { uuid: this.current.personId } };
        },

        preview(summary) {
            const approved = this.$wire.approvedData;
            const details = approved?.id === summary.uuid ? approved : {};
            const relationship = details.confidant_person_relationship ?? {};
            const documents = relationship.documents_relationship ?? details.documents_relationship ?? [];
            this.current = {
                ...summary,
                action: summary.action ?? details.action,
                relationshipId: relationship.id,
                authenticationMethodId: details.authorize_with ?? relationship.authorize_with,
                personId: details.confidant_person_id,
                documents: documents.map((document) => ({
                    type: document.type,
                    number: document.number?.replace(/.(?=..)/g, '*'),
                    issuedBy: document.issued_by,
                    issuedAt: document.issued_at,
                    activeTo: document.active_to,
                    changed: document.changed,
                })),
            };
            this.requestOpen = true;
            this.$nextTick(() => this.$refs.requestContent.closest('.responsive-content').scrollTop = 0);
        }
    }"
>
    <div class="mb-5 flex flex-wrap items-center justify-between gap-4">
        <h3 class="text-base font-semibold text-gray-900 dark:text-white">
            {{ __('patients.confidant_relationship_requests') }}
        </h3>
        @can('viewRequests', ConfidantPerson::class)
            <x-buttons.sync variant="link" wire:click.prevent="syncConfidantPersonRelationshipRequestsList">
                {{ __('patients.sync_requests') }}
            </x-buttons.sync>
        @endcan
    </div>

    <div class="form-group group mb-8 w-full max-w-sm">
        <select id="filterRequestStatus" x-model="status" class="input-select peer w-full">
            <option value="">
                {{ __('patients.relationship_request.all_available') . '/' . $statusOptions->implode('/') }}
            </option>
            @foreach ($statusOptions as $value => $label)
                <option value="{{ $value }}">
                    {{ $label }}
                </option>
            @endforeach
        </select>
        <label class="label" for="filterRequestStatus">
            {{ __('forms.request_status_label') }}
        </label>
    </div>

    <x-tables.index
        :fieldset="true"
        class="rounded-lg border border-gray-200 shadow-sm dark:border-gray-700"
        tableClass="min-w-[44rem] table-auto! [&_td]:align-middle!"
        :columns="[
            ['label' => __('ID')],
            ['label' => __('forms.status.label')],
            ['label' => __('patients.relationship_request.operation')],
            ['label' => __('patients.channel')],
            ['label' => __('forms.action'), 'class' => 'text-center'],
        ]"
    >
        @foreach ($confidantPersonRelationshipRequests as $row)
            @php
                $summary = [
                    'uuid' => $row['uuid'],
                    'status' => $row['status']->value,
                    'statusLabel' => $row['status']->label(),
                    'action' => $row['action'] ?? null,
                    'channelLabel' => $row['channel'] === 'MIS' ? __('patients.mis_system') : $row['channel'],
                ];
            @endphp
            <tr
                wire:key="relationship-request-{{ $row['uuid'] }}-{{ $row['status']->value }}"
                data-status="{{ $row['status']->value }}"
                x-show="! status || status === $el.dataset.status"
            >
                <td class="break-all">
                    {{ $row['uuid'] }}
                </td>
                <td>
                    <span class="{{ $row['status']->color() }}">
                        {{ $row['status']->label() }}
                    </span>
                </td>
                <td>
                    {{ $operations[$summary['action']]['label'] ?? '—' }}
                </td>
                <td>
                    {{ $summary['channelLabel'] }}
                </td>
                <td class="index-table-td-actions">
                    <x-patient.record-actions>
                        <button
                            type="button"
                            class="dropdown-item"
                            @click="
                                close();
                                preview(@js($summary));
                            "
                        >
                            @icon('eye', 'size-4 shrink-0')
                            {{ __('forms.view') }}
                        </button>
                        @can('create', ConfidantPerson::class)
                            <button
                                type="button"
                                class="dropdown-item"
                                @click="close()"
                                @if ($row['status'] === RequestStatus::APPROVED)
                                    wire:click.prevent="signFromRequest('{{ $row['uuid'] }}')"
                                @else
                                    wire:click.prevent="approveFromRequest('{{ $row['uuid'] }}')"
                                @endif
                            >
                                @icon('check-circle', 'size-4 shrink-0')
                                {{ __('forms.confirm') }}
                            </button>
                        @endcan
                    </x-patient.record-actions>
                </td>
            </tr>
        @endforeach
        <tr
            wire:key="relationship-requests-empty-{{ http_build_query($statusCounts) }}"
            x-show="! (@js($statusCounts))[status]"
            x-cloak
        >
            <td colspan="5" class="py-4 text-center">
                {{ __('patients.no_requests') }}
            </td>
        </tr>
    </x-tables.index>

    @include('livewire.person.parts.drawers.relationship-request')
</div>
