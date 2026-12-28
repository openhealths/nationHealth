@php
    $picking = !$readonly && (!$selectedEncounter || $showEncounterPicker);
    $encounters = $picking
        ? $this->availableEncounters->sortByDesc(fn(array $item) => $item['uuid'] === $form->encounterUuid)->values()
        : collect(array_filter([$selectedEncounter]));
@endphp
<div x-data="{ visible: 3 }" wire:key="encounters-{{ $picking ? 'picker' : $form->encounterUuid }}" class="mb-10 space-y-5 sm:mb-14">
    @if ($picking)
        <p class="text-sm text-gray-700 dark:text-gray-300">{{ __($labels . '.encounter_hint') }}</p>
    @endif
    @forelse ($encounters as $encounter)
        @php
            $selected = $form->encounterUuid === $encounter['uuid'];
            $date = $encounter['ehealthInsertedAt'] ?? $encounter['ehealth_inserted_at'] ?? data_get($encounter, 'period.start');
        @endphp
        <fieldset
            wire:key="encounter-{{ $encounter['uuid'] }}"
            x-show="{{ $loop->index }} < visible"
            class="fieldset-outlined"
        >
            <legend class="legend ms-4 leading-7 sm:ms-9">{{ __($labels . '.steps.encounter') }}</legend>
            <div class="flex flex-col border-inherit md:flex-row">
                <div class="grid min-w-0 flex-1 items-end gap-5 px-5 py-6 sm:px-10 md:grid-cols-[auto_1fr_1.2fr] lg:gap-10">
                    <x-forms.readonly-field
                        :label="__('compositions.columns.date')"
                        :value="$date ? \Carbon\CarbonImmutable::parse($date, 'UTC')->setTimezone(config('app.timezone'))->format(config('app.date_format')) : null"
                    />
                    <x-forms.readonly-field
                        :label="__($labels . '.encounter_class')"
                        :value="$this->resolveDictionaryLabel($encounter, 'class')"
                    />
                    <x-forms.readonly-field label="ID" :value="$encounter['uuid']" />
                </div>
                {{-- The fieldset border crosses the middle of the legend. Extend the divider by half its height. --}}
                <div class="flex shrink-0 items-center justify-center border-t border-inherit p-5 md:-mt-3.5 md:border-t-0 md:border-l md:px-8">
                    @if ($selected)
                        <button
                            type="button"
                            disabled
                            class="button-primary"
                            title="{{ __('compositions.wizard.encounter_selected_hint') }}"
                        >
                            {{ __('compositions.wizard.selected') }}
                        </button>
                    @else
                        <button
                            type="button"
                            wire:click="selectEncounter('{{ $encounter['uuid'] }}')"
                            wire:loading.attr="disabled"
                            class="button-primary"
                        >
                            {{ __('forms.select') }}
                        </button>
                    @endif
                </div>
            </div>
        </fieldset>
    @empty
        @if ($nextEncounterPage === null)
            <x-nothing-found :description="__($labels . '.no_encounters')" />
        @endif
    @endforelse
    @if ($encounters->count() > 3)
        <button
            type="button"
            @click="visible += 3"
            x-show="visible < {{ $encounters->count() }}"
            x-cloak
            class="button-outline-primary"
        >
            {{ __('general.show_more') }}
        </button>
    @endif
    @if ($picking && $nextEncounterPage !== null)
        <button
            type="button"
            wire:click="loadMoreEncounters"
            wire:loading.attr="disabled"
            @click="visible += 3"
            x-show="visible >= {{ $encounters->count() }}"
            class="button-outline-primary"
        >
            {{ __('general.show_more') }}
        </button>
    @endif
    @if ($selectedEncounter && !$readonly)
        <button type="button" wire:click="$toggle('showEncounterPicker')" class="button-outline-primary">
            {{ __($showEncounterPicker ? 'compositions.wizard.keep_encounter' : 'compositions.wizard.change_encounter') }}
        </button>
    @endif
    @error('form.encounterUuid')
        <p class="text-error">{{ $message }}</p>
    @enderror
</div>
