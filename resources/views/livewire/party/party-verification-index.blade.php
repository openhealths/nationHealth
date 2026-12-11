@use(App\Enums\Party\VerificationDirection)
@use(App\Enums\Party\VerificationStatus)
@use(App\Models\Relations\Party)

<div>
    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('party_verification.verification_list') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-1 self-start">
            @can('syncVerification', Party::class)
                <button
                    type="button"
                    wire:click="{{ !$isSyncing ? 'sync' : '' }}"
                    @disabled($isSyncing)
                    class="{{ $isSyncing ? 'button-sync-disabled' : 'button-sync' }} flex items-center gap-2 whitespace-nowrap"
                >
                    @icon('refresh', 'w-4 h-4')
                    {{ __('forms.synchronise_with_eHealth') }}
                </button>
                @if ($canDetailsSync && ! $canBulkSync)
                    <p class="max-w-md text-sm text-gray-500">{{ __('party_verification.messages.sync_details_hint') }}</p>
                @endif
            @endcan
        </div>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-screen-xl">
            {{-- Filter Section --}}
            <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
                <div class="w-full lg:w-96">
                    <div class="form-group group">
                        <select
                            wire:model.live="dracsDeathStatus"
                            id="dracsDeathStatus"
                            class="input-select peer px-4 py-2"
                        >
                            <option value="">{{ __('forms.all') }}</option>
                            @foreach (VerificationStatus::DRACS_DEATH_FILTER_OPTIONS as $filterStatus)
                                <option value="{{ $filterStatus->value }}">
                                    {{ $dictionaries[VerificationStatus::DICTIONARY][$filterStatus->value] ?? $filterStatus->label() }}
                                </option>
                            @endforeach
                        </select>
                        <label
                            for="dracsDeathStatus"
                            class="label"
                        >{{ __('forms.dracs_status') }}</label>
                    </div>
                </div>
            </div>

            @forelse ($verifications as $item)
                <fieldset
                    wire:key="verif-{{ $item['party_id'] }}"
                    class="mt-6 mb-8 min-w-0 max-w-6xl rounded-lg border border-gray-200 p-4 shadow sm:p-8 sm:pb-10 dark:border-gray-700 dark:bg-gray-800"
                >
                    <legend class="legend">{{ $item['party_name'] }}</legend>

                    <div class="mt-2 flex flex-wrap items-center gap-x-6 gap-y-2 pb-4 text-sm text-gray-500">
                        <span class="flex items-center gap-1.5 font-medium text-gray-700 dark:text-gray-300">
                            @icon('file-lines', 'w-5 h-5 text-gray-800 dark:text-white')
                            <span>{{ __('forms.ehealth_id') }}: {{ $item['party_id'] }}</span>
                        </span>
                        <span class="flex items-center gap-1.5 font-medium text-gray-700 dark:text-gray-300">
                            <span>{{ __('party_verification.status') }}:</span>
                            <x-verification-status-badge
                                :status="$item['verification_status']"
                                :label="$dictionaries[VerificationStatus::DICTIONARY][$item['verification_status']] ?? null"
                            />
                        </span>
                    </div>

                    <div class="mt-4 flow-root overflow-x-auto">
                        <table class="table-input w-full table-auto">
                            <thead class="thead-input">
                                <tr>
                                    @foreach (VerificationDirection::cases() as $direction)
                                        <th
                                            scope="col"
                                            class="th-input text-left text-xs font-bold tracking-wider text-gray-500 uppercase"
                                        >
                                            {{ $direction->label() }}
                                        </th>
                                    @endforeach
                                    <th scope="col" class="th-input w-px text-center">
                                        {{ __('forms.actions') }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    @foreach (VerificationDirection::cases() as $direction)
                                        <td class="td-input align-middle whitespace-nowrap">
                                            @php
                                                $directionStatus = $item['details'][$direction->value]['verification_status'] ?? '-';
                                            @endphp
                                            <x-verification-status-badge
                                                :status="$directionStatus"
                                                :label="$dictionaries[VerificationStatus::DICTIONARY][$directionStatus] ?? null"
                                            />
                                        </td>
                                    @endforeach
                                    <td class="td-input text-center align-middle">
                                        @if ($item['local_id'])
                                            <x-patient.record-actions
                                                :href="route('party.verification.show', ['legalEntity' => $legalEntity->id, 'party' => $item['local_id']])"
                                            />
                                        @else
                                            <span title="{{ __('forms.party_not_found_locally') }}">—</span>
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    @if (empty($item['details']))
                        <p class="mt-3 text-sm text-gray-500">{{ __('party_verification.messages.directions_not_synced') }}</p>
                    @endif
                </fieldset>
            @empty
                <x-nothing-found />
            @endforelse

            @if ($verifications->hasPages())
                <div class="mt-8 max-w-6xl">{{ $verifications->links() }}</div>
            @endif
        </div>
    </div>
</div>
