<div>
    <template x-teleport="body">
        <div
            x-show="serviceId"
            @keydown.escape.window="serviceId = 0"
            class="fixed inset-0 z-50 overflow-y-auto"
            role="dialog"
            aria-modal="true"
            style="display: none"
        >
            {{-- OVERLAY --}}
            <div x-show="serviceId" x-transition.opacity class="fixed inset-0 bg-black/30"></div>

            {{-- DIALOG  BODY --}}
            <div
                x-show="serviceId"
                x-transition
                @click="serviceId = 0"
                class="relative flex min-h-screen items-center justify-center p-4"
            >
                <div
                    @click.stop
                    x-trap.noscroll.inert="serviceId"
                    class="relative w-full max-w-lg overflow-hidden rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-xl dark:border-gray-700 dark:bg-gray-800"
                >
                    <h3 class="text-xl font-bold text-gray-900 dark:text-white">
                        <span x-show="actionType === 'activate'">
                            {{ __('healthcare-services.modals.activate.title') }}
                        </span>
                        <span x-show="actionType === 'deactivate'">
                            {{ __('healthcare-services.modals.deactivate.title') }}
                        </span>
                        <span x-show="actionType === 'delete'">
                            {{ __('healthcare-services.modals.delete.title') }}
                        </span>
                    </h3>

                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                        <span x-show="actionType === 'activate'">
                            {{ __('healthcare-services.modals.activate.confirmation_text') }}
                        </span>
                        <span x-show="actionType === 'deactivate'">
                            {{ __('healthcare-services.modals.deactivate.confirmation_text') }}
                        </span>
                        <span x-show="actionType === 'delete'">
                            {{ __('healthcare-services.modals.delete.confirmation_text') }}
                        </span>
                    </p>

                    <div class="mt-6 flex justify-center gap-4">
                        <button type="button" @click="serviceId = 0" class="button-minor">
                            {{ __('forms.cancel') }}
                        </button>

                        <button
                            type="button"
                            @click.prevent="
                                $wire.$call(actionType, serviceId);
                                serviceId = 0;
                            "
                            wire:loading.attr="disabled"
                            :class="actionType === 'activate' ? 'button-success' : 'button-danger'"
                        >
                            <span x-show="actionType === 'activate'"> {{ __('forms.activate') }} </span>
                            <span x-show="actionType === 'deactivate'"> {{ __('forms.deactivate') }} </span>
                            <span x-show="actionType === 'delete'"> {{ __('forms.delete') }} </span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </template>
</div>
