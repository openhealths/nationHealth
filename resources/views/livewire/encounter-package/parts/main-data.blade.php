@use('App\Livewire\EncounterPackage\EncounterPackageEdit')

<div
    class="p-4 sm:p-8"
    id="patient-data-section"
    x-data="{
        isEpisodeTypeAllowed(episodeTypeCode, classCode = $wire.form.encounter.classCode) {
            return (
                ! classCode || ! episodeTypeCode || ($wire.episodeTypeClasses[episodeTypeCode] ?? []).includes(classCode)
            );
        },
    }"
    @if ($this->prepersonId && !$this->isDischarge && !$this->isHospitalizationRefusal)
        x-init="$wire.set('form.encounter.typeCode', 'patient_identity')"
    @endif
>
    <div
        class="form-row-2"
        x-data="{
            allowedTypes(classCode = $wire.form.encounter.classCode) {
                return $wire.encounterClassTypes[classCode] ?? [];
            },

            syncTypeWithClass(classCode) {
                const types = this.allowedTypes(classCode);

                if (types.length === 1) {
                    $wire.set('form.encounter.typeCode', types[0], false);
                } else if (! types.includes($wire.form.encounter.typeCode)) {
                    $wire.set('form.encounter.typeCode', '', false);
                }
            },

            syncEpisodeWithClass(classCode) {
                if (! this.isEpisodeTypeAllowed($wire.form.episode.typeCode, classCode)) {
                    $wire.set('form.episode.typeCode', '', false);
                }

                const episode = $wire.episodes.find((item) => item.uuid === $wire.form.episode.id);

                if (episode && ! this.isEpisodeTypeAllowed(episode.type?.code, classCode)) {
                    $wire.set('form.episode.id', '', false);
                }
            },
        }"
    >
        <div class="form-group group">
            <x-forms.listbox :is-clearable="true">
                <select
                    wire:model="form.encounter.classCode"
                    @change="
                        syncTypeWithClass($event.target.value);
                        syncEpisodeWithClass($event.target.value);
                    "
                    id="interactionClass"
                    class="input-select peer @error('form.encounter.classCode') input-error @enderror"
                    required
                    @disabled($this->isDischarge || $this->isHospitalizationRefusal)
                >
                    <option value="" selected>{{ __('forms.select') }}</option>
                    @foreach ($this->dictionaries['eHealth/encounter_classes'] as $key => $encounterClass)
                        <option value="{{ $key }}">{{ $encounterClass }}</option>
                    @endforeach
                </select>
            </x-forms.listbox>
            <label for="interactionClass" class="label required"> {{ __('encounters.interaction_class') }} </label>

            @error('form.encounter.classCode')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="form-group group">
            <x-forms.listbox :is-clearable="true">
                <select
                    wire:model="form.encounter.typeCode"
                    id="interactionType"
                    class="input-select peer @error('form.encounter.typeCode') input-error @enderror"
                    required
                    @disabled($this->isDischarge || $this->isHospitalizationRefusal)
                >
                    <option value="" selected>{{ __('forms.select') }}</option>
                    @foreach ($this->dictionaries['eHealth/encounter_types'] as $key => $encounterType)
                        <option
                            value="{{ $key }}"
                            x-show="allowedTypes().includes('{{ $key }}')"
                            :disabled="! allowedTypes().includes('{{ $key }}')"
                        >
                            {{ $encounterType }}
                        </option>
                    @endforeach
                </select>
            </x-forms.listbox>
            <label for="interactionType" class="label required"> {{ __('encounters.interaction_type') }} </label>

            @error('form.encounter.typeCode')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    {{-- Select episode type --}}
    <div
        x-data="{
            episodeType: $wire.entangle('episodeType'),
            episodeId: $wire.entangle('form.episode.id'),
            episodeTypeCode: $wire.entangle('form.episode.typeCode'),
            episodeName: $wire.entangle('form.episode.name'),
        }"
        class="mt-8"
    >
        <div class="mb-6 flex items-center space-x-6">
            <span class="text-sm font-bold text-gray-900 dark:text-white">{{ __('episodes.label') }}</span>
            <div class="flex items-center">
                <input
                    @change="
                        episodeType = 'existing';
                        episodeTypeCode = '';
                        episodeName = '';
                    "
                    id="existingEpisode"
                    type="radio"
                    value="existing"
                    name="episode"
                    class="default-radio"
                    :checked="episodeType === 'existing'"
                    @disabled($this->isHospitalizationRefusal || $this instanceof EncounterPackageEdit)
                />
                <label for="existingEpisode" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                    {{ __('encounters.episode_existing') }}
                </label>
            </div>
            <div class="flex items-center">
                <input
                    @change="
                        episodeType = 'new';
                        episodeId = '';
                        episodeTypeCode = '';
                        episodeName = '';
                    "
                    id="newEpisode"
                    type="radio"
                    value="new"
                    name="episode"
                    class="default-radio"
                    :checked="episodeType === 'new'"
                    @disabled($this instanceof EncounterPackageEdit)
                />
                <label for="newEpisode" class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300">
                    {{ __('encounters.episode_new') }}
                </label>
            </div>
        </div>

        <div x-show="episodeType === 'new'" x-transition>
            <div class="form-row-2">
                <div class="form-group group">
                    <input
                        wire:model="form.episode.name"
                        type="text"
                        name="episodeName"
                        id="episodeName"
                        class="input peer @error('form.episode.name') input-error @enderror"
                        placeholder=" "
                        required
                        autocomplete="off"
                    />
                    <label for="episodeName" class="label required"> {{ __('encounters.episode_name') }} </label>

                    @error('form.episode.name')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="form-group group">
                    <x-forms.listbox :is-clearable="true">
                        <select
                            wire:model="form.episode.typeCode"
                            id="episodeType"
                            class="input-select peer @error('form.episode.typeCode') input-error @enderror"
                            required
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($this->dictionaries['eHealth/episode_types'] as $key => $episodeType)
                                <option
                                    value="{{ $key }}"
                                    x-show="isEpisodeTypeAllowed($el.value)"
                                    :disabled="! isEpisodeTypeAllowed($el.value)"
                                >
                                    {{ $episodeType }}
                                </option>
                            @endforeach
                        </select>
                    </x-forms.listbox>
                    <label for="episodeType" class="label required"> {{ __('encounters.episode_type') }} </label>

                    @error('form.episode.typeCode')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </div>

        {{-- Existing episode type --}}
        <template x-if="episodeType === 'existing'">
            <div class="form-row-2" x-transition>
                <div class="form-group group">
                    <x-forms.listbox :is-clearable="true">
                        <select
                            wire:model.live="form.episode.id"
                            id="existingEpisodeId"
                            class="input-select peer @error('form.episode.id') input-error @enderror"
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($episodes as $key => $episode)
                                <option
                                    value="{{ $episode['uuid'] }}"
                                    data-episode-type="{{ data_get($episode, 'type.code') }}"
                                    x-show="isEpisodeTypeAllowed($el.dataset.episodeType)"
                                    :disabled="! isEpisodeTypeAllowed($el.dataset.episodeType)"
                                >
                                    {{ $episode['name'] }}
                                </option>
                            @endforeach
                        </select>
                    </x-forms.listbox>
                    <label for="existingEpisodeId" class="label required">
                        {{ __('encounters.episode_existing') }}
                    </label>

                    @error('form.episode.id')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </template>
    </div>
</div>
