<template x-teleport="body">
    <div
        x-show="showRegisterDeathDateModal"
        style="display: none"
        @keydown.escape.prevent.stop="showRegisterDeathDateModal = false"
        role="dialog"
        aria-modal="true"
        class="modal"
    >
        <div x-transition.opacity class="fixed inset-0 bg-black/30"></div>
        <div x-transition @click="showRegisterDeathDateModal = false" class="modal-wrapper">
            <div
                @click.stop
                x-trap.noscroll.inert.noautofocus="showRegisterDeathDateModal"
                class="modal-content mx-auto w-full max-w-3xl rounded-xl bg-white p-8 dark:bg-gray-800"
            >
                <div class="flex flex-col gap-6">
                    <h3 class="text-xl font-bold text-gray-900 dark:text-white">
                        <x-ehealth-marker />
                        {{ __('preperson.register_death_title') }}
                    </h3>

                    <div class="space-y-4">
                        <div class="form-group group max-w-50">
                            <div class="datepicker-wrapper">
                                <input
                                    type="text"
                                    id="deathDate"
                                    name="deathDate"
                                    wire:model="form.deathDate"
                                    datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                                    class="datepicker-input with-leading-icon input peer @error('form.deathDate') input-error @enderror"
                                    placeholder=" "
                                    required
                                    autocomplete="off"
                                />
                                <label for="deathDate" class="wrapped-label"> {{ __('preperson.death_date') }} </label>
                            </div>

                            @error('form.deathDate')
                                <p class="text-error mt-1 text-xs">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="mt-4 flex items-center justify-start gap-4 xl:flex-row">
                        <button
                            type="button"
                            @click="
                                showRegisterDeathDateModal = false;
                                showRegisterDeathModal = true;
                            "
                            class="button-minor"
                            style="margin: 0 !important"
                        >
                            {{ __('forms.back') }}
                        </button>
                        <button
                            type="button"
                            @click="
                                $wire
                                    .registerDeath(deathPrepersonId)
                                    .then((isRegistered) => (showRegisterDeathDateModal = ! isRegistered))
                            "
                            class="button-danger"
                            style="margin: 0 !important"
                        >
                            {{ __('patients.register_death') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
