@use('App\Enums\Status')
<div x-data="{
        show: @entangle('showDeactivateModal'),

        close() {
            this.show = false;
            this.$wire.closeDeactivation();
        },

        closeOnEscape(event) {
            if (!this.show || event.target.datepicker?.picker?.active) {
                return;
            }

            event.stopPropagation();
            this.close();
        }
    }"
     @keydown.escape.window.capture="closeOnEscape($event)"
     wire:ignore.self
     class="relative z-[9999]"
>
    <template x-teleport="body">
        <div class="relative z-[9999]">
            @if($showDeactivateModal)
                <div x-data
                     x-show="show"
                     data-employee-modal
                     class="fixed inset-0 z-[9999] overflow-y-auto"
                     role="dialog"
                     aria-modal="true"
                >
                    <div x-show="show"
                         x-transition.opacity
                         class="fixed inset-0 bg-black/50"></div>

                    <div x-show="show"
                         x-transition
                         @click="close()"
                         class="relative flex min-h-screen items-center justify-center p-4"
                    >
                        <div @click.stop
                             x-trap.noscroll.inert="show"
                             class="relative w-full max-w-lg rounded-2xl bg-white p-6 text-center shadow-xl border border-gray-200 dark:border-gray-700 dark:bg-gray-800"
                        >
                            @if($this->deactivation->employeeName !== '')
                                <h2 class="text-xl font-bold text-gray-900 dark:text-white">
                                    {{ __('employees.modals.deactivate.title_with_name', ['name' => $this->deactivation->employeeName]) }}
                                </h2>

                                <div role="alert" class="mt-4 p-4 mb-4 text-sm text-yellow-800 rounded-lg bg-yellow-50 dark:bg-gray-800 dark:text-yellow-300">
                                    @if($this->deactivation->isDoctor)
                                        {{ __('employees.dismissal_warning_doctor') }}
                                    @else
                                        {{ __('employees.dismissal_warning') }}
                                    @endif
                                </div>

                                <div class="mt-4 text-left">
                                    <label for="deactivation-status" class="label-modal">
                                        {{ __('forms.status.label') }}
                                    </label>
                                    <select id="deactivation-status"
                                            wire:model="deactivation.status"
                                            class="input-modal"
                                    >
                                        <option value="{{ Status::STOPPED->value }}">
                                            {{ __('forms.status.stopped') }}
                                        </option>
                                        <option value="{{ Status::ENTERED_IN_ERROR->value }}">
                                            {{ __('forms.status.entered_in_error') }}
                                        </option>
                                    </select>
                                </div>

                                <div class="mt-4 text-left"
                                     x-show="$wire.deactivation.status === '{{ Status::STOPPED->value }}'"
                                >
                                    <div wire:ignore
                                         id="deactivation-datepicker"
                                         data-employee-datepicker-container
                                         class="relative"
                                    ></div>
                                    <x-forms.date
                                        modal
                                        wire:model="deactivation.endDate"
                                        :value="$this->deactivation->endDate"
                                        datepicker-min-date="{{ formatDisplayDate($this->deactivation->startDate) }}"
                                        datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                                        name="deactivation-end-date"
                                        id="deactivation-end-date"
                                        :label="__('forms.end_date') . ' *'"
                                        error="deactivation.endDate"
                                    />
                                </div>

                                <div class="mt-6 flex justify-center gap-4">
                                    <button type="button" @click="close()" class="button-minor">
                                        {{ __('forms.cancel') }}
                                    </button>

                                    <button type="button"
                                            wire:click="deactivate"
                                            wire:loading.attr="disabled"
                                            class="inline-flex justify-center rounded-lg border border-transparent bg-red-600 px-4 py-2 text-base font-medium text-white shadow-sm hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2"
                                    >
                                        <span wire:loading.remove wire:target="deactivate">
                                            {{ __('forms.deactivate') }}
                                        </span>
                                        <span wire:loading wire:target="deactivate">
                                            ...
                                        </span>
                                    </button>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </template>
</div>
