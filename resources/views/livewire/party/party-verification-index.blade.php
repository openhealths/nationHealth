@use(App\Enums\Party\VerificationDirection)
@use(App\Enums\Party\VerificationStatus)

<div>
    <x-header-navigation class="items-start [&_.breadcrumb]:mb-7">
        <x-slot name="title">
            {{ __('party_verification.verification_list') }}
        </x-slot>

        <x-slot name="navigation">
            <div class="flex flex-col pt-2">
                <div class="form-row-3">
                    <div class="form-group group">
                        <select wire:model.live="verificationStatus" id="verificationStatus" class="input-select peer" required>
                            @foreach (VerificationStatus::LIST_FILTER_OPTIONS as $filterStatus)
                                <option value="{{ $filterStatus->value }}">
                                    {{ $dictionaries[VerificationStatus::DICTIONARY][$filterStatus->value] ?? $filterStatus->label() }}
                                </option>
                            @endforeach
                        </select>
                        <label for="verificationStatus" class="label">{{ __('party_verification.status') }}</label>
                    </div>

                    <div class="form-group group">
                        <select wire:model.live="divisionId" id="divisionId" class="input-select peer">
                            <option value="">{{ __('forms.all') }}</option>
                            @foreach ($divisions as $division)
                                <option value="{{ $division['uuid'] }}">{{ $division['name'] }}</option>
                            @endforeach
                        </select>
                        <label for="divisionId" class="label">{{ __('forms.division_name') }}</label>
                    </div>

                    <div class="form-group group">
                        <select wire:model.live="employeeStatus" id="employeeStatus" class="input-select peer">
                            <option value="">{{ __('forms.all') }}</option>
                            @foreach ($this->employeeStatusOptions() as $statusValue => $statusLabel)
                                <option value="{{ $statusValue }}">{{ $statusLabel }}</option>
                            @endforeach
                        </select>
                        <label for="employeeStatus" class="label">{{ __('employees.position_status') }}</label>
                    </div>
                </div>
            </div>
        </x-slot>
    </x-header-navigation>

    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-7xl">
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
                    table-class="min-w-3xl! table-auto!"
                >
                    @foreach ($verifications as $item)
                        <tr wire:key="verif-{{ $item['employee_id'] }}">
                            <td class="index-table-td-primary">
                                @if ($item['local_id'])
                                    <div class="mb-1">
                                        {{ $item['party_name'] }}
                                    </div>
                                @endif
                                <x-copy-id
                                    :value="$item['party_id']"
                                    :label="__('party_verification.copy_party_id')"
                                />
                            </td>
                            <td class="{{ $statusCellClasses }}">
                                <x-verification-status-badge
                                    :status="$item['verification_status']"
                                    :label="$dictionaries[VerificationStatus::DICTIONARY][$item['verification_status']] ?? null"
                                />
                            </td>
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
