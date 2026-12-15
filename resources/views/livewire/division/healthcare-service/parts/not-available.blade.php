{{-- Periods the service is not available, drawn with the Alpine state of the schedule fieldset in working-hours --}}
<div x-show="working" x-cloak class="mt-4 space-y-4">
    <template x-for="(period, idx) in notAvailable" :key="period.frontendId">
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700" :id="period.frontendId">
            <div class="mb-2 flex items-center justify-between">
                <h4 class="text-sm font-semibold text-gray-900 dark:text-white">
                    {{ __('healthcare-services.non_working_hours') }}
                    <span x-text="idx + 1"></span>
                </h4>
                <button
                    type="button"
                    class="cursor-pointer text-sm font-medium text-red-500 hover:text-red-700"
                    x-show="! isDisabled"
                    aria-label="{{ __('forms.delete') }}"
                    @click="notAvailable.splice(idx, 1)"
                    x-bind:disabled="isDisabled"
                >
                    @icon('delete', 'w-5 h-5 text-red-600')
                </button>
            </div>

            <div class="form-row-3 mt-5">
                <div class="form-group datepicker-wrapper relative w-full">
                    <input
                        x-model="period.during.startDate"
                        type="text"
                        name="start"
                        autocomplete="off"
                        :id="'startDate-' + idx"
                        @class(['peer input appearance-none pl-10 dark:text-white', 'datepicker-input' => !$isDisabled])
                        :class="{ 'input-error': notAvailableError(period, 'during.startDate') }"
                        placeholder=" "
                        required
                        datepicker-autohide
                        datepicker-button="false"
                        x-bind:disabled="isDisabled"
                    />
                    <label :for="'startDate-' + idx" class="wrapped-label">
                        {{ __('healthcare-services.start_non_working_time') }}
                    </label>
                    <p
                        class="text-error"
                        x-show="notAvailableError(period, 'during.startDate')"
                        x-text="notAvailableError(period, 'during.startDate')"
                    ></p>
                </div>

                <div class="form-group w-full">
                    <label :for="'startTime-' + idx" class="label text-xs!">
                        <span>{{ __('healthcare-services.choose_time') }}</span>
                    </label>
                    <x-forms.time
                        x-bind:id="'startTime-' + idx"
                        x-bind:class="{ 'input-error': notAvailableError(period, 'during.startTime') }"
                        x-model="period.during.startTime"
                        x-bind:disabled="isDisabled"
                    />
                    <p
                        class="text-error"
                        x-show="notAvailableError(period, 'during.startTime')"
                        x-text="notAvailableError(period, 'during.startTime')"
                    ></p>
                </div>
            </div>

            <div class="form-row-3">
                <div class="form-group datepicker-wrapper relative w-full">
                    <input
                        x-model="period.during.endDate"
                        type="text"
                        name="end"
                        autocomplete="off"
                        :id="'endDate-' + idx"
                        @class(['peer input appearance-none pl-10 dark:text-white', 'datepicker-input' => !$isDisabled])
                        :class="{ 'input-error': notAvailableError(period, 'during.endDate') }"
                        placeholder=" "
                        required
                        datepicker-autohide
                        datepicker-button="false"
                        x-bind:disabled="isDisabled"
                    />
                    <label :for="'endDate-' + idx" class="wrapped-label">
                        {{ __('healthcare-services.end_non_working_time') }}
                    </label>
                    <p
                        class="text-error"
                        x-show="notAvailableError(period, 'during.endDate')"
                        x-text="notAvailableError(period, 'during.endDate')"
                    ></p>
                </div>

                <div class="form-group w-full">
                    <label :for="'endTime-' + idx" class="label text-xs!">
                        <span>{{ __('healthcare-services.choose_time') }}</span>
                    </label>
                    <x-forms.time
                        x-bind:id="'endTime-' + idx"
                        x-bind:class="{ 'input-error': notAvailableError(period, 'during.endTime') }"
                        x-model="period.during.endTime"
                        x-bind:disabled="isDisabled"
                    />
                    <p
                        class="text-error"
                        x-show="notAvailableError(period, 'during.endTime')"
                        x-text="notAvailableError(period, 'during.endTime')"
                    ></p>
                </div>
            </div>

            <div class="form-group">
                <input
                    x-model="period.description"
                    type="text"
                    name="description"
                    :id="'description-' + idx"
                    class="peer input dark:text-white"
                    :class="{ 'input-error': notAvailableError(period, 'description') }"
                    placeholder=" "
                    x-bind:disabled="isDisabled"
                    required
                />
                <label :for="'description-' + idx" class="label">
                    {{ __('healthcare-services.comment_non_working_hours') }}
                </label>
                <p
                    class="text-error"
                    x-show="notAvailableError(period, 'description')"
                    x-text="notAvailableError(period, 'description')"
                ></p>
            </div>
        </div>
    </template>

    <div x-show="! isDisabled" class="form-group mt-2 mb-4">
        <button type="button" @click="addNotAvailable()" class="item-add">
            {{ __('healthcare-services.add_non_working_hours') }}
        </button>
    </div>
</div>
