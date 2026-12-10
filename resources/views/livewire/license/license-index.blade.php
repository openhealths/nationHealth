@use('App\Enums\License\Type')
@use('App\Models\License')

<div>
    <x-header-navigation class="items-start" x-data="{ showFilter: false }">
        <x-slot name="title">{{ __('forms.licenses') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
            @can('create', License::class)
                <x-buttons.create :href="route('license.create', [legalEntity()])">
                    {{ __('licenses.create') }}
                </x-buttons.create>
            @endcan

            @can('sync', License::class)
                <button wire:click="sync" class="button-sync flex items-center gap-2">
                    @icon('refresh', 'w-4 h-4')
                    {{ __('forms.synchronise_with_eHealth') }}
                </button>
            @endcan
        </div>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5" wire:key="{{ time() }}">
        <div class="max-w-7xl">
            @if ($licenses->isNotEmpty())
                <x-tables.index
                    :paginator="$licenses"
                    :columns="[
                        ['label' => __('licenses.type.label'), 'class' => 'w-1/4'],
                        ['label' => __('licenses.active_from_date_label'), 'class' => 'w-[15%]'],
                        ['label' => __('licenses.expiry_date_label'), 'class' => 'w-[15%]'],
                        ['label' => __('licenses.activity'), 'class' => 'w-1/4'],
                        ['label' => __('licenses.kind'), 'class' => 'w-[14%]'],
                        ['label' => __('forms.action'), 'class' => 'w-[6%]'],
                    ]"
                >
                    @foreach ($licenses as $license)
                        <tr>
                            <td>{{ $license->type->label() }}</td>
                            <td>{{ $license->activeFromDate }}</td>
                            <td>{{ $license->expiryDate }}</td>
                            <td>{{ $license->whatLicensed }}</td>
                            <td>
                                @if ($license->isPrimary)
                                    <span class="badge-green">{{ __('licenses.primary') }}</span>
                                @else
                                    <span class="badge-yellow">{{ __('licenses.not_primary') }}</span>
                                @endif
                            </td>
                            <td class="index-table-td-actions">
                                @if ($license->isPrimary)
                                    @can('view', $license)
                                        <a
                                            href="{{ route('license.view', [legalEntity(), $license->id]) }}"
                                            title="{{ __('forms.view') }}"
                                        >
                                            @icon('eye', 'w-5 h-5 text-gray-600 hover:text-blue-600')
                                        </a>
                                    @endcan
                                @else
                                    <div x-data="{ open: false }" class="relative inline-block text-left">
                                        <button
                                            @click="open = ! open"
                                            @click.outside="open = false"
                                            class="cursor-pointer text-gray-500 hover:text-gray-800 focus:outline-none dark:hover:text-white"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                        </button>

                                        <div
                                            x-show="open"
                                            x-cloak
                                            x-transition
                                            class="ring-opacity-5 absolute right-0 z-10 mt-2 w-40 origin-top-right rounded-md bg-white shadow-lg ring-1 ring-black focus:outline-none dark:bg-gray-700"
                                        >
                                            <div class="py-1">
                                                @can('view', $license)
                                                    <a
                                                        href="{{ route('license.view', [legalEntity(), $license->id]) }}"
                                                        class="flex items-center gap-2 px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-600"
                                                    >
                                                        @icon('eye', 'w-5 h-5 text-gray-600')
                                                        {{ __('forms.view') }}
                                                    </a>
                                                @endcan

                                                @can('update', $license)
                                                    <a
                                                        href="{{ route('license.edit', [legalEntity(), $license->id]) }}"
                                                        class="flex items-center gap-2 px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-600"
                                                    >
                                                        @icon('edit', 'w-5 h-5 text-gray-600')
                                                        {{ __('forms.update') }}
                                                    </a>
                                                @endcan
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif
        </div>

        <livewire:components.x-message :key="time()" />
    </div>
</div>
