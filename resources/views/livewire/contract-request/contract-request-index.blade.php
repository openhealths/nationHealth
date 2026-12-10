@use(App\Models\LegalEntity)
@use('App\Models\Contracts\ContractRequest')
@use('App\Enums\Contract\ContractRequestStatus')
@use('App\Enums\Contract\Type')

<div>
    <livewire:components.x-message :key="time()" />

    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('contracts.contract_requests') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
            @can('createCapitation', ContractRequest::class)
                <x-buttons.create
                    :href="route('contract-request.capitation.create', [legalEntity()])"
                    wire:navigate
                    class="whitespace-nowrap"
                >
                    {{ __('contracts.new') }} ({{ __('contracts.capitation') }})
                </x-buttons.create>
            @endcan

            @can('createReimbursement', ContractRequest::class)
                @if (legalEntity()?->type?->name === LegalEntity::TYPE_PHARMACY)
                    <x-buttons.create
                        :href="route('contract-request.reimbursement.create', [legalEntity()])"
                        wire:navigate
                        class="whitespace-nowrap"
                    >
                        {{ __('contracts.new') }} ({{ __('contracts.reimbursement') }})
                    </x-buttons.create>
                @endif
            @endcan

            @can('sync', ContractRequest::class)
                <button wire:click="sync" type="button" class="button-sync flex items-center gap-2 whitespace-nowrap">
                    @icon('refresh', 'w-4 h-4')
                    {{ __('forms.synchronise_with_eHealth') }}
                </button>
            @endcan
        </div>

        <x-slot name="navigation">
            <div class="-my-4 flex max-w-2xl flex-col gap-4">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="form-group group relative col-span-1 w-full">
                        @icon('search-outline', 'svg-input')
                        <input
                            wire:model="search"
                            type="text"
                            id="contractRequestSearch"
                            placeholder=" "
                            class="input peer"
                            autocomplete="off"
                            wire:keydown.enter="applyFilters"
                        />
                        <label for="contractRequestSearch" class="label"> {{ __('contracts.search_contract') }} </label>
                        <button
                            type="button"
                            class="absolute inset-y-0 end-0 flex items-center pe-1 text-gray-400 hover:text-gray-600"
                            x-show="$wire.search"
                            @click="$wire.set('search', '')"
                        >
                            @icon('close', 'w-4 h-4')
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-forms.multiselect
                        wire:key="contract-request-status-filter-{{ $filterVersion }}"
                        bind="pendingStatusFilter"
                        :options="ContractRequestStatus::options()"
                        label="{{ __('contracts.status_label') }}"
                        placeholder="{{ __('forms.all') }}"
                    />

                    <x-forms.multiselect
                        wire:key="contract-request-type-filter-{{ $filterVersion }}"
                        bind="pendingTypeFilter"
                        :options="Type::options()"
                        label="{{ __('contracts.type_label') }}"
                        placeholder="{{ __('forms.all') }}"
                    />
                </div>

                <div class="mt-2 flex w-full flex-col gap-2 sm:flex-row">
                    <button
                        type="button"
                        wire:click="applyFilters"
                        class="button-primary flex w-full items-center justify-center gap-2 sm:w-auto"
                    >
                        @icon('search', 'w-4 h-4')
                        <span>{{ __('forms.search') }}</span>
                    </button>
                    <button type="button" wire:click="resetFilters" class="button-primary-outline-red w-full sm:w-auto">
                        {{ __('forms.reset_all_filters') }}
                    </button>
                </div>
            </div>
        </x-slot>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-screen-xl">
            @if ($contracts->isNotEmpty())
                <x-tables.index
                    :paginator="$contracts"
                    :columns="[
                        ['label' => __('contracts.number_label')],
                        ['label' => __('contracts.type_label')],
                        ['label' => __('contracts.period')],
                        ['label' => __('contracts.date_added')],
                        ['label' => __('contracts.status_label')],
                        ['label' => __('contracts.status_reason_label')],
                        ['label' => '', 'class' => 'w-[10%]'],
                    ]"
                >
                    @foreach ($contracts as $item)
                        <tr wire:key="contract-{{ $item->uuid }}">
                            <td>
                                <div class="text-sm font-medium text-gray-900 dark:text-gray-100">
                                    {{ $item->contract_number ?: __('contracts.missing') }}
                                </div>
                            </td>
                            <td>
                                <span class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900 dark:text-green-300">
                                    {{ Type::resolveLabel($item->type) }}
                                </span>
                            </td>
                            <td class="text-sm text-gray-500 dark:text-gray-400">
                                @php
                                    $listStart = $item->start_date?->format(config('app.date_format'))
                                        ?: formatDisplayDate(data_get($item->data, 'start_date'));
                                    $listEnd = $item->end_date?->format(config('app.date_format'))
                                        ?: formatDisplayDate(data_get($item->data, 'end_date'));
                                @endphp
                                {{ $listStart && $listEnd ? "{$listStart} - {$listEnd}" : ($listStart ?: $listEnd ?: '-') }}
                            </td>
                            <td class="text-sm text-gray-500 dark:text-gray-400">
                                {{
                                    $item->inserted_at?->format(config('app.date_format'))
                                    ?? formatDisplayDate(data_get($item->data, 'inserted_at'))
                                    ?: '-'
                                }}
                            </td>
                            <td>
                                <x-status-badge :status="$item->status" />
                            </td>
                            <td
                                class="text-sm text-gray-500 dark:text-gray-400"
                                title="{{ $item->status_reason ?? data_get($item->data, 'status_reason') }}"
                            >
                                {{ ($item->status_reason ?: data_get($item->data, 'status_reason')) ?: '-' }}
                            </td>

                            <td class="index-table-td-actions">
                                <div class="relative flex justify-center">
                                    {{-- Alpine.js dropdown logic --}}
                                    <div
                                        x-data="{
                                            open: false,
                                            toggle() {
                                                if (this.open) return this.close();
                                                this.$refs.button.focus();
                                                this.open = true;
                                            },
                                            close(focusAfter) {
                                                if (! this.open) return;
                                                this.open = false;
                                                focusAfter && focusAfter.focus();
                                            },
                                        }"
                                        @keydown.escape.prevent.stop="close($refs.button)"
                                        @focusin.window="! $refs.panel.contains($event.target) && close()"
                                        x-id="['dropdown-button']"
                                        class="relative"
                                    >
                                        <button
                                            @click="toggle()"
                                            x-ref="button"
                                            :aria-expanded="open"
                                            :aria-controls="$id('dropdown-button')"
                                            type="button"
                                            class="hover:text-primary cursor-pointer outline-none"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                        </button>

                                        <div
                                            x-show="open"
                                            x-cloak
                                            x-ref="panel"
                                            x-transition.origin.top.left
                                            @click.outside="close($refs.button)"
                                            :id="$id('dropdown-button')"
                                            class="absolute right-0 z-50 mt-2 w-44 rounded-md border border-gray-100 bg-white shadow-md dark:border-gray-700 dark:bg-gray-800"
                                        >
                                            {{-- View action with fixed route parameters --}}
                                            <a
                                                href="{{ route('contract-request.show', ['legalEntity' => legalEntity(), 'contractRequest' => $item->id]) }}"
                                                wire:navigate
                                                class="flex w-full items-center gap-2 rounded-md px-4 py-2.5 text-left text-sm text-gray-600 transition-colors hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-700"
                                            >
                                                @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                {{ __('contracts.view') }}
                                            </a>
                                        </div>
                                    </div>
                                </div>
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
