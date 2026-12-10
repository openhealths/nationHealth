@use(App\Models\Person\Person)
@use(Carbon\Carbon)

<div>
    <livewire:components.x-message :key="time()" />
    <x-header-navigation
        class="items-start"
        x-data="{ showFilter: false }"
        :breadcrumbs="[
            ['label' => __('forms.home'), 'url' => route('dashboard', [legalEntity()])],
            ['label' => __('patients.data_access')]
        ]"
    >
        <x-slot name="title">{{ __('approval.data_access_list') }}</x-slot>

        <div
            class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap"
            x-data="{ patientId: $wire.entangle('filterPatientId') }"
        >
            <button
                type="button"
                wire:click="sync"
                wire:loading.attr="disabled"
                wire:target="sync"
                :disabled="! patientId"
                class="flex items-center gap-2 rounded-lg px-5 py-2.5 text-sm font-medium whitespace-nowrap text-white"
                :class="patientId ? 'button-sync' : 'bg-gray-500 cursor-not-allowed'"
            >
                @icon('refresh', 'w-4 h-4')
                <span x-text="patientId ? @js(__('forms.synchronise_with_eHealth')) : @js(__('approval.select_patient_to_sync'))"></span>
            </button>
        </div>

        <x-slot name="navigation">
            <div class="-my-4 flex flex-col">
                <form wire:submit.prevent="search">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div class="flex w-full flex-col items-stretch gap-2 lg:flex-row lg:items-end lg:gap-4">
                            <div class="w-full lg:w-96">
                                <x-forms.combobox
                                    :options="$patients"
                                    bind="filterPatientId"
                                    bindValue="uuid"
                                    bindParam="name"
                                    :label="__('forms.patient')"
                                    x-on:input="value = ''"
                                />
                            </div>
                            <x-buttons.additional-filters
                                class="w-full justify-center self-stretch lg:w-auto lg:self-auto"
                                @click="showFilter = ! showFilter"
                            />
                        </div>

                        <div x-cloak x-show="showFilter" x-transition class="mt-1 w-full pt-0">
                            <div class="form-row-3">
                                <x-forms.combobox
                                    :options="$employees"
                                    bind="filterGrantedTo"
                                    bindValue="uuid"
                                    bindParam="name"
                                    :label="__('approval.granted_to')"
                                />
                                <x-forms.combobox
                                    :options="$resources"
                                    bind="filterGrantedResources"
                                    bindValue="uuid"
                                    bindParam="name"
                                    :label="__('approval.data_id')"
                                />
                                <x-forms.combobox
                                    :options="$resourceTypes"
                                    bind="filterGrantedResourceType"
                                    bindValue="code"
                                    bindParam="name"
                                    :label="__('approval.data_type')"
                                />
                            </div>

                            <div class="form-row-3 mt-4">
                                <x-forms.combobox
                                    :options="$booleanOptions"
                                    bind="filterIsVerified"
                                    bindValue="code"
                                    bindParam="name"
                                    :label="__('approval.is_verified')"
                                />
                                <x-forms.combobox
                                    :options="$booleanOptions"
                                    bind="filterIsExpired"
                                    bindValue="code"
                                    bindParam="name"
                                    :label="__('approval.is_expired')"
                                />
                            </div>
                            <div class="form-row-3 mt-4">
                                <x-forms.combobox
                                    :options="$reasons"
                                    bind="filterReason"
                                    bindValue="uuid"
                                    bindParam="name"
                                    :label="__('approval.based_on')"
                                />
                                <x-forms.combobox
                                    :options="$accessLevels"
                                    bind="filterAccessLevel"
                                    bindValue="code"
                                    bindParam="name"
                                    :label="__('approval.access_level')"
                                />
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
                    </div>
                </form>
            </div>
        </x-slot>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-7xl contain-layout">
            @if ($this->paginatedApprovals->isNotEmpty())
                <x-tables.index
                    :paginator="$this->paginatedApprovals"
                    class="overflow-x-auto"
                    :columns="[
                        ['label' => __('forms.patient'), 'class' => 'w-[13%]'],
                        ['label' => __('approval.granted_to'), 'class' => 'w-[15%]'],
                        ['label' => __('approval.data_type'), 'class' => 'w-[10%]'],
                        ['label' => __('approval.data'), 'class' => 'w-[19%]'],
                        ['label' => __('approval.based_on'), 'class' => 'w-[12%]'],
                        ['label' => __('approval.expiration_date'), 'class' => 'w-[9%]'],
                        ['label' => __('approval.access_level'), 'class' => 'w-[9%]'],
                        ['label' => __('approval.confirmed_column'), 'class' => 'w-[8%]'],
                        ['label' => __('forms.action'), 'class' => 'w-[5%]'],
                    ]"
                >
                    @foreach ($this->paginatedApprovals as $approval)
                        @php
                            $remote = is_array($approval);
                            $local = $remote ? $this->localApprovalsByUuid->get($approval['id']) : $approval;
                            $patient = $remote ? $this->searchPatient : ($approval->approvable instanceof Person ? $approval->approvable : $approval->approvable->person);
                            $type = $remote ? (data_get($approval, 'grantedResources.0.identifier.type.coding.0.code') ?? data_get($approval, 'grantedResourceTypes.0.coding.0.code')) : (data_get($approval, 'grantedResources.0.grantedTo.identifier.type.coding.0.code') ?? data_get($approval, 'grantedResourceTypes.0.codeableConcept.coding.0.code'));
                            $type ??= $remote ? null : ($approval->approvable instanceof Person ? 'person' : 'care_plan');
                            $names = $this->resourceNamesByApproval[$remote ? $approval['id'] : $approval->uuid] ?? [];
                            $recipientType = data_get($approval, 'grantedTo.identifier.type.coding.0.code');
                            $recipientLabel = match ($recipientType) {
                                'employee' => __('approval.employee'),
                                'legal_entity' => __('patients.organization'),
                                default => __('approval.recipient_types.unknown'),
                            };
                            $isVerified = $remote ? data_get($approval, 'isVerified') : $approval->getAttribute('is_verified');
                            $expiresAt = data_get($approval, 'expiresAt');
                            $isExpired = $expiresAt !== null && !Carbon::parse($expiresAt)->isFuture();
                        @endphp
                        <tr wire:key="approval-row-{{ $remote ? $approval['id'] : $approval->uuid }}">
                            <td class="index-table-td-primary">
                                {{ $patient->fullName }}<br />
                                <span class="text-xs text-gray-500">{{ $patient->birthDate }} р.н.</span>
                            </td>
                            <td>
                                {{ $recipientLabel }}<br />
                                {{ data_get($approval, 'grantedTo.displayValue') ?? '-' }}
                            </td>
                            <td>{{ $type ? __('approval.resource_types.'.$type) : '-' }}</td>
                            <td>
                                @if (count($names) > 1)
                                    <ul class="list-disc space-y-1 pl-4">
                                        @foreach ($names as $name)
                                            <li class="min-w-0">
                                                <span class="line-clamp-2 break-words" title="{{ $name }}">
                                                    {{ $name }}
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @else
                                    <span class="line-clamp-2 break-words" title="{{ $names[0] ?? '' }}">
                                        {{ $names[0] ?? '-' }}
                                    </span>
                                @endif
                            </td>
                            <td class="break-all">
                                {{ data_get($approval, 'reason.displayValue') ?: (data_get($approval, 'reason.identifier.value') ?: '-') }}
                            </td>

                            <td class="whitespace-nowrap">
                                @if ($expiresAt === null)
                                    -
                                @elseif ($isExpired)
                                    <span class="badge-red rounded-lg"> {{ __('approval.expired_short') }} </span>
                                @else
                                    {{ Carbon::parse($expiresAt)->setTimezone(config('app.timezone'))->format('d.m.Y') }}
                                @endif
                            </td>

                            <td>{{ __('patients.'.data_get($approval, 'accessLevel')) }}</td>

                            <td class="whitespace-nowrap">
                                @if ($isVerified === true)
                                    <span class="badge-green whitespace-nowrap">{{ __('forms.yes') }}</span>
                                @elseif ($isVerified === false)
                                    <span class="badge-yellow whitespace-nowrap">{{ __('forms.no') }}</span>
                                @else
                                    -
                                @endif
                            </td>
                            <td class="index-table-td-actions relative">
                                <div class="relative flex justify-center">
                                    <div
                                        x-data="{
                                            open: false,

                                            toggle() {
                                                if (this.open) {
                                                    return this.close();
                                                }
                                                this.open = true;
                                                this.$nextTick(() =>
                                                    this.$refs.panel.querySelector('a, button')?.focus(),
                                                );
                                            },

                                            close(focusAfter) {
                                                if (! this.open) return;
                                                this.open = false;
                                                focusAfter && focusAfter.focus();
                                            },

                                            closeOnFocusOutside(event) {
                                                if (
                                                    this.open &&
                                                    ! this.$refs.button.contains(event.target) &&
                                                    ! this.$refs.panel.contains(event.target)
                                                ) {
                                                    this.close();
                                                }
                                            },
                                        }"
                                        @keydown.escape.window="if (open) close($refs.button);"
                                        @focusin.window="closeOnFocusOutside($event)"
                                        class="relative"
                                    >
                                        <button
                                            type="button"
                                            x-ref="button"
                                            @click="toggle()"
                                            :aria-expanded="open"
                                            aria-label="{{ __('forms.action') }}"
                                            class="hover:text-primary cursor-pointer"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action w-6 h-6')
                                        </button>

                                        <div
                                            :hidden="! open"
                                            x-cloak
                                            x-ref="panel"
                                            x-anchor.fixed.bottom-end.offset.4="$refs.button"
                                            @click.outside="if (! $refs.button.contains($event.target)) close();"
                                            class="dropdown-menu mt-0! w-max"
                                        >
                                            @if ($local)
                                                <a
                                                    href="{{ route('data-access.view', [legalEntity(), $local->id]) }}"
                                                    class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm whitespace-nowrap text-gray-600 first-of-type:rounded-t-md hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                    {{ __('forms.view_details') }}
                                                </a>
                                            @else
                                                <button
                                                    type="button"
                                                    wire:click="view('{{ $approval['id'] }}')"
                                                    class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm whitespace-nowrap text-gray-600 first-of-type:rounded-t-md hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                    {{ __('forms.view_details') }}
                                                </button>
                                            @endif
                                            @if (!$isExpired && ($remote ? ($local ? Auth::user()->can('cancel', [$local, legalEntity()]) : $this->canCancelSearchedApproval()) : Auth::user()->can('cancel', [$approval, legalEntity()])))
                                                <button
                                                    type="button"
                                                    wire:click="{{ $remote ? 'confirmCancelSearchedApproval(\''.$approval['id'].'\')' : 'confirmCancelApproval('.$approval->id.')' }}"
                                                    class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm whitespace-nowrap text-red-600 last-of-type:rounded-b-md hover:bg-red-50 dark:hover:bg-gray-600"
                                                >
                                                    @icon('cancel', 'w-5 h-5 text-red-600')
                                                    {{ __('approval.revoke_access') }}
                                                </button>
                                            @endif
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

    <x-confirmation-modal wire:model.live="showCancelApprovalModal" maxWidth="md">
        <x-slot name="title">{{ __('approval.messages.cancel_confirm') }}</x-slot>

        <x-slot name="content">{{ __('approval.messages.cancel_irreversible') }}</x-slot>

        <x-slot name="footer">
            <div class="flex w-full items-center justify-between">
                <x-secondary-button wire:click="$set('showCancelApprovalModal', false)">
                    {{ __('forms.cancel') }}
                </x-secondary-button>

                @if ($approvalToCancel !== null)
                    <x-danger-button
                        wire:click="cancelApproval({{ $approvalToCancel }})"
                        wire:loading.attr="disabled"
                        wire:target="cancelApproval"
                    >
                        {{ __('approval.revoke_access') }}
                    </x-danger-button>
                @elseif ($remoteApprovalToCancel !== null)
                    <x-danger-button
                        wire:click="cancelSearchedApproval"
                        wire:loading.attr="disabled"
                        wire:target="cancelSearchedApproval"
                    >
                        {{ __('approval.revoke_access') }}
                    </x-danger-button>
                @endif
            </div>
        </x-slot>
    </x-confirmation-modal>
</div>
