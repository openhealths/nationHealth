@php
    $hasSchedule = !empty($form->availableTime) || !empty($form->notAvailable);
@endphp

{{-- Alpine draws the schedule, so its inputs read errors from the data attribute, matched by the positions taken
     when the request was sent --}}
<fieldset
    class="fieldset"
    wire:key="service-schedule-{{ $isDisabled ? md5(serialize([$form->availableTime, $form->notAvailable])) : 'edit' }}"
    data-schedule-errors="{{ json_encode($errors->get('form.availableTime.*') + $errors->get('form.notAvailable.*')) }}"
    x-data="{
        working: @js(!$isDisabled || $hasSchedule),
        localAvailableTime: [],
        isDisabled: $wire.entangle('isDisabled'),
        weekdaysKeys: {{ json_encode(array_keys($weekdays)) }},
        notAvailable: [],
        scheduleErrors: {},
        availableTimeErrorPositions: [],
        notAvailableErrorIds: [],
        unhookCommit: null,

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

            this.readScheduleErrors(this.schedulePositions());
            this.unhookCommit = this.$wire.$hook('commit', ({ succeed }) => {
                const positions = this.schedulePositions();

                succeed(() => this.readScheduleErrors(positions));
            });

            this.$watch('localAvailableTime', days => {
                $wire.form.availableTime = days.filter(day => day.working).flatMap(day => day.intervals)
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
            this.unhookCommit?.();
        },

        emptyInterval(day) {
            return { daysOfWeek: [day], allDay: false, availableStartTime: null, availableEndTime: null };
        },

        withSeconds(time) {
            return time?.length === 5 ? time + ':00' : time;
        },

        schedulePositions() {
            return {
                availableTime: this.localAvailableTime.flatMap((day, dayIndex) => day.working ? day.intervals.map((interval, intervalIndex) => `${dayIndex}.${intervalIndex}`) : []),
                notAvailable: this.notAvailable.map(period => period.frontendId)
            };
        },

        readScheduleErrors(positions) {
            this.scheduleErrors = JSON.parse(this.$root.dataset.scheduleErrors);
            this.availableTimeErrorPositions = positions.availableTime;
            this.notAvailableErrorIds = positions.notAvailable;
        },

        availableTimeError(dayIndex, intervalIndex, field) {
            const index = this.availableTimeErrorPositions.indexOf(`${dayIndex}.${intervalIndex}`);

            return (this.scheduleErrors[`form.availableTime.${index}.${field}`] ?? [])[0] ?? '';
        },

        notAvailableError(period, field) {
            const index = this.notAvailableErrorIds.indexOf(period.frontendId);

            return (this.scheduleErrors[`form.notAvailable.${index}.${field}`] ?? [])[0] ?? '';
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
            <p class="rounded-lg bg-blue-100 p-4 font-semibold text-blue-700 dark:bg-blue-950 dark:text-blue-200">
                {{ __('healthcare-services.no_schedule') }}
            </p>
        @endif

        <div x-cloak x-show="! isDisabled" class="mb-4 rounded-lg bg-blue-100 p-4 dark:bg-blue-950">
            <div class="flex items-center gap-2">
                @icon('alert-circle', 'w-5 h-5 text-blue-700 dark:text-blue-300')
                <p class="font-semibold text-blue-700 dark:text-blue-300">{{ __('forms.important') }}</p>
            </div>
            <p class="mt-1.5 text-sm text-blue-700 dark:text-blue-300">
                {{ __('healthcare-services.available_time_info') }}
            </p>
        </div>

        @include('livewire.division.healthcare-service.parts.available-time')
        @include('livewire.division.healthcare-service.parts.not-available')
    </div>
</fieldset>
