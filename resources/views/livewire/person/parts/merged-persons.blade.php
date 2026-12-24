<div class="form-row-3 mt-5 items-center">
    <div class="form-group group relative">
        <select
            wire:model.live="selectedMergedPerson"
            name="selectedMergedPerson"
            id="selectedMergedPerson"
            class="input-select peer w-full"
        >
            <option value="" selected>{{ __('forms.select') }}</option>
            @foreach ($mergedPersons as $mergedPerson)
                <option value="{{ $mergedPerson['uuid'] }}">{{ $mergedPerson['name'] }}</option>
            @endforeach
        </select>

        <label for="selectedMergedPerson" class="label">{{ __('preperson.merged_persons') }}</label>
    </div>

    <div class="form-group group flex items-center">
        <button
            type="button"
            wire:click="searchMergedPersons"
            class="flex cursor-pointer items-center gap-1.5 text-sm font-medium text-blue-600 transition-colors hover:text-blue-700 dark:text-blue-400"
        >
            @icon('refresh', 'w-4 h-4')
            <span>{{ __('forms.synchronise_with_eHealth') }}</span>
        </button>
    </div>
</div>
