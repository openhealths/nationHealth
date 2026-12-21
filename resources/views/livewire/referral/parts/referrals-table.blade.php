@use(Carbon\Carbon)
@use(Illuminate\Support\Arr)
@use(Illuminate\Support\Facades\Lang)
@use(Illuminate\Support\Str)

@php
    $statusLabels = [
        'active' => __('referrals.status_labels.active'),
        'completed' => __('referrals.status_labels.completed'),
        'entered_in_error' => __('referrals.status_labels.entered_in_error'),
        'draft' => __('forms.draft'),
        'revoked' => __('referrals.status_labels.revoked'),
        'new' => __('referrals.status_labels.new'),
        'in_progress' => __('referrals.status_labels.in_progress'),
        'in_queue' => __('referrals.status_labels.in_queue'),
    ];
    $stateLabels = array_replace($statusLabels, [
        'in_progress' => __('referrals.state_labels.in_progress'),
        'usage_pending' => __('referrals.state_labels.usage_pending'),
    ]);
    $badgeClasses = [
        'active' => 'badge-green',
        'new' => 'badge-green',
        'completed' => 'badge-dark bg-sky-500! text-white! dark:bg-sky-600!',
        'entered_in_error' => 'badge-red',
        'revoked' => 'badge-red',
        'draft' => 'badge-yellow',
        'in_progress' => 'badge-yellow',
        'in_queue' => 'badge-yellow',
        'usage_pending' => 'badge-yellow',
    ];
@endphp

<x-tables.index
    :columns="[
        ['label' => __('referrals.table.created_at'), 'class' => 'w-[12%]'],
        ['label' => __('referrals.table.service'), 'class' => 'w-[17%]'],
        ['label' => explode('<br>', __('referrals.table.patient_name_age')), 'class' => 'w-[14%]'],
        ['label' => __('referrals.table.priority'), 'class' => 'w-[9%]'],
        ['label' => __('referrals.table.program'), 'class' => 'w-[10%]'],
        ['label' => __('referrals.status'), 'class' => 'w-[11%]'],
        ['label' => __('referrals.table.state'), 'class' => 'w-[12%] text-center!'],
        ['label' => __('referrals.table.number'), 'class' => 'w-[10%]'],
        ['label' => __('forms.action'), 'class' => 'w-[5%] text-center'],
    ]"
    class="w-full min-w-0 overflow-x-auto"
    x-show="visibleCount > 0"
    data-referrals-scroll
