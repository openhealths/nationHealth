@use('App\Enums\JobStatus')
@use(App\Models\Connection)
@use(App\Enums\LegalEntity\ConnectionStatus)

<div x-data="{ openGrantAccessDrawer: false, showSignatureModal: $wire.entangle('showSignatureModal') }">
    <livewire:components.x-message :key="time()" />

    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('legal-entity-connection.index_title') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
            @can('create', Connection::class)
                <x-buttons.create @click="openGrantAccessDrawer = true">
                    {{ __('legal-entity-connection.btn_grant_access') }}
                </x-buttons.create>
            @endcan

            @can('sync', Connection::class)
                <button
                    type="button"
                    wire:click="sync"
                    wire:loading.attr="disabled"
                    wire:target="sync"
                    class="{{ $this->isSync ? 'button-sync-disabled' : 'button-sync' }} flex items-center gap-2 whitespace-nowrap"
                    {{ $this->isSync ? 'disabled' : '' }}
                >
                    @icon('refresh', 'w-4 h-4')
                    <span>{{ ($syncStatus === JobStatus::PAUSED->value || $syncStatus === JobStatus::FAILED->value) ? __('forms.sync_retry') : __('forms.synchronise_with_eHealth') }}</span>
                </button>
            @endcan
        </div>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-7xl">
            @if ($connections->isNotEmpty())
                <x-tables.index
                    :paginator="$connections"
                    :columns="[
                        ['label' => [__('legal-entity.name').',', __('forms.uuid')], 'class' => 'w-[20%]'],
                        ['label' => __('legal-entity-connection.table_mis_id'), 'class' => 'w-[15%]'],
                        ['label' => __('legal-entity-connection.table_conn_id'), 'class' => 'w-[15%]'],
                        ['label' => __('legal-entity-connection.table_callback_url'), 'class' => 'w-[20%]'],
                        ['label' => __('legal-entity-connection.table_status'), 'class' => 'w-[10%]'],
                        ['label' => __('legal-entity-connection.table_created'), 'class' => 'w-[10%]'],
                        ['label' => __('legal-entity-connection.table_action'), 'class' => 'w-[10%]'],
                    ]"
                >
                    @foreach ($connections as $connection)
                        <tr wire:key="connection-{{ $connection->id }}">
                            <td class="index-table-td-primary">
                                <span
                                    class="font-bold"
                                    >{{ $connection->client?->name ?: (data_get($connection->legalEntity?->edr, 'name') ?: '-') }}</span
                                ><br />
                                <span class="text-sm text-gray-500">{{ $connection->legalEntity->uuid }}</span>
                            </td>
                            <td>{{ $connection->consumer_uuid }}</td>
                            <td>{{ $connection->uuid }}</td>
                            <td>{{ $connection->redirect_uri }}</td>
                            <td class="!whitespace-nowrap">
                                {{-- status-alert-* classes are full-width alert blocks, use their badge-* (pill) equivalent here --}}
                                @php
                                    $connectionStatus = ConnectionStatus::tryFrom($connection->status);
                                    $badgeClass = str_replace('status-alert-', 'badge-', $connectionStatus?->color() ?? 'status-alert-default');
                                @endphp
                                <span class="{{ $badgeClass }} whitespace-nowrap">
                                    {{ $connectionStatus?->label() ?? __('forms.unknown') }}
                                </span>
                            </td>
                            <td>{{ $connection->ehealthInsertedAt }}</td>
                            <td class="index-table-td-actions">
                                <div class="relative flex justify-center">
                                    <div
                                        x-data="{
                                            open: false,
                                            openUpdateSecretDrawer: false,
                                            isSecretUpdated: false,
                                            openUpdateCallbackDrawer: false,
                                            isCallbackUpdated: false,
                                            toggle() {
                                                if (this.open) {
                                                    return this.close();
                                                }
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
                                            class="hover:text-primary cursor-pointer"
                                            outline="none"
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
                                            class="absolute right-0 z-50 mt-2 w-48 rounded-md border border-gray-200 bg-white shadow-md dark:border-gray-600 dark:bg-gray-700"
                                        >
                                            <a
                                                href="{{ route('connection.show', [legalEntity(), $connection]) }}"
                                                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 first-of-type:rounded-t-md hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                            >
                                                @icon('eye', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                {{ __('legal-entity-connection.btn_view_details') }}
                                            </a>
                                            @can('updateSecret', $connection)
                                                <button
                                                    type="button"
                                                    @click="
                                                        close();
                                                        isSecretUpdated = false;
                                                        openUpdateSecretDrawer = true;
                                                    "
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('refresh', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                    {{ __('legal-entity-connection.btn_update_secret_short') }}
                                                </button>
                                            @endcan

                                            @can('update', $connection)
                                                <button
                                                    type="button"
                                                    @click="
                                                        close();
                                                        isCallbackUpdated = false;
                                                        openUpdateCallbackDrawer = true;
                                                    "
                                                    class="flex w-full cursor-pointer items-center gap-2 px-4 py-2.5 text-left text-sm text-gray-600 last-of-type:rounded-b-md hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-600"
                                                >
                                                    @icon('refresh', 'w-5 h-5 text-gray-600 dark:text-gray-300')
                                                    {{ __('legal-entity-connection.btn_update_callback_short') }}
                                                </button>
                                            @endcan
                                        </div>

                                        @include('livewire.legal-entity.connection.parts.drawers.update-secret-callback', ['connection' => $connection])
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found :description="null" />
            @endif
        </div>
    </div>

    <x-dialog-drawer x-model="openGrantAccessDrawer" maxWidth="4/5" overlayWidth="100%">
        <x-slot name="title">
            <span class="text-xl font-semibold">{{ __('legal-entity-connection.btn_grant_access') }}</span>
        </x-slot>

        <form
            class="mt-6 space-y-6"
            x-data="{
                clientUuid: '',
                showSignatureModal: $wire.entangle('showSignatureModal'),
            }"
        >
            <div class="flex max-w-2xl flex-col gap-6">
                <div class="form-group group top-3 grow">
                    <input
                        type="text"
                        required
                        id="client_id"
                        placeholder=" "
                        class="input peer"
                        x-model="clientUuid"
                    />
                    <label for="client_id" class="label">
                        {{ __('legal-entity-connection.client_id_label_lower') }}
                    </label>

                    @error('form.clientUuid')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="mt-8 flex items-center gap-4">
                <button type="button" @click="openGrantAccessDrawer = false" class="button-minor px-6">
                    {{ __('legal-entity-connection.btn_back') }}
                </button>

                @can('create', Connection::class)
                    <button
                        type="button"
                        @click="
                            $wire.create(clientUuid).then(() => {
                                if ($wire.showSignatureModal) openGrantAccessDrawer = false;
                            })
                        "
                        class="button-primary px-6"
                        x-bind:disabled="! clientUuid"
                    >
                        {{ __('forms.sign') }}
                    </button>
                @endcan
            </div>
        </form>
    </x-dialog-drawer>

    <x-dialog-drawer x-model="showSignatureModal" maxWidth="4/5" overlayWidth="100%">
        <x-slot name="title">
            <span class="text-xl font-semibold">{{ __('forms.sign_with_KEP') }}</span>
        </x-slot>

        <div class="mt-6">
            <form wire:submit="sign">
                <div class="flex max-w-2xl flex-col gap-6">
                    <x-signature-fields method="sign" />
                </div>

                <div class="mt-12 flex max-w-2xl flex-row items-center gap-4 border-t border-gray-200 pt-6">
                    <button type="button" @click="$wire.showSignatureModal = false" class="button-minor">
                        {{ __('forms.cancel') }}
                    </button>

                    <button
                        type="submit"
                        class="button-primary"
                        wire:loading.attr="disabled"
                        wire:loading.class="opacity-50 cursor-not-allowed"
                        wire:target="sign"
                    >
                        <span wire:loading.remove wire:target="sign">{{ __('forms.sign') }}</span>
                        <span wire:loading wire:target="sign">{{ __('forms.signature') }}...</span>
                    </button>
                </div>
            </form>
        </div>
    </x-dialog-drawer>
</div>
