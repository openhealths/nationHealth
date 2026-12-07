@use('App\Models\MedicalEvents\Sql\DeviceRequestRequest')

@php
    $additionalActionLinks = [
        'prescriptions' => [
            'label' => __('encounters.add_prescription'),
            'unavailable' => __('encounters.prescription_creation_unavailable'),
            'href' => $personId !== null && $this->isFinished && Auth::user()->can('medication_request_request:write')
                ? route('persons.encounters.eprescriptions.create', ['legalEntity' => legalEntity(), 'person' => $personId, 'encounter' => $encounterId]) : null,
        ],
        'outgoing-referrals' => [
            'label' => __('encounters.add_referral'),
            'unavailable' => __('encounters.referral_creation_unavailable'),
            'href' => $personId !== null && $this->isFinished && Auth::user()->can('service_request:write')
                ? route('persons.encounters.referrals.create', ['legalEntity' => legalEntity(), 'person' => $personId, 'encounter' => $encounterId]) : null,
        ],
        'medical-reports' => [
            'label' => __('encounters.add_medical_report'),
            'href' => $this->createCompositionFromEncounterUrl,
        ],
        'care-plans' => [
            'label' => __('encounters.add_care_plan'),
            'href' => $personId !== null ? route('persons.encounters.care-plans.create', ['legalEntity' => legalEntity(), 'person' => $personId, 'encounter' => $encounterId]) : null,
        ],
        'device-requests' => [
            'label' => __('encounters.open_device_requests'),
            'unavailable' => __('encounters.device_requests_unavailable'),
            'href' => $personId !== null ? route('persons.device-requests', ['legalEntity' => legalEntity(), 'person' => $personId]) : null,
            'icon' => 'arrow-right',
        ],
    ];

    if ($isReadonly && $this->isFinished && $personId !== null
        && Auth::user()->can('create', DeviceRequestRequest::class)) {
        $additionalActionLinks['device-requests'] = [
            'label' => __('device-requests.add_request'),
            'method' => 'openDeviceRequest',
        ];
    }

    $additionalActionRecords = $additionalActionRecords ?? [];
@endphp

