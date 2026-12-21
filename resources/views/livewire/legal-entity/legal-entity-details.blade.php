@use(App\Enums\JobStatus)
@use(App\Enums\LegalEntity\EdrStates)
@use(App\Models\LegalEntity)

@php
    $le = $this->legalEntity;
    $isEdit = $isDetails = true;

    $parentLegalEntity = legalEntity()->parentLegalEntity()->first();
@endphp

<div x-data="{ isDisabled: true, isEdit: @json($isEdit), activeStep: 0}">
    <livewire:components.x-message :key="now()->timestamp" />

    <x-header-navigation class="items-start" x-data="{ showFilter: false }">
        <x-slot name="titleMarker">
            <x-ehealth-marker scope="mixed" />
        </x-slot>
        <x-slot name="title">
            {{ data_get($le->edr, 'name') ?? (data_get($le->edr, 'public_name') ?? __('Unnamed legal entity')) }}
        </x-slot>

        @if (auth()->getDefaultDriver() === 'ehealth')
            @can('sync', [LegalEntity::class, $le])
                <div class="flex max-w-6xl flex-wrap items-end justify-between gap-4">
                    <x-buttons.sync
                        wire:click="sync"
                        :disabled="$this->isSync"
                        :retry="$syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value"
                    />
                </div>
            @endcan
        @endif
    </x-header-navigation>

    <div class="shift-content pl-3.5">
        <fieldset class="fieldset mt-6">
            <legend class="legend">{{ __('forms.status_in_the_system') }}</legend>
            <div class="{{ $this->statusStyle }} status-alert-full mb-6">
                <span class="flex-shrink-0">
                    @icon('check-circle', 'w-5 h-5 text-green-700 mr-3')
                </span>
                <span class="ms-1">{{ $this->statusLabel }}</span>
            </div>
        </fieldset>

        <fieldset class="fieldset mt-6">
            <legend class="legend">{{ __('forms.verification_NSZU') }}</legend>
            <div class="mt-4 flow-root">
                <div class="max-w-screen-xl">
                    <div class="table-scroll">
                        <table class="table-input hidden w-full min-w-[600px] table-fixed text-sm md:table">
                            <thead class="thead-input">
                                <tr>
                                    <th scope="col" class="th-input w-[25%] px-3 py-3">
                                        {{ __('forms.verified_NHS') }}
                                    </th>
                                    <th scope="col" class="th-input w-[25%] px-3 py-3">
                                        {{ __('forms.reviewed_NHS') }}
                                    </th>
                                    <th scope="col" class="th-input w-[50%] px-3 py-3">
                                        {{ __('forms.comment_NSZU') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td class="td-input align-top break-words whitespace-nowrap max-lg:whitespace-normal">
                                        @if ($le->nhsVerified)
                                            <span class="badge-green">{{ __('forms.verified_NHS') }}</span>
                                        @else
                                            <span class="badge-red">{{ __('forms.not_verified') }}</span>
                                        @endif
                                    </td>
                                    <td class="td-input align-top break-words whitespace-nowrap max-lg:whitespace-normal">
                                        @if ($le->nhsReviewed)
                                            <span class="badge-green">{{ __('forms.yes') }}</span>
                                        @else
                                            <span class="badge-red">{{ __('forms.no') }}</span>
                                        @endif
                                    </td>
                                    <td class="max-lg:px-6 max-lg:py-4 max-lg:align-top max-lg:break-words max-lg:whitespace-normal">
                                        {{ $le->nhsComment }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <dl class="space-y-4 md:hidden">
                            <div>
                                <dt class="default-label">{{ __('forms.verified_NHS') }}</dt>
                                <dd>
                                    <span class="{{ $le->nhsVerified ? 'badge-green' : 'badge-red' }}">
                                        {{ $le->nhsVerified ? __('forms.verified_NHS') : __('forms.not_verified') }}
                                    </span>
                                </dd>
                            </div>
                            <div>
                                <dt class="default-label">{{ __('forms.reviewed_NHS') }}</dt>
                                <dd>
                                    <span class="{{ $le->nhsReviewed ? 'badge-green' : 'badge-red' }}">
                                        {{ $le->nhsReviewed ? __('forms.yes') : __('forms.no') }}
                                    </span>
                                </dd>
                            </div>
                            <div>
                                <dt class="default-label">{{ __('forms.comment_NSZU') }}</dt>
                                <dd class="text-sm text-gray-700 dark:text-gray-300">{{ $le->nhsComment ?? '-' }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </div>
        </fieldset>

        @php
            $edr = $le->edr;
            $edrAddress = $edr['registration_address'] ?? [];
            $edrParts = $edrAddress['parts'] ?? [];
            $edrSections = [
                '' => [
                    'edrName' => ['edr.full_name', $edr['name'] ?? null],
                    'publicName' => ['public_name', $edr['public_name'] ?? null],
                    'shortName' => ['abbreviated_name', $edr['short_name'] ?? null],
                    'legalForm' => ['organizational_legal_form', $edrLegalForms[$edr['legal_form'] ?? ''] ?? null],
                    'edrEdrpou' => ['edr.edrpou', $edr['edrpou'] ?? null],
                    'edrUuid' => ['edr.uuid', $edr['uuid'] ?? null],
                ],
                'address_registration_NMP' => [
                    'addressCountry' => ['country', __($edrAddress['country'] ?? '-')],
                    'addressZip' => ['zip_code', $edrAddress['zip'] ?? null],
                    'addressRegistrationNMP' => ['address', $edrAddress['address'] ?? null],
                ],
            ];
            $edrAddressGroups = [
                '' => [
                    'edrAddressAtu' => ['atu', 'atu'],
                    'edrAddressAtuCode' => ['atu_code', 'atu_code'],
                ],
                'building_main' => [
                    'edrAddressStreet' => ['street', 'street'],
                    'edrAddressHouseType' => ['type', 'house_type'],
                    'edrAddressHouse' => ['number', 'house'],
                ],
                'building_parts' => [
                    'edrAddressBuildingType' => ['subtype', 'building_type'],
                    'edrAddressBuilding' => ['number', 'building'],
                ],
                'lodgement' => [
                    'edrAddressLodgementType' => ['type', 'num_type'],
                    'edrAddressLodgementNumber' => ['number', 'num'],
                ],
            ];
        @endphp

        <fieldset class="fieldset mt-6">
            <legend class="legend">
                {{ __('forms.state_of_the_NMP') }}
            </legend>

            <div id="edrStatus" class="{{ $this->edrStatusStyle }} mb-6">
                <span aria-hidden="true" class="shrink-0">
                    @icon($this->edrStatusStyle === EdrStates::REGISTERED->cssClass() ? 'check-circle' : 'alert-circle', 'size-5')
                </span>
                <span>
                    {{ $this->edrStatusLabel }}
                </span>
            </div>

            <div class="grid grid-cols-1 items-start gap-8 lg:grid-cols-2">
                <div class="min-w-0 space-y-6">
                    @foreach ($edrSections as $sectionTitle => $fields)
                        <div>
                            @if ($sectionTitle)
                                <h3 class="mb-4 font-medium">
                                    {{ __('forms.' . $sectionTitle) }}
                                </h3>
                            @endif

                            <dl class="space-y-4">
                                @foreach ($fields as $fieldId => [$label, $value])
                                    <div
                                        id="{{ $fieldId }}"
                                        class="min-w-0 border-b-2 border-gray-300 pb-2 dark:border-gray-600"
                                    >
                                        <dt class="text-xs text-gray-700 dark:text-gray-300">
                                            {{ __('forms.' . $label) }}
                                        </dt>
                                        <dd class="mt-1 text-sm leading-5 wrap-anywhere text-gray-600 dark:text-gray-300">
                                            {{ filled($value) ? $value : '-' }}
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    @endforeach

                    <div
                        x-data="{ open: false }"
                        class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
                    >
                        <h3>
                            <button
                                type="button"
                                class="group flex w-full cursor-pointer items-center justify-between gap-2 px-4 py-4 text-left sm:px-6"
                                @click="open = ! open"
                                :aria-expanded="open"
                                aria-controls="edrAddressDetails"
                            >
                                <span class="text-base font-semibold text-gray-900 dark:text-white">
                                    {{ __('forms.edr.address_details') }}
                                </span>
                                @icon('chevron-down', 'size-5 shrink-0 text-gray-400 transition-transform group-aria-expanded:rotate-180')
                            </button>
                        </h3>

                        <div
                            id="edrAddressDetails"
                            x-cloak
                            x-show="open"
                            wire:ignore.self
                            class="space-y-4 border-t border-gray-100 p-4 sm:p-6 dark:border-gray-700"
                        >
                            @foreach ($edrAddressGroups as $groupTitle => $fields)
                                <div>
                                    @if ($groupTitle)
                                        <h4 class="mb-2 text-sm font-medium text-blue-700 dark:text-blue-300">
                                            {{ __('forms.' . $groupTitle) }}
                                        </h4>
                                    @endif

                                    <dl class="grid gap-4 {{ count($fields) === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }}">
                                        @foreach ($fields as $fieldId => [$label, $part])
                                            <div
                                                id="{{ $fieldId }}"
                                                class="min-w-0 border-b-2 border-gray-300 pb-2 dark:border-gray-600"
                                            >
                                                <dt class="text-xs text-gray-700 dark:text-gray-300">
                                                    {{ __('forms.' . $label) }}
                                                </dt>
                                                <dd class="mt-1 text-sm leading-5 wrap-anywhere text-gray-600 dark:text-gray-300">
                                                    {{ filled($edrParts[$part] ?? null) ? $edrParts[$part] : '-' }}
                                                </dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="min-w-0 space-y-4 text-sm wrap-anywhere text-gray-900 dark:text-gray-200">
                    <h3 class="font-semibold">
                        {{ __('forms.edr.kved') }}:
                    </h3>
                    <dl class="space-y-4">
                        <div>
                            <dt>
                                {{ __('forms.edr.main_kved') }}:
                            </dt>
                            <dd>
                                {{ $mainKVED ? $mainKVED['code'] . ' ' . $mainKVED['name'] : '-' }}
                            </dd>
                        </div>
                        <div>
                            <dt>
                                {{ __('forms.edr.additional_kveds') }}:
                            </dt>
                            @forelse ($additionalKVEDs as $kved)
                                <dd>
                                    {{ $kved['code'] }} {{ $kved['name'] }}
                                </dd>
                            @empty
                                <dd>
                                    -
                                </dd>
                            @endforelse
                        </div>
                    </dl>
                </div>
            </div>
        </fieldset>

        {{-- REORGANIZATION --}}
        <fieldset class="fieldset mt-6">
            <legend class="legend">{{ __('forms.participation_reorganization') }}</legend>

            @if ($le->status !== 'REORGANIZED')
                @if ($this->relatedLegalEntities->isEmpty())
                    <div class="status-alert-green status-alert-full mb-6">
                        <span class="flex-shrink-0">
                            @icon('check-circle', 'w-5 h-5 text-green-700 mr-3')
                        </span>

                        <span class="ms-1">{{ __('forms.not_process_of_reorganization') }}</span>
                    </div>
                @else
                    <div class="status-info-cyan status-alert-full mb-6">
                        <span class="flex-shrink-0">
                            @icon('check-circle', 'w-5 h-5 text-green-700 mr-3')
                        </span>

                        <span class="ms-1">{{ __('forms.le_accessor') }}</span>
                    </div>
                @endif
            @else
                <div class="status-alert-red status-alert-full mb-6">
                    <span class="flex-shrink-0">
                        @icon('alert-circle', 'w-5 h-5 text-red-500 mr-3')
                    </span>

                    <span class="ms-1">{{ __('forms.process_of_reorganization') }}</span>
                </div>
            @endif

            @if ($this->relatedLegalEntities->isNotEmpty() || $parentLegalEntity)
                <div class="space-y-4 lg:mt-0 lg:-ml-1 lg:min-w-[280px]">
                    <p class="mb-4 text-base font-semibold text-gray-900 dark:text-gray-200">
                        {{ __('forms.reorg_related_legal_entities') }}:
                    </p>

                    <ul class="list-inside list-disc">
                        @if ($parentLegalEntity)
                            <li class="ms-4">{{ $parentLegalEntity->edr['name'] ?? __('forms.name_not_defined') }}</li>
                        @endif

                        @foreach ($this->relatedLegalEntities as $relatedLegalEntity)
                            <li class="ms-4">{{ $relatedLegalEntity->name }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <!-- TODO: restore this functionality later -->
            @if (false)
                <div class="mt-6 flex items-center gap-4">
                    <a href=" " class="flex cursor-pointer items-center gap-1 text-blue-600 hover:text-blue-800">
                        @icon('download', 'w-4 h-4 text-blue-600 hover:text-blue-800')
                        <span class="text-sm">{{ __('forms.download_list_employees') }}</span>
                    </a>

                    <a href=" " class="flex cursor-pointer items-center gap-1 text-blue-600 hover:text-blue-800">
                        @icon('upload', 'w-4 h-4 text-blue-600 hover:text-blue-800')
                        <span class="text-sm">{{ __('forms.upload_employee_list') }}</span>
                    </a>
                </div>
            @endif
        </fieldset>

        {{-- STEPS --}}
        <fieldset x-bind:disabled="isDisabled">
            @include('livewire.legal-entity.step._step_edrpou')
            @include('livewire.legal-entity.step._step_owner')
            @include('livewire.legal-entity.step._step_contact')
            @include('livewire.legal-entity.step._step_residence_address')
            @include('livewire.legal-entity.step._step_accreditation')
            @include('livewire.legal-entity.step._step_license')
            @include('livewire.legal-entity.step._step_additional_information')

            <div class="mt-6 flex max-w-[1280px] flex-col items-center justify-between gap-6 xl:flex-row">
                <div class="form-group group">
                    <div class="form-row mx-5 mb-6 sm:w-1/2 lg:w-1/2">
                        <div class="form-group group opacity-50">
                            <input
                                type="url"
                                id="legalEntityDetailsRedirectUri"
                                name="security.redirect_uri"
                                value="{{ config('ehealth.api.connection_redirect_uri') }}"
                                placeholder=" "
                                class="input peer"
                                readonly
                                disabled
                            />
                            <label for="legalEntityDetailsRedirectUri" class="label z-10">
                                {{ __('legal-entity.security.redirect_uri') }}
                            </label>
                        </div>
                    </div>

                    <div class="flex items-center p-5 opacity-50">
                        <input
                            type="checkbox"
                            id="public_offer_consent"
                            class="steps-agreement_checkbox"
                            checked
                            disabled
                        />
                        <label for="public_offer_consent" class="steps-agreement_label !text-xs">
                            {{ __(dictionary()->basics()->byName('LE_CONSENT_TEXT')->value('description')) }}
                        </label>
                    </div>
                </div>
            </div>
        </fieldset>

        {{-- BUTTONS --}}
        <div class="additional-actions flex items-center gap-2">
            <a
                role="button"
                class="alternative-button !mb-0 inline-flex cursor-pointer items-center leading-none"
                href="javascript:history.back()"
            >
                {{ __('forms.back') }}
            </a>

            @if (auth()->getDefaultDriver() === 'ehealth')
                @can('edit', [LegalEntity::class, $le])
                    <a
                        role="button"
                        class="default-button !mb-0 inline-flex cursor-pointer items-center leading-none"
                        href="{{ route('legal-entity.edit', [legalEntity()]) }}"
                    >
                        {{ __('forms.edit') }}
                    </a>
                @endcan
            @endif
        </div>
    </div>
</div>
