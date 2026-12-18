<div data-livewire-background-actions="toggleGroup">
    @if ($selectionMode)
        <div class="mb-8">
            <h3 class="modal-header mb-8 border-b-0! pb-0">{{ __('dictionaries.service_catalog.search_service') }}</h3>

            @include('livewire.dictionary.parts.service-catalog-filters')
        </div>
    @else
        <x-header-navigation class="breadcrumb-form">
            <x-slot name="title">{{ __('dictionaries.service_catalog.title') }}</x-slot>

            <x-slot name="navigation">
                @include('livewire.dictionary.parts.service-catalog-filters')
            </x-slot>
        </x-header-navigation>
    @endif

    <div wire:dirty.remove.block wire:target="filterCode, filterName" @class(['flow-root mt-8 pl-3.5', 'shift-content' => !$selectionMode,])>
        <div @class(['w-full', 'max-w-7xl' => !$selectionMode])>
            @if ($this->hasActiveFilters() && $services->isNotEmpty() && !$this->isExpandedByDefault)
                <p role="status" class="mb-4 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('dictionaries.service_catalog.too_many_results') }}
                </p>
            @endif

            <x-tables.index
                :paginator="$services"
                class="overflow-x-auto"
                :columns="[
                    ['label' => __('forms.name'), 'class' => 'w-[40%]'],
                    ['label' => __('dictionaries.service_catalog.allowed_for_en'), 'class' => 'w-[20%]'],
                    ['label' => __('forms.code'), 'class' => 'w-[20%]'],
                    ['label' => __('forms.status.label'), 'class' => 'w-[20%]'],
                    ...($selectionMode ? [['label' => __('forms.action'), 'class' => 'w-[10%] text-center']] : []),
                ]"
                wire:key="service-catalog-tree-{{ $this->getId() }}-{{ md5(json_encode([$filterCode, $filterName, $filterCategory, $filterServiceIsActive, $filterGroupIsActive, $filterRequestAllowed, $services->currentPage()])) }}"
            >
                @foreach ($services as $item)
                    @php
                        $itemId = $item['id'] ?? ('item-' . $loop->index);
                        $hasGroups = !empty($item['groups']);
                        $hasServices = !empty($item['services']);
                        $hasChildren = $hasGroups || $hasServices;
                    @endphp

                    {{-- Main category/service --}}
                    <tr wire:key="service-catalog-{{ $itemId }}">
                        <td class="index-table-td-primary">
                            <div class="flex items-start gap-3">
                                <div class="mt-1 w-6 shrink-0">
                                    @if ($hasChildren)
                                        <button
                                            type="button"
                                            wire:click="toggleGroup(@js($itemId))"
                                            wire:loading.attr="disabled"
                                            class="inline-block cursor-pointer rounded p-0.5 hover:bg-gray-100 dark:hover:bg-gray-700"
                                            aria-expanded="{{ $this->isExpanded($itemId) ? 'true' : 'false' }}"
                                        >
                                            <span @class(['inline-block', '-rotate-90' => !$this->isExpanded($itemId)])>
                                                @icon('chevron-down', 'w-4 h-4 text-gray-800 dark:text-white')
                                            </span>
                                        </button>
                                    @endif
                                </div>
                                <div class="flex flex-col">
                                    <span class="font-semibold">{{ $item['name'] ?? '' }}</span>
                                </div>
                            </div>
                        </td>
                        <td>
                            @if (!empty($item['request_allowed']))
                                <span class="text-lg font-semibold text-green-600">+</span>
                            @else
                                <span class="text-lg font-semibold text-red-600">-</span>
                            @endif
                        </td>
                        <td class="font-semibold">{{ $item['code'] ?? '-' }}</td>
                        <td>
                            @if (!empty($item['is_active']))
                                <span class="badge-green"> {{ __('forms.status.active') }} </span>
                            @else
                                <span class="badge-red"> {{ __('forms.status.non_active') }} </span>
                            @endif
                        </td>
                        @if ($selectionMode)
                            @include('livewire.dictionary.parts.service-group-selection', ['groupItem' => $item])
                        @endif
                    </tr>

                    {{-- Services directly under this item --}}
                    @if ($hasServices && $this->isExpanded($itemId))
                        @foreach ($item['services'] as $service)
                            <tr
                                wire:key="service-catalog-{{ $itemId }}-{{ $service['id'] }}"
                                class="bg-blue-50/50 dark:bg-blue-900/20"
                            >
                                <td class="index-table-td-primary">
                                    <div class="flex items-start gap-3">
                                        <div class="mt-1 ml-6 w-6 shrink-0">
                                            @icon('chevron-down', 'w-3 h-3 text-gray-400 mt-1 -rotate-90')
                                        </div>
                                        <div class="flex flex-col">
                                            <span>{{ $service['name'] ?? '' }}</span>
                                            @if (!empty($service['category']))
                                                <span class="mt-1 inline-block w-fit rounded bg-gray-100 px-1 text-xs text-gray-600 dark:bg-gray-700">
                                                    {{ $this->dictionaries['SERVICE_CATEGORY'][$service['category']] }}
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    @if (!empty($service['request_allowed']))
                                        <span class="text-lg font-semibold text-green-600">+</span>
                                    @else
                                        <span class="text-lg font-semibold text-red-600">-</span>
                                    @endif
                                </td>
                                <td class="font-semibold">{{ $service['code'] ?? '-' }}</td>
                                <td>
                                    @if (!empty($service['is_active']))
                                        <span class="badge-green"> {{ __('forms.status.active') }} </span>
                                    @else
                                        <span class="badge-red"> {{ __('forms.status.non_active') }} </span>
                                    @endif
                                </td>
                                @if ($selectionMode)
                                    <td class="text-center">
                                        @if (!empty($service['is_active']))
                                            <button
                                                type="button"
                                                wire:click="selectService(@js($service['id']))"
                                                class="inline-flex cursor-pointer items-center justify-center"
                                                title="{{ __('forms.select') }}"
                                            >
                                                @icon('plus-circle', 'w-6 h-6')
                                            </button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    @endif

                    {{-- Groups under this item --}}
                    @if ($hasGroups && $this->isExpanded($itemId))
                        @foreach ($item['groups'] as $group)
                            @php
                                $groupId = $group['id'] ?? ('group-' . $loop->parent->index . '-' . $loop->index);
                                $groupHasGroups = !empty($group['groups']);
                                $groupHasServices = !empty($group['services']);
                                $groupHasChildren = $groupHasGroups || $groupHasServices;
                            @endphp

                            {{-- Group row --}}
                            <tr
                                wire:key="service-catalog-{{ $itemId }}-{{ $groupId }}"
                                class="bg-gray-50/50 dark:bg-gray-800/50"
                            >
                                <td class="index-table-td-primary">
                                    <div class="flex items-start gap-3">
                                        <div class="mt-1 ml-6 w-6 shrink-0">
                                            @if ($groupHasChildren)
                                                <button
                                                    type="button"
                                                    wire:click="toggleGroup(@js($groupId))"
                                                    wire:loading.attr="disabled"
                                                    class="inline-block rounded p-0.5 hover:bg-gray-100 dark:hover:bg-gray-700"
                                                    aria-expanded="{{ $this->isExpanded($groupId) ? 'true' : 'false' }}"
                                                >
                                                    <span @class(['inline-block', '-rotate-90' => !$this->isExpanded($groupId)])>
                                                        @icon('chevron-down', 'w-4 h-4 text-gray-600 dark:text-gray-400')
                                                    </span>
                                                </button>
                                            @else
                                                @icon('chevron-down', 'w-3 h-3 text-gray-400 mt-1 -rotate-90')
                                            @endif
                                        </div>
                                        <div class="flex flex-col">
                                            <span class="font-medium">{{ $group['name'] ?? '' }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    @if (!empty($group['request_allowed']))
                                        <span class="text-lg font-semibold text-green-600">+</span>
                                    @else
                                        <span class="text-lg font-semibold text-red-600">-</span>
                                    @endif
                                </td>
                                <td class="font-semibold">{{ $group['code'] ?? '-' }}</td>
                                <td>
                                    @if (!empty($group['is_active']))
                                        <span class="badge-green"> {{ __('forms.status.active') }} </span>
                                    @else
                                        <span class="badge-red"> {{ __('forms.status.non_active') }} </span>
                                    @endif
                                </td>
                                @if ($selectionMode)
                                    @include('livewire.dictionary.parts.service-group-selection', ['groupItem' => $group])
                                @endif
                            </tr>

                            {{-- Subgroups --}}
                            @if ($groupHasGroups && $this->isExpanded($groupId))
                                @foreach ($group['groups'] as $subgroup)
                                    @php
                                        $subgroupId = $subgroup['id'] ?? ('subgroup-' . $loop->parent->parent->index . '-' . $loop->parent->index . '-' . $loop->index);
                                        $subgroupHasServices = !empty($subgroup['services']);
                                    @endphp

                                    {{-- Subgroup row --}}
                                    <tr
                                        wire:key="service-catalog-{{ $itemId }}-{{ $groupId }}-{{ $subgroupId }}"
                                        class="bg-yellow-50/50 dark:bg-yellow-900/20"
                                    >
                                        <td class="index-table-td-primary">
                                            <div class="flex items-start gap-3">
                                                <div class="mt-1 ml-12 w-6 shrink-0">
                                                    @if ($subgroupHasServices)
                                                        <button
                                                            type="button"
                                                            wire:click="toggleGroup(@js($subgroupId))"
                                                            wire:loading.attr="disabled"
                                                            class="inline-block rounded p-0.5 hover:bg-gray-100 dark:hover:bg-gray-700"
                                                            aria-expanded="{{ $this->isExpanded($subgroupId) ? 'true' : 'false' }}"
                                                        >
                                                            <span @class(['inline-block', '-rotate-90' => !$this->isExpanded($subgroupId)])>
                                                                @icon('chevron-down', 'w-4 h-4 text-gray-600 dark:text-gray-400')
                                                            </span>
                                                        </button>
                                                    @else
                                                        @icon('chevron-down', 'w-3 h-3 text-gray-400 mt-1 -rotate-90')
                                                    @endif
                                                </div>
                                                <div class="flex flex-col">
                                                    <span>{{ $subgroup['name'] ?? '' }}</span>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            @if (!empty($subgroup['request_allowed']))
                                                <span class="text-lg font-semibold text-green-600">+</span>
                                            @else
                                                <span class="text-lg font-semibold text-red-600">-</span>
                                            @endif
                                        </td>
                                        <td class="font-semibold">
                                            {{ $subgroup['code'] ?? '-' }}
                                        </td>
                                        <td>
                                            @if (!empty($subgroup['is_active']))
                                                <span class="badge-green">
                                                    {{ __('forms.status.active') }}
                                                </span>
                                            @else
                                                <span class="badge-red">
                                                    {{ __('forms.status.non_active') }}
                                                </span>
                                            @endif
                                        </td>
                                        @if ($selectionMode)
                                            @include('livewire.dictionary.parts.service-group-selection', ['groupItem' => $subgroup])
                                        @endif
                                    </tr>

                                    {{-- Services under subgroup --}}
                                    @if ($subgroupHasServices && $this->isExpanded($subgroupId))
                                        @foreach ($subgroup['services'] as $service)
                                            <tr
                                                wire:key="service-catalog-{{ $itemId }}-{{ $groupId }}-{{ $subgroupId }}-{{ $service['id'] }}"
                                                class="bg-green-50/50 dark:bg-green-900/20"
                                            >
                                                <td class="index-table-td-primary">
                                                    <div class="flex items-start gap-3">
                                                        <div class="mt-1 ml-18 w-6 shrink-0">
                                                            @icon('chevron-down', 'w-3 h-3 text-gray-400 mt-1 -rotate-90')
                                                        </div>
                                                        <div class="flex flex-col">
                                                            <span>{{ $service['name'] ?? '' }}</span>
                                                            @if (!empty($service['category']))
                                                                <span class="mt-1 inline-block w-fit rounded bg-gray-100 px-1 text-xs text-gray-600 dark:bg-gray-700">
                                                                    {{ $this->dictionaries['SERVICE_CATEGORY'][$service['category']] }}
                                                                </span>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    @if (!empty($service['request_allowed']))
                                                        <span class="text-lg font-semibold text-green-600">+</span>
                                                    @else
                                                        <span class="text-lg font-semibold text-red-600">-</span>
                                                    @endif
                                                </td>
                                                <td class="font-semibold">
                                                    {{ $service['code'] ?? '-' }}
                                                </td>
                                                <td>
                                                    @if (!empty($service['is_active']))
                                                        <span class="badge-green">
                                                            {{ __('forms.status.active') }}
                                                        </span>
                                                    @else
                                                        <span class="badge-red">
                                                            {{ __('forms.status.non_active') }}
                                                        </span>
                                                    @endif
                                                </td>
                                                @if ($selectionMode)
                                                    <td class="text-center">
                                                        @if (!empty($service['is_active']))
                                                            <button
                                                                type="button"
                                                                wire:click="selectService(@js($service['id']))"
                                                                class="inline-flex cursor-pointer items-center justify-center"
                                                                title="{{ __('forms.select') }}"
                                                            >
                                                                @icon('plus-circle', 'w-6 h-6')
                                                            </button>
                                                        @endif
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    @endif
                                @endforeach
                            @endif

                            {{-- Services directly under group --}}
                            @if ($groupHasServices && !$groupHasGroups && $this->isExpanded($groupId))
                                @foreach ($group['services'] as $service)
                                    <tr
                                        wire:key="service-catalog-{{ $itemId }}-{{ $groupId }}-{{ $service['id'] }}"
                                        class="bg-green-50/50 dark:bg-green-900/20"
                                    >
                                        <td class="index-table-td-primary">
                                            <div class="flex items-start gap-3">
                                                <div class="mt-1 ml-12 w-6 shrink-0">
                                                    @icon('chevron-down', 'w-3 h-3 text-gray-400 mt-1 -rotate-90')
                                                </div>
                                                <div class="flex flex-col">
                                                    <span>{{ $service['name'] ?? '' }}</span>
                                                    @if (!empty($service['category']))
                                                        <span class="mt-1 inline-block w-fit rounded bg-gray-100 px-1 text-xs text-gray-600 dark:bg-gray-700">
                                                            {{ $this->dictionaries['SERVICE_CATEGORY'][$service['category']] }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            @if (!empty($service['request_allowed']))
                                                <span class="text-lg font-semibold text-green-600">+</span>
                                            @else
                                                <span class="text-lg font-semibold text-red-600">-</span>
                                            @endif
                                        </td>
                                        <td class="font-semibold">
                                            {{ $service['code'] ?? '-' }}
                                        </td>
                                        <td>
                                            @if (!empty($service['is_active']))
                                                <span class="badge-green">
                                                    {{ __('forms.status.active') }}
                                                </span>
                                            @else
                                                <span class="badge-red">
                                                    {{ __('forms.status.non_active') }}
                                                </span>
                                            @endif
                                        </td>
                                        @if ($selectionMode)
                                            <td class="text-center">
                                                @if (!empty($service['is_active']))
                                                    <button
                                                        type="button"
                                                        wire:click="selectService(@js($service['id']))"
                                                        class="inline-flex cursor-pointer items-center justify-center"
                                                        title="{{ __('forms.select') }}"
                                                    >
                                                        @icon('plus-circle', 'w-6 h-6')
                                                    </button>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            @endif
                        @endforeach
                    @endif
                @endforeach
            </x-tables.index>

            @if ($services->isEmpty())
                <x-nothing-found class="shift-content mx-auto! mt-8" maxWidth="" />
            @endif
        </div>
    </div>

    <livewire:components.x-message :key="time()" />
</div>
