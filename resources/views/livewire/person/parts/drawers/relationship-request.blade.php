@use(App\Enums\Person\ConfidantPersonRelationshipRequestStatus, 'RequestStatus')
@use(App\Models\Relations\ConfidantPerson)

<x-dialog-drawer
    x-model="requestOpen"
    maxWidth="4/5"
    topClass="top-[57px]"
    overlayWidth="100%"
    zIndex="44"
>
    <x-slot name="title">
        <span class="flex items-center gap-2 text-xl">
            <x-ehealth-marker />
            <span x-text="operation?.title || @js(__('patients.relationship_request.title'))"></span>
        </span>
    </x-slot>

    <div x-ref="requestContent" class="max-w-7xl">
        <p class="mb-8 font-semibold text-gray-900 dark:text-white">
            @php
                $names = collect($form->person['names'] ?? []);
                $name = $names->firstWhere('language', 'uk') ?? $names->first();
                $fullName = $patientFullName ?? implode(' ', array_filter([
                    $name['lastName'] ?? null,
                    $name['firstName'] ?? null,
                    $name['secondName'] ?? null,
                ]));
            @endphp
            {{ __('forms.patient') }}: {{ $fullName ?: '—' }}
        </p>

        @php
            $groups = [
                [
                    'label' => __('patients.relationship_request.data'),
                    'fields' => [
                        __('forms.request_id') => 'current.uuid',
                        __('forms.request_status_label') => 'current.statusLabel',
                        __('patients.relationship_request.operation') => 'operation?.label',
                        __('patients.channel') => 'current.channelLabel',
                    ],
                ],
                [
                    'label' => __('patients.relationship_request.relationship'),
                    'visible' => 'operation?.hasRelationship',
                    'fields' => [
                        __('patients.relationship_request.relationship_id') => 'current.relationshipId',
                        __('patients.relationship_request.auth_method_id') => 'current.authenticationMethodId',
                    ],
                ],
            ];
        @endphp
        @foreach ($groups as $group)
            <fieldset class="fieldset mb-10!" x-show="{{ $group['visible'] ?? 'true' }}">
                <legend class="legend">
                    {{ $group['label'] }}
                </legend>
                <div class="form-row-2 mb-0! gap-y-8!">
                    @foreach ($group['fields'] as $label => $expression)
                        <div class="form-group group md:max-w-sm!">
                            <input
                                type="text"
                                class="peer input"
                                placeholder=" "
                                readonly
                                aria-label="{{ $label }}"
                                :value="({{ $expression }}) || '—'"
                            />
                            <label class="label">
                                {{ $label }}
                            </label>
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        @include('livewire.person.parts.drawers.relationship-representative', [
            'heading' => __('patients.relationship_request.representative'),
        ])

        <fieldset class="fieldset mb-10!">
            <legend class="legend" x-text="operation?.documents || @js(__('forms.documents'))"></legend>
            <x-tables.index
                :fieldset="true"
                class="rounded-lg border border-gray-200 shadow-sm dark:border-gray-700"
                tableClass="min-w-[44rem] table-auto! [&_td]:align-middle!"
                :columns="[
                    ['label' => __('forms.document_type')],
                    ['label' => __('forms.number')],
                    ['label' => __('forms.issued_by')],
                    ['label' => __('forms.issued_at')],
                    ['label' => __('forms.valid_until')],
                    ['label' => '', 'class' => 'w-px px-0!'],
                ]"
            >
                <template x-for="(document, index) in current.documents ?? []" :key="index">
                    <tr>
                        <td x-text="documentRelationshipTypes[document.type] || document.type"></td>
                        <td x-text="document.number"></td>
                        <td x-text="document.issuedBy || '—'"></td>
                        <td x-text="document.issuedAt?.split('-').reverse().join('.') || '—'"></td>
                        <td x-text="document.activeTo?.split('-').reverse().join('.') || '—'"></td>
                        <td class="px-2!" x-show="operation?.showChanges && document.changed != null">
                            <span
                                :class="
                                    document.changed
                                        ? 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200'
                                        : 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-300'
                                "
                                class="inline-block rounded px-2 py-1 text-xs whitespace-nowrap"
                                x-text="document.changed ? @js(__('patients.document_preview.changed')) : @js(__('patients.document_preview.new'))"
                            ></span>
                        </td>
                    </tr>
                </template>
                <tr x-show="! current.documents?.length">
                    <td colspan="6" class="py-4 text-center">
                        {{ __('patients.no_documents') }}
                    </td>
                </tr>
            </x-tables.index>
        </fieldset>

        <div class="flex flex-wrap gap-4">
            <button type="button" class="button-minor min-w-28 justify-center" @click="requestOpen = false">
                {{ __('forms.back') }}
            </button>
            @can('create', ConfidantPerson::class)
                <button
                    type="button"
                    class="button-primary"
                    x-show="current.status === @js(RequestStatus::NEW->value)"
                    @click="
                        requestOpen = false;
                        $wire.approveFromRequest(current.uuid);
                    "
                >
                    {{ __('patients.relationship_request.confirm') }}
                </button>
                <button
                    type="button"
                    class="button-primary"
                    x-show="current.status === @js(RequestStatus::APPROVED->value)"
                    @click="
                        requestOpen = false;
                        $wire.signFromRequest(current.uuid);
                    "
                >
                    {{ __('patients.relationship_request.sign') }}
                </button>
            @endcan
        </div>
    </div>
</x-dialog-drawer>
