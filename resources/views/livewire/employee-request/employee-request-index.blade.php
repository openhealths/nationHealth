@use('App\Enums\JobStatus')
@use('App\Models\Employee\Employee')

<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    @php
        $permissions = $this->indexPermissions;
        $fields = [
            'search' => __('employees.registry.employee_name'),
            'requestId' => __('employees.registry.request_id'),
        ];
        $breadcrumbs = [
            ['label' => __('forms.home'), 'url' => route('dashboard', [legalEntity()])],
            [
                'label' => __('forms.employees'),
                'url' => auth()->user()->can('viewAny', Employee::class) ? route('employee.index', [legalEntity()]) : null,
            ],
            ['label' => __('forms.application_register')],
        ];
    @endphp

    <x-header-navigation
        class="items-start"
        :title="__('employees.registry.title')"
        :breadcrumbs="$breadcrumbs"
    >
        <x-buttons.sync
            wire:click="sync"
            wire:loading.attr="disabled"
            :disabled="$this->isSync"
            :retry="$syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value"
        />

        <x-slot name="navigation">
            <form
                x-data="{
                    search: $wire.search,
                    requestId: $wire.requestId,

                    applyFilters() {
                        this.$wire.$set('search', this.search.trim(), false);
                        this.$wire.$set('requestId', this.requestId.trim(), false);
                        return this.$wire.resetPage();
                    },

                    resetFilters() {
                        this.search = '';
                        this.requestId = '';
                        this.$wire.$set('status', '', false);
                        return this.applyFilters();
                    }
                }"
                @submit.prevent="applyFilters()"
            >
                <div class="form-row-3 items-end">
                    @foreach ($fields as $field => $label)
                        <div class="form-group group" x-data>
                            <input
                                id="registry-{{ $field }}"
                                x-ref="input"
                                type="text"
                                x-model="{{ $field }}"
                                class="input peer pr-8!"
                                placeholder=" "
                                autocomplete="off"
                            />
                            <label for="registry-{{ $field }}" class="label">
                                {{ $label }}
                            </label>
                            <button
                                type="button"
                                class="dropdown-clear right-0!"
                                x-cloak
                                x-show="{{ $field }} !== ''"
                                @click="
                                    {{ $field }} = '';
                                    $refs.input.focus();
                                "
                                aria-label="{{ __('forms.clear_selection') }} — {{ $label }}"
                            >
                                @icon('close', 'size-4')
                            </button>
                        </div>
                    @endforeach

                    <div class="form-group group">
                        <select wire:model.live="status" class="input-select peer">
                            <option value="">Всі статуси</option>
                            @foreach ($statuses as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <label class="label">Статус</label>
                    </div>
                </div>

                <div class="mt-6 flex flex-col gap-4 sm:flex-row">
                    <x-buttons.search />

                    <button type="button" @click="resetFilters()" class="button-primary-outline-red">
                        {{ __('employees.registry.reset') }}
                    </button>
                </div>
            </form>
        </x-slot>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-7xl">
            @if ($requests->isNotEmpty())
                <x-tables.index
                    :paginator="$requests"
                    :columns="[
                        ['label' => __('employees.registry.request_id'), 'class' => 'w-[15%]'],
                        ['label' => __('forms.full_name'), 'class' => 'w-[17%]'],
                        ['label' => __('forms.position'), 'class' => 'w-[16%]'],
                        ['label' => __('forms.division_name'), 'class' => 'w-[15%]'],
                        ['label' => __('employees.registry.created_at'), 'class' => 'w-[14%]'],
                        ['label' => __('forms.status.label'), 'class' => 'w-[16%]'],
                        ['label' => __('forms.action'), 'class' => 'w-[7%] text-center'],
                    ]"
                >
                    @foreach ($requests as $request)
                        @php
                            $data = $request->revision->data ?? [];
                            $partyData = $data['party'] ?? [];
                            $fullName = trim(implode(' ', array_filter([
                                $partyData['last_name'] ?? null,
                                $partyData['first_name'] ?? null,
                                $partyData['second_name'] ?? null,
                            ])));
                            $positionCode = $data['employee_request_data']['position'] ?? ($data['position'] ?? $request->position);
                            $positionName = dictionary()->basics()->descriptionAt('POSITION', $positionCode, $request->insertedAt) ?? $positionCode;
                        @endphp

                        <tr
                            wire:key="employee-request-row-{{ $request->id }}"
                            class="font-medium text-gray-900 dark:text-white [&>td]:align-middle!"
                        >
                            <td>
                                <x-copy-id
                                    :value="(string) ($request->uuid ?: $request->id)"
                                    :label="__('employees.registry.copy_id')"
                                />
                            </td>
                            <td class="index-table-td-primary">
                                {{ $fullName ?: ($request->party?->fullName ?? '—') }}
                            </td>
                            <td>
                                {{ $positionName ?: '—' }}
                            </td>
                            <td>
                                {{ $request->division?->name ?? '—' }}
                            </td>
                            <td class="whitespace-nowrap">
                                {{ ($request->insertedAt ?? $request->createdAt)?->format('d.m.Y H:i') ?? '—' }}
                            </td>
                            <td class="whitespace-nowrap">
                                @if ($request->isLocalDraft())
                                    <span class="badge-red inline-block whitespace-nowrap">{{ __('forms.status.draft') }}</span>
                                @elseif ($request->isPendingEhealth())
                                    <span class="{{ $request->status->color() }} inline-block whitespace-nowrap">{{ __('forms.status.new') }}</span>
                                @elseif ($request->status)
                                    <span class="{{ $request->status->color() }} inline-block whitespace-nowrap">{{ $request->status->label() }}</span>
                                @endif
                            </td>

                            <td class="index-table-td-actions">
                                @include('livewire.employee.parts.actions-dropdown', [
                                    'position' => $request,
                                    'permissions' => $permissions,
                                ])
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif
        </div>
    </div>

    @include('livewire.employee.parts.modals.delete-draft-modal')
</div>