<div class="mt-10 border-t border-gray-100 pt-10 dark:border-gray-700">
    <h3 class="mb-6 text-[17px] font-semibold text-gray-900 dark:text-gray-100">
        {{ __('encounters.additional_actions') }}
    </h3>

    <div class="space-y-6">
        @foreach ($footerItems as $section)
            @php($action = $additionalActionLinks[$section['id']])
            <section
                id="block-{{ $section['id'] }}"
                class="scroll-mt-16 rounded-xl bg-white dark:border-gray-700 dark:bg-gray-800"
                :class="activeSections.includes('{{ $section['id'] }}') ? 'summary-section-active' : 'summary-section-inactive'"
                wire:key="encounter-additional-{{ $section['id'] }}"
            >
                <button
                    type="button"
                    @click="toggle('{{ $section['id'] }}')"
                    :aria-expanded="activeSections.includes('{{ $section['id'] }}')"
                    aria-controls="additional-content-{{ $section['id'] }}"
                    class="flex w-full cursor-pointer items-center justify-between gap-3 p-5 text-left focus-visible:outline-2 focus-visible:outline-blue-600"
                >
                    <span class="flex min-w-0 items-center gap-4 text-left text-[17px] font-semibold text-gray-900 dark:text-gray-100">
                        <span
                            class="flex h-6 w-6 shrink-0 items-center justify-center text-gray-900 dark:text-gray-100"
                            aria-hidden="true"
                        >
                            @icon($section['icon'], 'w-6 h-6')
                        </span>
                        <span class="min-w-0 wrap-break-word">{{ $section['label'] }}</span>
                    </span>
                    <span
                        class="shrink-0 text-gray-400 transition-transform duration-300 dark:text-gray-500"
                        :class="activeSections.includes('{{ $section['id'] }}') ? '' : '-rotate-90'"
                    >
                        @icon('chevron-down', 'w-5 h-5')
                    </span>
                </button>

                <div
                    id="additional-content-{{ $section['id'] }}"
                    x-show="activeSections.includes('{{ $section['id'] }}')"
                    class="px-5 pb-5"
                >
                    @foreach ($additionalActionRecords[$section['id']] ?? [] as $record)
                        <div class="record-inner-card overflow-hidden !rounded-[18px] !border-gray-300 dark:!border-gray-600">
                            <div class="record-inner-header !flex-row">
                                <div class="record-inner-checkbox-col !w-11 !border-r !border-b-0 !px-3 !py-3">
                                    <input
                                        type="checkbox"
                                        class="default-checkbox h-4 w-4"
                                        aria-label="{{ __('forms.select') }}: {{ $record['title'] }}"
                                        id="{{ $section['id'] }}-record-{{ $record['id'] }}"
                                    />
                                </div>
                                <div class="record-inner-column min-w-0 flex-1 !px-3 !py-3">
                                    <div class="record-inner-label !mb-1 !text-[9px] !text-gray-900 dark:!text-gray-300">
                                        {{ $record['subtitle'] }}
                                    </div>
                                    <div class="record-inner-value !font-semibold break-words">
                                        {{ $record['title'] }}
                                    </div>
                                </div>
                                <div class="record-inner-action-col !w-12 !border-t-0 !border-l !p-3">
                                    <button
                                        type="button"
                                        class="record-inner-action-btn rounded-md p-1 hover:bg-gray-100 dark:hover:bg-gray-700"
                                        aria-label="{{ __('forms.actions') }}: {{ $record['title'] }}"
                                    >
                                        @icon('edit-user-outline', 'svg-hover-action w-5 h-5')
                                    </button>
                                </div>
                            </div>
                            <div class="record-inner-body">
                                <div class="record-inner-grid-container gap-4 !px-3 !py-4 md:!pl-3">
                                    @foreach ($record['detailRows'] as $detailRow)
                                        <dl class="grid gap-x-5 gap-y-4 {{ $detailRow['gridClass'] }}">
                                            @foreach ($detailRow['fields'] as $detail)
                                                <div class="min-w-0 {{ $detail['class'] ?? '' }}">
                                                    <dt @class([
                                                        'record-inner-label !mb-1.5 !text-[9px] !text-gray-900 dark:!text-gray-300',
                                                        'uppercase' => $record['uppercaseLabels'] ?? true,
                                                    ])>
                                                        {{ $detail['label'] }}
                                                    </dt>
                                                    <dd class="record-inner-value !text-xs !font-normal break-words">
                                                        {{ $detail['value'] }}
                                                    </dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    @endforeach

                    <div @class(['mt-4' => !empty($additionalActionRecords[$section['id']])])>
                        @if (!empty($action['href']))
                            <a
                                href="{{ $action['href'] }}"
                                class="inline-flex items-center gap-1 text-sm font-medium text-blue-600 transition-colors hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
                            >
                                @icon($action['icon'] ?? 'plus', 'w-4 h-4')
                                <span>{{ $action['label'] }}</span>
                            </a>
                        @elseif (array_key_exists('href', $action))
                            <button
                                type="button"
                                disabled
                                title="{{ $action['unavailable'] ?? __('encounters.medical_report_creation_unavailable') }}"
                                class="inline-flex cursor-not-allowed items-center gap-1 text-sm font-medium text-gray-400 dark:text-gray-500"
                            >
                                @icon('plus', 'w-4 h-4')
                                <span>{{ $action['label'] }}</span>
                            </button>
                        @else
                            <button
                                type="button"
                                @isset($action['method']) wire:click="{{ $action['method'] }}" @endisset
                                class="inline-flex cursor-pointer items-center gap-1 text-sm font-medium text-blue-600 transition-colors hover:text-blue-800 dark:text-blue-400 dark:hover:text-blue-300"
                            >
                                @icon('plus', 'w-4 h-4')
                                <span>{{ $action['label'] }}</span>
                            </button>
                        @endif
                    </div>
                </div>
            </section>
        @endforeach
    </div>
</div>
