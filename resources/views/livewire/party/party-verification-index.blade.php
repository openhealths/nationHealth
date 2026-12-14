@use(App\Enums\Party\VerificationDirection)
@use(App\Enums\Party\VerificationStatus)
@use(App\Models\Relations\Party)

<div>
    <x-header-navigation class="items-start">
        <x-slot name="title">
            {{ __('party_verification.verification_list') }}
        </x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-1 self-start">
            @can('syncVerification', Party::class)
                <x-buttons.sync wire:click="sync" :disabled="$isSyncing" />
                @if ($canDetailsSync && !$canBulkSync)
                    <p class="max-w-md text-sm text-gray-500">
                        {{ __('party_verification.messages.sync_details_hint') }}
                    </p>
                @endif
            @endcan
        </div>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-7xl">
            {{-- Filter Section --}}
            <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
                <div class="w-full lg:w-96">
                    <div class="form-group group">
                        <select
                            wire:model.live="dracsDeathStatus"
                            id="dracsDeathStatus"
                            class="input-select peer px-4 py-2"
                        >
                            <option value="">
                                {{ __('forms.all') }}
                            </option>
                            @foreach (VerificationStatus::DRACS_DEATH_FILTER_OPTIONS as $filterStatus)
                                <option value="{{ $filterStatus->value }}">
                                    {{ $dictionaries[VerificationStatus::DICTIONARY][$filterStatus->value] ?? $filterStatus->label() }}
                                </option>
                            @endforeach
                        </select>
                        <label for="dracsDeathStatus" class="label">
                            {{ __('forms.dracs_status') }}
                        </label>
                    </div>
                </div>
            </div>

            @if ($verifications->isNotEmpty())
                @php
                    $directions = VerificationDirection::cases();
                    $statusCellClasses = '*:inline-block *:max-w-24 *:me-0! *:px-1.5! *:text-center *:text-balance *:whitespace-normal!';
                @endphp

                <x-tables.index
                    :columns="[
                        ['label' => __('forms.employee'), 'class' => 'w-1/6'],
                        ['label' => __('party_verification.status')],
                        ...array_map(fn (VerificationDirection $direction) => ['label' => $direction->label()], $directions),
                        ['label' => __('forms.actions'), 'class' => 'w-12 text-center'],
                    ]"
                    :paginator="$verifications"
                    class="overflow-x-auto"
                    table-class="min-w-3xl! table-fixed! [&_th]:px-2! [&_td]:px-2!"
                >
                    @foreach ($verifications as $item)
                        <tr wire:key="verif-{{ $item['party_id'] }}">
                            <td class="index-table-td-primary">
                                {{ $item['party_name'] }}
                                <div class="mt-1 text-xs font-normal text-gray-500 dark:text-gray-400">
                                    {{ __('forms.ehealth_id') }}: {{ $item['party_id'] }}
                                </div>
                            </td>
                            <td class="{{ $statusCellClasses }}">
                                <x-verification-status-badge
                                    :status="$item['verification_status']"
                                    :label="$dictionaries[VerificationStatus::DICTIONARY][$item['verification_status']] ?? null"
                                />
                            </td>
                            @if (empty($item['details']))
                                <td colspan="{{ count($directions) }}">
                                    {{ __('party_verification.messages.directions_not_synced') }}
                                </td>
                            @else
                                @foreach ($directions as $direction)
                                    @php
                                        $directionStatus = $item['details'][$direction->value]['verification_status'] ?? null;
                                    @endphp
                                    <td class="{{ $statusCellClasses }}">
                                        <x-verification-status-badge
                                            :status="$directionStatus"
                                            :label="$dictionaries[VerificationStatus::DICTIONARY][$directionStatus] ?? null"
                                        />
                                    </td>
                                @endforeach
                            @endif
                            <td class="index-table-td-actions">
                                @if ($item['local_id'])
                                    <x-patient.record-actions
                                        :href="route('party.verification.show', ['legalEntity' => $legalEntity->id, 'party' => $item['local_id']])"
                                    />
                                @else
                                    <span title="{{ __('forms.party_not_found_locally') }}">
                                        —
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif
        </div>
    </div>
</div>
