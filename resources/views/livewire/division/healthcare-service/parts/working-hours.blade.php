@php
    $hasSchedule = !empty($form->availableTime) || !empty($form->notAvailable);
    $availableTimeIndexes = [];
    foreach ($form->availableTime ?? [] as $index => $interval) {
        foreach ($interval['daysOfWeek'] as $day) {
            $availableTimeIndexes[$day][] = $index;
        }
    }
@endphp

{{-- Not available periods are drawn by Alpine, so they read their errors from the data attribute, read again each
     time the component has been redrawn --}}
<fieldset
    class="fieldset"
    wire:key="service-schedule-{{ $isDisabled ? md5(serialize([$form->availableTime, $form->notAvailable])) : 'edit' }}"
    data-not-available-errors="{{ json_encode($errors->get('form.notAvailable.*')) }}"
    x-data="{
        working: @js(!$isDisabled || $hasSchedule),
        localAvailableTime: [],
        isDisabled: $wire.entangle('isDisabled'),
        weekdaysKeys: {{ json_encode(array_keys($weekdays)) }},
        notAvailable: [],
        notAvailableErrors: {},
        unhookMorphed: null,

        init() {
            this.notAvailable = $wire.form.notAvailable || [];

            this.notAvailable = this.notAvailable.map(item => ({
                ...item,
                frontendId: item.frontendId || Date.now() + Math.random()
            }));

            const existing = $wire.form.availableTime || [];
            this.localAvailableTime = this.weekdaysKeys.map(day => {
                const intervals = existing.filter(item => item.daysOfWeek.includes(day)).map(item => ({
                    ...item,
                    daysOfWeek: [day],
                    availableStartTime: item.availableStartTime?.slice(0, 5) ?? null,
                    availableEndTime: item.availableEndTime?.slice(0, 5) ?? null
                }));

                return { working: intervals.length > 0, intervals: intervals.length ? intervals : [this.emptyInterval(day)] };
            });

            if (this.isDisabled) return;

            this.notAvailableErrors = JSON.parse(this.$root.dataset.notAvailableErrors);
            this.unhookMorphed = this.$wire.$hook('morphed', () => this.notAvailableErrors = JSON.parse(this.$root.dataset.notAvailableErrors));

            this.$watch('localAvailableTime', days => {
                $wire.form.availableTime = days.filter(day => day.working).flatMap(day => day.intervals)
                    .filter(item => item.allDay || item.availableStartTime || item.availableEndTime)
                    .map(item => ({
                        ...item,
                        availableStartTime: this.withSeconds(item.availableStartTime),
                        availableEndTime: this.withSeconds(item.availableEndTime)
                    }));
            });

            // sync
            this.$watch('notAvailable', (value) => {
                $wire.form.notAvailable = value.map(({ during, description }) => ({ during, description }));
            }, { deep: true });
        },

        destroy() {
            this.unhookMorphed?.();
        },

        emptyInterval(day) {
            return { daysOfWeek: [day], allDay: false, availableStartTime: null, availableEndTime: null };
        },

        withSeconds(time) {
            return time?.length === 5 ? time + ':00' : time;
        },

        notAvailableError(index, field) {
            return (this.notAvailableErrors[`form.notAvailable.${index}.${field}`] ?? [])[0] ?? '';
        },

        addNotAvailable() {
            this.notAvailable.push({
                frontendId: Date.now() + Math.random(),
                during: {
                    startDate: null,
                    startTime: null,
                    endDate: null,
                    endTime: null
                },
                description: null
            });
        }
    }"
