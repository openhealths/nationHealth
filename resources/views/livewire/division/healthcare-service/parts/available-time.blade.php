@php
    $availableTimeIndexes = [];
    foreach ($form->availableTime ?? [] as $index => $interval) {
        foreach ($interval['daysOfWeek'] as $day) {
            $availableTimeIndexes[$day][] = $index;
        }
    }
@endphp

{{-- Weekly schedule, drawn with the Alpine state of the schedule fieldset in working-hours --}}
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
                                <label :for="'availableStartTime-{{ $key }}-' + intervalIndex" class="label text-xs!">
                                    <span>{{ __('forms.opening') }}</span>
                                </label>
                                <x-forms.time
                                    x-bind:id="'availableStartTime-{{ $key }}-' + intervalIndex"
                                    x-bind:class="{ 'input-error': availableTimeError({{ $loop->index }}, intervalIndex, 'availableStartTime') }"
                                    x-model="interval.availableStartTime"
                                    x-bind:disabled="isDisabled"
                                />
                            </div>

                            {{-- End --}}
                            <div class="form-group w-full">
                                <label :for="'availableEndTime-{{ $key }}-' + intervalIndex" class="label text-xs!">
                                    <span>{{ __('forms.closing') }}</span>
                                </label>
                                <x-forms.time
                                    x-bind:id="'availableEndTime-{{ $key }}-' + intervalIndex"
                                    x-bind:class="{ 'input-error': availableTimeError({{ $loop->index }}, intervalIndex, 'availableEndTime') }"
                                    x-model="interval.availableEndTime"
                                    x-bind:disabled="isDisabled"
                                />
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
