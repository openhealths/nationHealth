@use('App\Enums\Employee\RequestStatus')
@use('App\Enums\JobStatus')

<div>
    @php
        $permissions = $this->indexPermissions;
    @endphp

    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('forms.application_register') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
            <button
                wire:click="{{ !$this->isSync ? 'sync' : '' }}"
                wire:loading.attr="disabled"
                class="{{ $this->isSync ? 'button-sync-disabled' : 'button-sync' }} flex items-center gap-2 whitespace-nowrap"
                {{ $this->isSync ? 'disabled' : '' }}
            >
                <span wire:loading.remove wire:target="sync">@icon('refresh', 'w-4 h-4')</span>
                <span wire:loading wire:target="sync" class="animate-spin">@icon('refresh', 'w-4 h-4')</span>
                <span>{{ ($syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value) ? __('forms.sync_retry') : __('forms.sync_all') }}</span>
            </button>
        </div>

        <x-slot name="navigation">
            <form wire:submit.prevent="applyFilters" class="-my-4 flex flex-col">
                <div class="form-row-4">
                    <div class="form-group group">
                        <input type="text" wire:model.defer="search" class="input peer" placeholder=" " autocomplete="off" />
                        <label class="label">{{ __('forms.search_name') }}</label>
                    </div>

                    <div class="form-group group">
                        <select wire:model.defer="status" class="input-select peer">
                            <option value="">Всі статуси</option>
                            @foreach ($statuses as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <label class="label">Статус</label>
                    </div>
                </div>

                <div class="mt-6 mb-9 flex w-full flex-col gap-2 sm:flex-row">
                    <button type="submit" class="button-primary flex items-center gap-2">
                        @icon('search', 'w-4 h-4')
                        <span>{{ __('forms.search') }}</span>
                    </button>

                    <button type="button" wire:click="resetFilters" class="button-primary-outline-red">
                        {{ __('forms.reset_all_filters') }}
                    </button>
                </div>
            </form>
        </x-slot>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-screen-xl">
            @if ($requests->isNotEmpty())
                <div class="index-table-wrapper">
                    <table class="index-table">
                        <thead class="index-table-thead">
                            <tr>
                                <th class="index-table-th w-[12%]">{{ __('forms.request_id') }}</th>
                                <th class="index-table-th w-[20%]">{{ __('forms.full_name') }}</th>
                                <th class="index-table-th w-[15%]">{{ __('forms.role') }}</th>
                                <th class="index-table-th w-[14%]">{{ __('forms.division') }}</th>
                                <th class="index-table-th w-[13%]">{{ __('forms.inserted_at') }}</th>
                                <th class="index-table-th w-[16%]">{{ __('forms.status.label') }}</th>
                                <th class="index-table-th w-[10%]">{{ __('forms.action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($requests as $request)
                                <tr class="index-table-tr" wire:key="employee-request-row-{{ $request->id }}">
                                    <td class="index-table-td">
                                        <span class="font-mono text-xs" title="{{ $request->uuid ?? $request->id }}">
                                            {{ $request->uuid ?? $request->id }}
                                        </span>
                                    </td>
                                    <td class="index-table-td-primary">
                                        @php
                                            $data = $request->revision->data ?? [];
                                            $partyData = $data['party'] ?? [];
                                            $fullName = trim(($partyData['last_name'] ?? '') . ' ' . ($partyData['first_name'] ?? '') . ' ' . ($partyData['second_name'] ?? ''));
                                        @endphp
                                        <span title="{{ $fullName }}">{{ $fullName ?: 'N/A' }}</span>
                                    </td>

                                    <td class="index-table-td">
                                        @php
                                            $posCode = $data['employee_request_data']['position'] ?? ($data['position'] ?? null);
                                            $posName = $dictionaries['POSITION'][$posCode] ?? $posCode;
                                        @endphp
                                        <span title="{{ $posName }}">{{ $posName ?: 'N/A' }}</span>
                                    </td>

                                    <td class="index-table-td">
                                        <span title="{{ $request->division->name ?? '' }}">
                                            {{ $request->division->name ?? 'N/A' }}
                                        </span>
                                    </td>

                                    <td class="index-table-td">
                                        {{ ($request->inserted_at ?? $request->created_at)?->format('d.m.Y H:i') ?? '-' }}
                                    </td>

                                    <td class="index-table-td whitespace-nowrap">
                                        @if ($request->isLocalDraft())
                                            <span class="badge-red inline-block whitespace-nowrap">{{ __('forms.status.draft') }}</span>
                                        @elseif ($request->isPendingEhealth())
                                            <span class="{{ $request->status->color() }} inline-block whitespace-nowrap">{{ $statuses[RequestStatus::NEW->value] }}</span>
                                        @elseif ($request->status)
                                            <span class="{{ $request->status->color() }} inline-block whitespace-nowrap">{{ $statuses[$request->status->value] ?? $request->status->label() }}</span>
                                        @endif
                                    </td>

                                    <td class="index-table-td-actions">
                                        @include('livewire.employee.parts.actions-dropdown', [
                                                                                                                        'position' => $request,
                                                                                                                        'permissions' => $permissions
                                                                                                                    ])
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <x-nothing-found />
            @endif

            @if ($requests->isNotEmpty())
                <div class="pagination">{{ $requests->links() }}</div>
            @endif
        </div>
    </div>

    @include('livewire.employee.parts.modals.delete-draft-modal')

    <x-forms.loading wire:target="sync" />
</div>