>
    <legend class="legend">{{ __('healthcare-services.available_time') }}</legend>

    <div class="form">
        @if ($isDisabled && !$hasSchedule)
            <p class="rounded-lg bg-blue-100 p-4 font-bold text-blue-800 dark:bg-blue-950 dark:text-blue-200">
                {{ __('healthcare-services.no_schedule') }}
            </p>
        @endif

        <div x-cloak x-show="! isDisabled" class="mb-4 flex items-start rounded-lg bg-blue-100 p-4 dark:bg-blue-950">
            @icon('alert-circle', 'w-5 h-5 text-blue-500 mr-3 mt-1')
            <div>
                <p class="font-bold text-blue-800 dark:text-blue-200">{{ __('forms.important') }}</p>
                <p class="text-sm text-blue-600 dark:text-blue-200">
                    {{ __('healthcare-services.available_time_info') }}
                </p>
            </div>
        </div>

        <div
            x-cloak
            x-show="working"
            class="grid overflow-hidden rounded-lg border border-gray-200 md:grid-cols-2 dark:border-gray-700"
        >
            @foreach ($weekdays as $key => $day)
                <div class="p-6 min-h-55 {{ $loop->iteration % 2 === 0 ? '' : 'border-r border-gray-200 dark:border-gray-700' }} {{ $loop->last ? '' : 'border-b border-gray-200 dark:border-gray-700' }} ">
                    <div :key="'{{ $key }}'">
                        <div class="mb-4">
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $day }}</h3>
                        </div>

                        <template
                            x-for="(interval, intervalIndex) in localAvailableTime[{{ $loop->index }}].intervals"
                            :key="intervalIndex"
                        >
                            <div>
                                <div class="mb-8 flex flex-wrap items-center gap-8">
                                    {{-- Working or not --}}
                                    <label class="form-toggle" x-show="intervalIndex === 0">
                                        <input
                                            type="checkbox"
                                            class="form-toggle-input"
                                            x-model="localAvailableTime[{{ $loop->index }}].working"
                                            x-bind:disabled="isDisabled"
                                            @change="if (! $event.target.checked) localAvailableTime[{{ $loop->index }}].intervals = [emptyInterval('{{ $key }}')]"
                                        />
                                        <div class="form-toggle-track" aria-hidden="true"></div>
                                        <span
                                            class="form-toggle-label"
                                            x-text="localAvailableTime[{{ $loop->index }}].working ? '{{ __('forms.works') }}' : '{{ __('forms.does_not_work') }}'"
                                        ></span>
                                    </label>

                                    {{-- All day --}}
                                    <label
                                        class="inline-flex cursor-pointer items-center"
                                        x-cloak
                                        x-show="localAvailableTime[{{ $loop->index }}].working"
                                    >
                                        <input
                                            type="checkbox"
                                            x-model="interval.allDay"
                                            x-bind:disabled="! localAvailableTime[{{ $loop->index }}].working || isDisabled"
                                            @change="
                                                if ($event.target.checked) {
                                                    interval.availableStartTime = null;
                                                    interval.availableEndTime = null;
                                                }
                                            "
                                            class="h-5 w-5 rounded-sm border-gray-300 bg-gray-100 text-blue-600 focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:ring-offset-gray-800 dark:focus:ring-blue-600"
                                        />
                                        <span class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                                            {{ __('healthcare-services.all_day') }}
                                        </span>
                                    </label>
                                </div>

                                {{-- Show time if working and not all day --}}
                                <div
                                    class="flex gap-4"
                                    x-show="localAvailableTime[{{ $loop->index }}].working && ! interval.allDay"
                                >
                                    {{-- Start --}}
                                    <div class="form-group w-full">
                                        <label
                                            :for="'availableStartTime-{{ $key }}-' + intervalIndex"
                                            class="label !text-xs !text-gray-500 dark:!text-gray-400"
                                        >
                                            <span>{{ __('forms.opening') }}</span>
                                        </label>
                                        <div class="relative w-full">
                                            <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center">
                                                <svg
                                                    class="h-5 w-5 text-gray-500 dark:text-gray-400"
                                                    aria-hidden="true"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    width="24"
                                                    height="24"
                                                    fill="none"
                                                    viewBox="0 0 24 24"
                                                >
                                                    <path
                                                        stroke="currentColor"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"
                                                    />
                                                </svg>
                                            </div>
                                            <input
                                                type="text"
                                                class="input timepicker-uk border-t-0 border-r-0 border-b border-l-0 border-gray-300 px-0 ps-8 text-gray-900 focus:ring-0 dark:text-white"
                                                placeholder="00:00"
                                                :id="'availableStartTime-{{ $key }}-' + intervalIndex"
                                                x-model="interval.availableStartTime"
                                                x-bind:disabled="isDisabled"
                                            />
                                        </div>
                                    </div>

                                    {{-- End --}}
                                    <div class="form-group w-full">
                                        <label
                                            :for="'availableEndTime-{{ $key }}-' + intervalIndex"
                                            class="label !text-xs !text-gray-500 dark:!text-gray-400"
                                        >
                                            <span>{{ __('forms.closing') }}</span>
                                        </label>
                                        <div class="relative w-full">
                                            <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center">
                                                <svg
                                                    class="h-5 w-5 text-gray-500 dark:text-gray-400"
                                                    aria-hidden="true"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    width="24"
                                                    height="24"
                                                    fill="none"
                                                    viewBox="0 0 24 24"
                                                >
                                                    <path
                                                        stroke="currentColor"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"
                                                    />
                                                </svg>
                                            </div>
                                            <input
                                                type="text"
                                                class="input timepicker-uk border-t-0 border-r-0 border-b border-l-0 border-gray-300 px-0 ps-8 text-gray-900 focus:ring-0 dark:text-white"
                                                placeholder="00:00"
                                                :id="'availableEndTime-{{ $key }}-' + intervalIndex"
                                                x-model="interval.availableEndTime"
                                                x-bind:disabled="isDisabled"
                                            />
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </template>
                        @foreach ($availableTimeIndexes[$key] ?? [] as $intervalIndex)
                            @error("form.availableTime.$intervalIndex.availableStartTime")
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                            @error("form.availableTime.$intervalIndex.availableEndTime")
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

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
                                :id="'startDate-' + idx"
                                @class(['peer input appearance-none pl-10 dark:text-white', 'datepicker-input' => !$isDisabled])
                                :class="{ 'input-error': notAvailableError(idx, 'during.startDate') }"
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
                                x-show="notAvailableError(idx, 'during.startDate')"
                                x-text="notAvailableError(idx, 'during.startDate')"
                            ></p>
                        </div>

                        <div class="form-group w-full">
                            <label :for="'startTime-' + idx" class="label !text-xs !text-gray-500 dark:!text-gray-400">
                                <span>{{ __('healthcare-services.choose_time') }}</span>
                            </label>
                            <div class="relative w-full">
                                <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center">
                                    <svg
                                        class="h-5 w-5 text-gray-500 dark:text-gray-400"
                                        aria-hidden="true"
                                        xmlns="http://www.w3.org/2000/svg"
                                        width="24"
                                        height="24"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                    >
                                        <path
                                            stroke="currentColor"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"
                                        />
                                    </svg>
                                </div>
                                <input
                                    type="text"
                                    class="input timepicker-uk border-t-0 border-r-0 border-b border-l-0 border-gray-300 px-0 ps-8 text-gray-900 focus:ring-0 dark:border-gray-700 dark:text-white"
                                    placeholder="00:00"
                                    :id="'startTime-' + idx"
                                    :class="{ 'input-error': notAvailableError(idx, 'during.startTime') }"
                                    x-model="period.during.startTime"
                                    x-bind:disabled="isDisabled"
                                />
                            </div>
                            <p
                                class="text-error"
                                x-show="notAvailableError(idx, 'during.startTime')"
                                x-text="notAvailableError(idx, 'during.startTime')"
                            ></p>
                        </div>
                    </div>

                    <div class="form-row-3">
                        <div class="form-group datepicker-wrapper relative w-full">
                            <input
                                x-model="period.during.endDate"
                                type="text"
                                name="end"
                                :id="'endDate-' + idx"
                                @class(['peer input appearance-none pl-10 dark:text-white', 'datepicker-input' => !$isDisabled])
                                :class="{ 'input-error': notAvailableError(idx, 'during.endDate') }"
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
                                x-show="notAvailableError(idx, 'during.endDate')"
                                x-text="notAvailableError(idx, 'during.endDate')"
                            ></p>
                        </div>

                        <div class="form-group w-full">
                            <label :for="'endTime-' + idx" class="label !text-xs !text-gray-500 dark:!text-gray-400">
                                <span>{{ __('healthcare-services.choose_time') }}</span>
                            </label>
                            <div class="relative w-full">
                                <div class="pointer-events-none absolute inset-y-0 start-0 flex items-center">
                                    <svg
                                        class="h-5 w-5 text-gray-500 dark:text-gray-400"
                                        aria-hidden="true"
                                        xmlns="http://www.w3.org/2000/svg"
                                        width="24"
                                        height="24"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                    >
                                        <path
                                            stroke="currentColor"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"
                                        />
                                    </svg>
                                </div>
                                <input
                                    type="text"
                                    class="input timepicker-uk border-t-0 border-r-0 border-b border-l-0 border-gray-300 px-0 ps-8 text-gray-900 focus:ring-0 dark:border-gray-700 dark:text-white"
                                    placeholder="00:00"
                                    :id="'endTime-' + idx"
                                    :class="{ 'input-error': notAvailableError(idx, 'during.endTime') }"
                                    x-model="period.during.endTime"
                                    x-bind:disabled="isDisabled"
                                />
                            </div>
                            <p
                                class="text-error"
                                x-show="notAvailableError(idx, 'during.endTime')"
                                x-text="notAvailableError(idx, 'during.endTime')"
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
                            :class="{ 'input-error': notAvailableError(idx, 'description') }"
                            placeholder=" "
                            x-bind:disabled="isDisabled"
                            required
                        />
                        <label :for="'description-' + idx" class="label">
                            {{ __('healthcare-services.comment_non_working_hours') }}
                        </label>
                        <p
                            class="text-error"
                            x-show="notAvailableError(idx, 'description')"
                            x-text="notAvailableError(idx, 'description')"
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
    </div>
</fieldset>