>
    @foreach ($referrals as $referral)
        @php
            $referralId = $referral['id'] ?? (string) $loop->index;
            $authoredOn = data_get($referral, 'authored_on') ?? data_get($referral, 'inserted_at');
            $createdAt = $authoredOn ? Carbon::parse($authoredOn) : null;
            $serviceCode = data_get($referral, 'code.coding.0.code') ?? data_get($referral, 'service.code');
            $serviceName = data_get($referral, 'code.coding.0.display')
                ?? (data_get($referral, 'code.text') ?? (data_get($referral, 'code.display')
                ?? (data_get($referral, 'code.display_value') ?? data_get($referral, 'service.name'))));
            $categoryCode = data_get($referral, 'category.coding.0.code') ?? '';
            $categoryKey = 'care-plan.referral_category.' . $categoryCode;
            $categoryLabel = Lang::has($categoryKey) ? __($categoryKey) : ($categoryCode ?: '—');
            $serviceDisplay = $serviceName ?: ($serviceCode ?: $categoryLabel);
            if ($serviceCode && $serviceName && !str_contains($serviceName, $serviceCode)) {
                $serviceDisplay = $serviceCode . ' - ' . $serviceName;
            }
            $identity = $referral['identity'] ?? [];
            $filterReferral = [
                'status' => $referral['status'] ?? '',
                'program_processing_status' => $referral['program_processing_status'] ?? '',
                'identity' => Arr::only($identity, ['last_name', 'first_name', 'second_name']),
                'subject' => ['display' => data_get($referral, 'subject.display')],
            ];
            $patientName = trim(($identity['last_name'] ?? '') . ' '
                . Str::substr($identity['first_name'] ?? '', 0, 1) . (empty($identity['first_name']) ? '' : '.') . ' '
                . Str::substr($identity['second_name'] ?? '', 0, 1) . (empty($identity['second_name']) ? '' : '.'));
            $patientName = $patientName ?: (data_get($referral, 'subject.display') ?: '—');
            $programName = $referral['programName']
                ?? (data_get($referral, 'program.identifier.value') ?? __('referrals.registry.program_not_specified'));
            $status = str_replace('-', '_', $referral['status'] ?? '');
            $status = $status === 'recalled' ? 'revoked' : $status;
            $programStatus = str_replace('-', '_', $referral['program_processing_status'] ?? '');
            $programStatus = $programStatus === 'recalled' ? 'revoked' : $programStatus;
            $programStatus = isset($pendingUsages[$referralId]) ? 'usage_pending' : $programStatus;
            $hasActions = ($this->canTakeIntoWork($referral) && auth()->user()?->can('service_request:makeinprogress'))
                || ($this->canManageUsage($referral) && (auth()->user()?->can('service_request:complete') || auth()->user()?->can('service_request:use')));
            $isDraft = $status === 'draft';
            $requesterUuid = data_get($referral, 'requester.legal_entity.identifier.value')
                ?? (data_get($referral, 'requester_legal_entity.identifier.value') ?? data_get($referral, 'requesterLegalEntity.identifier.value'));
            $isIssuedReferral = in_array($status, ['active', 'new'], true)
                && filled($requesterUuid)
                && $requesterUuid === $legalEntity->uuid
                && auth()->user()?->can('service_request:read');
            $hasActions = $hasActions || $isDraft || $isIssuedReferral;
        @endphp

        <tr
            wire:key="referral-{{ $referralId }}-{{ md5(json_encode($referral)) }}"
            x-show="matchesReferral(@js($filterReferral))"
            data-referral-id="{{ $referralId }}"
        >
            <td>
                @if ($createdAt)
                    <div>{{ $createdAt->format('d.m.Y') }}</div>
                    <div>{{ $createdAt->format('H:i') }}</div>
                @else
                    —
                @endif
            </td>
            <td class="index-table-td-primary">{{ $serviceDisplay }}</td>
            <td>
                <div>{{ $patientName }}</div>
                @if (isset($identity['age']))
                    <div>{{ __('referrals.search_age', ['age' => $identity['age']]) }}</div>
                @endif
            </td>
            <td>
                {{ __('referrals.priorities.' . ($referral['priority'] ?? 'unknown')) }}
            </td>
            <td>{{ $programName }}</td>
            @foreach (['status' => $status, 'state' => $programStatus] as $badgeColumn => $badgeStatus)
                <td class="{{ $badgeColumn === 'state' ? 'text-center!' : '' }}">
                    @if ($badgeStatus !== '')
                        <span class="{{ $badgeClasses[$badgeStatus] ?? 'badge-dark' }} me-0! text-center leading-tight {{ $badgeStatus === 'entered_in_error' && $badgeColumn === 'status' ? 'inline-block max-w-full break-normal!' : 'inline-flex items-center justify-center whitespace-nowrap!' }}">
                            {{ ($badgeColumn === 'state' ? $stateLabels : $statusLabels)[$badgeStatus] ?? $badgeStatus }}
                        </span>
                    @else
                        —
                    @endif
                </td>
            @endforeach
            <td>
                {{ $referral['requisition'] ?? ($referral['request_number'] ?? ($referral['id'] ?? '—')) }}
                @if ($referral['hasCompletion'] ?? false)
                    <button
                        type="button"
                        wire:click="checkReferralCompletion('{{ $referralId }}')"
                        wire:loading.attr="disabled"
                        class="text-link mt-2 text-xs"
                    >
                        {{ __('care-plan.submission_check') }}
                    </button>
                @endif
            </td>
            <td class="index-table-td-actions">
                @if ($hasActions)
                    @include('livewire.referral.parts.actions-dropdown')
                @else
                    <button
                        type="button"
                        data-referral-action
                        disabled
                        aria-label="{{ __('forms.view_details') }}"
                        class="hover:text-primary cursor-pointer"
                    >
                        @icon('eye', 'svg-hover-action w-6 h-6 text-gray-800 dark:text-gray-300')
                    </button>
                @endif
            </td>
        </tr>
    @endforeach
</x-tables.index>
