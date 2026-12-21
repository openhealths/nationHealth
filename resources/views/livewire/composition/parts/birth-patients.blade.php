@if (!$selectedEncounter)
    <x-forms.readonly-field :label="__($labels . '.newborn')" :value="$newbornFullName ?: $form->subjectUuid" />
    <x-forms.readonly-field :label="__($labels . '.mother')" :value="$motherFullName ?: $form->sectionFocusUuid" />
    @if ($needsPatient)
        <p class="text-sm text-gray-700 dark:text-gray-300">
            {{ __($labels . ($this->needsMother ? '.identify_mother' : '.identify_newborn')) }}
        </p>
    @endif
@else
    <x-forms.readonly-field :label="__($labels . '.mother')" :value="$motherFullName ?: $form->sectionFocusUuid" />
@endif
@if (!$readonly)
    <div class="self-center">
        @if ($prepersonId || $this->needsNewborn)
            <button type="button" wire:click="$set('showCounterpartSearch', true)" class="button-primary">
                {{ __($prepersonId ? 'compositions.wizard.search_person' : 'compositions.wizard.choose_newborn') }}
            </button>
        @elseif (!$compositionId)
            <button type="button" wire:click="clearNewborn" class="button-outline-primary">
                {{ __($labels . '.change_newborn') }}
            </button>
        @endif
    </div>
@endif
