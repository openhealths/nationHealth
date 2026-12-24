@use('App\Enums\Preperson\Status')
@use('App\Models\MergeRequest')
@use('App\Enums\MergeRequest\Status as MergeRequestStatus')
@use('App\Enums\Person\AuthenticationMethod')

@php
    $emergencyContact = (array) $preperson->emergencyContact;
@endphp

<div class="breadcrumb-form shift-content space-y-6 p-4" x-data="{ showCertificate: false }">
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
                    {{ __('preperson.ehealth_info') }}
                </span>
                @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
            </button>
        </h2>

        <div x-show="open" wire:ignore.self>
            <div class="space-y-6 border-t border-gray-100 px-6 pt-4 pb-6 dark:border-gray-700">
                <div class="form-row-2">
                    <div class="mt-4 flex items-center gap-2">
                        <span class="text-sm font-semibold text-gray-700 dark:text-gray-200">
                            {{ __('preperson.ehealth_status') }}:
                        </span>
                        <span class="px-2 py-0.5 rounded text-xs {{ $preperson->status->color() }}">
                            {{ $preperson->status->label() }}
                        </span>
                    </div>

                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonEhealthId"
                            class="peer input"
                            placeholder=" "
                            value="{{ $preperson->uuid }}"
                            autocomplete="new-password"
                            readonly
                        />
                        <label for="prepersonEhealthId" class="label" title="{{ __('ehealth-marking.label') }}">
                            {{ __('forms.ehealth_id') }}
                        </label>
                    </div>
                </div>

                <div class="form-row-2">
                    <div class="form-group">
                        <div class="grid grid-cols-2 gap-4">
                            <div class="form-group relative w-full">
                                @icon('calendar-week', 'w-5 h-5 text-gray-500 dark:text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none')
                                <input
                                    type="text"
                                    id="prepersonCreatedAt"
                                    class="peer input appearance-none pl-10 text-gray-500 dark:text-gray-400"
                                    placeholder=" "
                                    value="{{ formatDisplayDate($preperson->ehealthInsertedAt) }}"
                                    autocomplete="off"
                                    readonly
                                />
                                <label
                                    for="prepersonCreatedAt"
                                    class="wrapped-label"
                                    title="{{ __('ehealth-marking.label') }}"
                                >
                                    {{ __('forms.created_at') }}
                                </label>
                            </div>

                            <div class="form-group relative w-full">
                                @icon('clock', 'w-5 h-5 text-gray-500 dark:text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none')
                                <input
                                    type="text"
                                    id="prepersonCreatedTime"
                                    class="peer input appearance-none pl-10 text-gray-500 dark:text-gray-400"
                                    placeholder=" "
                                    value="{{ formatDisplayDate($preperson->ehealthInsertedAt, 'H:i') }}"
                                    autocomplete="off"
                                    readonly
                                />
                                <label
                                    for="prepersonCreatedTime"
                                    class="wrapped-label"
                                    title="{{ __('ehealth-marking.label') }}"
                                >
                                    {{ __('forms.created_time') }}
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonCreatedBy"
                            class="peer input"
                            placeholder=" "
                            value="{{ $preperson->insertedByUser?->party?->fullName ?: $preperson->ehealthInsertedBy }}"
                            autocomplete="off"
                            readonly
                        />
                        <label for="prepersonCreatedBy" class="label" title="{{ __('ehealth-marking.label') }}">
                            {{ __('forms.created_by') }}
                        </label>
                    </div>
                </div>

                <div class="form-row-2">
                    <div class="form-group">
                        <div class="grid grid-cols-2 gap-4">
                            <div class="form-group relative w-full">
                                @icon('calendar-week', 'w-5 h-5 text-gray-500 dark:text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none')
                                <input
                                    type="text"
                                    id="prepersonUpdatedAt"
                                    class="peer input appearance-none pl-10 text-gray-500 dark:text-gray-400"
                                    placeholder=" "
                                    value="{{ formatDisplayDate($preperson->ehealthUpdatedAt) }}"
                                    autocomplete="off"
                                    readonly
                                />
                                <label
                                    for="prepersonUpdatedAt"
                                    class="wrapped-label"
                                    title="{{ __('ehealth-marking.label') }}"
                                >
                                    {{ __('forms.updated_at') }}
                                </label>
                            </div>

                            <div class="form-group relative w-full">
                                @icon('clock', 'w-5 h-5 text-gray-500 dark:text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none')
                                <input
                                    type="text"
                                    id="prepersonUpdatedTime"
                                    class="peer input appearance-none pl-10 text-gray-500 dark:text-gray-400"
                                    placeholder=" "
                                    value="{{ formatDisplayDate($preperson->ehealthUpdatedAt, 'H:i') }}"
                                    autocomplete="off"
                                    readonly
                                />
                                <label
                                    for="prepersonUpdatedTime"
                                    class="wrapped-label"
                                    title="{{ __('ehealth-marking.label') }}"
                                >
                                    {{ __('forms.updated_time') }}
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonUpdatedBy"
                            class="peer input"
                            placeholder=" "
                            value="{{ $preperson->updatedByUser?->party?->fullName ?: $preperson->ehealthUpdatedBy }}"
                            autocomplete="off"
                            readonly
                        />
                        <label for="prepersonUpdatedBy" class="label" title="{{ __('ehealth-marking.label') }}">
                            {{ __('forms.updated_by') }}
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @can('create', MergeRequest::class)
        @php
            $mergeRequests = $preperson->mergeRequests;

            $signedMergeRequest = $mergeRequests->firstWhere('status', MergeRequestStatus::SIGNED);
        @endphp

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
                        {{ __('preperson.identification') }}
                    </span>
                    @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
                </button>
            </h2>

            <div x-show="open">
                <div class="border-t border-gray-100 px-6 pt-4 pb-6 dark:border-gray-700">
                    <div class="mb-4 flex justify-end">
                        <button
                            type="button"
                            wire:click="syncMergeRequests({{ $preperson->id }})"
                            wire:target="syncMergeRequests"
                            wire:loading.attr="disabled"
                            class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 transition-colors hover:text-blue-700 dark:text-blue-400"
                        >
                            @icon('refresh', 'w-4 h-4')
                            <span>{{ __('forms.synchronise_with_eHealth') }}</span>
                        </button>
                    </div>

                    @if ($mergeRequests->isNotEmpty())
                        <div class="relative mb-4 overflow-x-auto">
                            <table class="table-input w-full table-auto">
                                <thead class="thead-input">
                                    <tr>
                                        <th scope="col" class="th-input">
                                            {{ __('preperson.merge_request_table.number') }}
                                        </th>
                                        <th scope="col" class="th-input">
                                            {{ __('preperson.merge_request_table.patient_name') }}
                                        </th>
                                        <th scope="col" class="th-input">{{ __('forms.birth_date') }}</th>
                                        <th scope="col" class="th-input">{{ __('forms.status.label') }}</th>
                                        <th scope="col" class="th-input text-center">{{ __('forms.action') }}</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    @foreach ($mergeRequests as $index => $mergeRequest)
                                        @php
                                            $isNew = $mergeRequest->status === MergeRequestStatus::NEW;
                                            // The document upload links are only available until the page is reloaded
                                            $needsDocuments = $isNew && $mergeRequest->authenticationMethod === AuthenticationMethod::OFFLINE;
                                            $canContinue = $isNew || $mergeRequest->status === MergeRequestStatus::APPROVED;
                                            // Synced requests come without the method, so they are continued with the SMS code
                                            $authenticationMethod = $mergeRequest->authenticationMethod ?? AuthenticationMethod::OTP;
                                        @endphp
                                        <tr wire:key="merge-request-{{ $mergeRequest->id }}">
                                            <td class="td-input align-top text-gray-700 dark:text-gray-300">
                                                {{ $index + 1 }}
                                            </td>
                                            <td class="td-input align-top font-bold whitespace-nowrap text-gray-900 dark:text-white">
                                                {{ $mergeRequest->masterPerson?->fullName ?: '-' }}
                                            </td>
                                            <td class="td-input align-top text-gray-700 dark:text-gray-300">
                                                {{ $mergeRequest->masterPerson ? formatDisplayDate($mergeRequest->masterPerson->birthDate) : '-' }}
                                            </td>
                                            <td class="td-input align-top whitespace-nowrap">
                                                <span class="{{ $mergeRequest->status->color() }}">
                                                    {{ $mergeRequest->status->label() }}
                                                </span>
                                            </td>
                                            <td class="td-input text-center align-top">
                                                @if ($canContinue)
                                                    <div
                                                        @if ($needsDocuments)
                                                            x-show="currentMethod === 'OFFLINE'"
                                                            x-cloak
                                                        @endif
                                                        x-data="{
                                                            openDropdown: false,
                                                            toggle() {
                                                                if (this.openDropdown) {
                                                                    return this.close();
                                                                }
                                                                this.$refs.button.focus();
                                                                this.openDropdown = true;
                                                            },
                                                            close(focusAfter) {
                                                                if (! this.openDropdown) return;
                                                                this.openDropdown = false;
                                                                focusAfter && focusAfter.focus();
                                                            },
                                                        }"
                                                        @keydown.escape.prevent.stop="close($refs.button)"
                                                        @focusin.window="
                                                            ! $refs.panel.contains($event.target) && close()
                                                        "
                                                        x-id="['dropdown-button']"
                                                        class="relative"
                                                    >
                                                        <button
                                                            x-ref="button"
                                                            @click="toggle()"
                                                            :aria-expanded="openDropdown"
                                                            :aria-controls="$id('dropdown-button')"
                                                            type="button"
                                                            class="cursor-pointer"
                                                        >
                                                            @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                                        </button>

                                                        <div class="absolute" style="left: -120%">
                                                            <div
                                                                x-ref="panel"
                                                                x-show="openDropdown"
                                                                x-transition.origin.top.left
                                                                @click.outside="close($refs.button)"
                                                                :id="$id('dropdown-button')"
                                                                class="dropdown-panel relative"
                                                                style="left: -50%; display: none"
                                                            >
                                                                <button
                                                                    type="button"
                                                                    class="dropdown-button"
                                                                    @if ($isNew)
                                                                        data-method="{{ $authenticationMethod->value }}"
                                                                        @click.prevent="
                                                                            openDropdown = false;
                                                                            currentMethod = $el.dataset.method;
                                                                            showMergeConfirmationDrawer = true;
                                                                        "
                                                                    @else
                                                                        @click.prevent="
                                                                            openDropdown = false;
                                                                            showMergeFinalConsentDrawer = true;
                                                                        "
                                                                    @endif
                                                                >
                                                                    {{ __('forms.confirm') }}
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    <div>
                        @if ($signedMergeRequest?->masterPerson)
                            <a
                                href="{{ route('persons.personal-data', [legalEntity(), $signedMergeRequest->masterPerson->id]) }}"
                                class="mt-4 inline-block cursor-pointer text-sm font-medium text-[#2f54eb] transition-colors hover:text-blue-700 dark:text-blue-400"
                            >
                                {{ __('preperson.go_to_merged_patient') }}
                            </a>
                        @elseif ($preperson->status === Status::ACTIVE)
                            <button
                                type="button"
                                class="mt-4 flex cursor-pointer items-center gap-1 text-sm font-medium text-[#2f54eb] transition-colors hover:text-blue-700 dark:text-blue-400"
                                @click="showMergePatientDrawer = true"
                            >
                                {{ __('preperson.create_merge_request') }}
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endcan

    <div
        x-data="{ open: true }"
        class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
    >
        <h2 class="flex items-center gap-2 pe-6">
            <button
                type="button"
                class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                @click="open = ! open"
                :aria-expanded="open"
            >
                <span class="text-base font-semibold text-gray-900 dark:text-white">
                    {{ __('patients.main_info') }}
                </span>
                @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
            </button>
        </h2>
        <div x-show="open" wire:ignore.self>
            <div class="space-y-6 border-t border-gray-100 px-6 pt-4 pb-6 dark:border-gray-700">
                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonExternalId"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->externalId }}"
                        />
                        <label for="prepersonExternalId" class="label">{{ __('preperson.external_id') }}</label>
                    </div>
                </div>

                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonFirstName"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->firstName ?: '-' }}"
                        />
                        <label for="prepersonFirstName" class="label">{{ __('forms.first_name') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonLastName"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->lastName ?: '-' }}"
                        />
                        <label for="prepersonLastName" class="label">{{ __('forms.last_name') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonSecondName"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->secondName ?: '-' }}"
                        />
                        <label for="prepersonSecondName" class="label">{{ __('forms.second_name') }}</label>
                    </div>
                </div>

                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonGender"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->gender->label() }}"
                        />
                        <label for="prepersonGender" class="label">{{ __('forms.gender') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonBirthDate"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->birthDate ?: '-' }}"
                        />
                        <label for="prepersonBirthDate" class="label">{{ __('forms.birth_date') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonDeathDate"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ formatDisplayDate($preperson->deathDate) ?: '-' }}"
                        />
                        <label for="prepersonDeathDate" class="label">{{ __('preperson.death_date') }}</label>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group group">
                        <label for="prepersonNote" class="label-secondary">{{ __('preperson.note') }}</label>
                        <textarea
                            id="prepersonNote"
                            class="textarea w-full"
                            rows="3"
                            readonly
                            placeholder="{{ __('preperson.note') }}"
                        >{{ $preperson->note }}</textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div
        x-data="{ open: true }"
        class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
    >
        <h2 class="flex items-center gap-2 pe-6">
            <button
                type="button"
                class="group flex w-full cursor-pointer items-center justify-between px-6 py-4 text-left"
                @click="open = ! open"
                :aria-expanded="open"
            >
                <span class="text-base font-semibold text-gray-900 dark:text-white">
                    {{ __('preperson.contact_person') }}
                </span>
                @icon('chevron-down', 'w-5 h-5 text-gray-400 transition-transform group-aria-expanded:rotate-180 shrink-0')
            </button>
        </h2>

        <div x-show="open">
            <div class="space-y-6 border-t border-gray-100 px-6 pt-4 pb-6 dark:border-gray-700">
                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonContactFirstName"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->emergencyContact['first_name'] ?? '-' }}"
                        />
                        <label for="prepersonContactFirstName" class="label">{{ __('forms.first_name') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonContactLastName"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->emergencyContact['last_name'] ?? '-' }}"
                        />
                        <label for="prepersonContactLastName" class="label">{{ __('forms.last_name') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonContactSecondName"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->emergencyContact['second_name'] ?? '-' }}"
                        />
                        <label for="prepersonContactSecondName" class="label">{{ __('forms.second_name') }}</label>
                    </div>
                </div>

                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonContactPhoneType"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ dictionary()->basics()->byName('PHONE_TYPE')->asCodeDescription()->toArray()[$preperson->emergencyContact['phones'][0]['type'] ?? ''] ?? '-' }}"
                        />
                        <label for="prepersonContactPhoneType" class="label">{{ __('forms.phone_type') }}</label>
                    </div>
                    <div class="form-group group">
                        <input
                            type="text"
                            id="prepersonContactPhone"
                            class="peer input"
                            placeholder=" "
                            readonly
                            value="{{ $preperson->emergencyContact['phones'][0]['number'] ?? '-' }}"
                        />
                        <label for="prepersonContactPhone" class="label">{{ __('forms.phone') }}</label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-start gap-4 border-t border-gray-100 pt-4 dark:border-gray-700">
        <a href="{{ route('prepersons.index', [legalEntity()]) }}" class="button-minor" style="margin: 0 !important">
            {{ __('forms.close') }}
        </a>

        @if ($preperson->status === Status::DRAFT)
            @can('edit', $preperson)
                <a
                    href="{{ route('prepersons.edit', [legalEntity(), $preperson]) }}"
                    class="button-primary"
                    style="margin: 0 !important"
                >
                    {{ __('patients.edit_data') }}
                </a>
            @endcan
        @else
            @can('update', $preperson)
                <button type="button" class="button-primary" style="margin: 0 !important" @click="openEdit()">
                    {{ __('patients.edit_data') }}
                </button>
            @endcan

            <button
                type="button"
                class="button-primary-outline me-0! flex items-center gap-2"
                style="margin: 0 !important"
                @click="showCertificate = true"
            >
                @icon('printer', 'w-4 h-4')
                <span>{{ __('preperson.info_certificate') }}</span>
            </button>

            @can('update', $preperson)
                <button
                    type="button"
                    class="button-primary-outline-red me-0!"
                    style="margin: 0 !important"
                    @click="showRegisterDeathModal = true"
                >
                    {{ __('patients.register_death') }}
                </button>
            @endcan
        @endif
    </div>

    @include('livewire.person.records.partials.information-certificate')
</div>
