<div @deactivate-success.window="employeeRoleId = 0">
    <template x-teleport="body">
        <div
            x-show="employeeRoleId"
            style="display: none"
            @keydown.escape.prevent.stop="employeeRoleId = 0"
            role="dialog"
            aria-modal="true"
            class="fixed inset-0 z-50 overflow-y-auto"
        >
            <div x-show="employeeRoleId" x-transition.opacity class="fixed inset-0 bg-black/30"></div>
            <div
                x-show="employeeRoleId"
                x-transition
                @click="employeeRoleId = 0"
                class="relative flex min-h-screen items-center justify-center p-4"
            >
                <div
                    @click.stop
                    x-trap.noscroll.inert="employeeRoleId"
                    class="relative w-full max-w-lg overflow-hidden rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-xl dark:border-gray-700 dark:bg-gray-800"
                >
                    <h2 class="text-xl font-bold text-gray-900 dark:text-white">
                        <span x-text="employeeRoleLabel"></span> - {{ __('employee-roles.deactivate') }}
                    </h2>

                    <div
                        role="alert"
                        class="mt-4 rounded-lg bg-gray-50 p-4 text-left text-sm text-gray-700 dark:bg-gray-700 dark:text-gray-300"
                    >
                        {{ __('employee-roles.deactivate_warning') }}
                    </div>

                    <div class="mt-6 flex justify-center gap-4">
                        <button type="button" @click="employeeRoleId = 0" class="button-minor">
                            {{ __('forms.cancel') }}
                        </button>
                        <button
                            type="button"
                            @click="$wire.deactivate(employeeRoleId)"
                            wire:loading.attr="disabled"
                            class="inline-flex cursor-pointer justify-center rounded-lg border border-transparent bg-red-600 px-4 py-2 text-base font-medium text-white shadow-sm hover:bg-red-700 focus:ring-2 focus:ring-red-500 focus:ring-offset-2 focus:outline-none"
                        >
                            {{ __('forms.deactivate') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </template>
</div>
