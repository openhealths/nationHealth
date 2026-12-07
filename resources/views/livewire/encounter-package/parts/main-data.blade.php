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
        <x-forms.listbox
            :options="$this->dictionaries['eHealth/encounter_classes']"
            bind="form.encounter.classCode"
            :label="__('encounters.interaction_class')"
            :is-required="true"
            :is-disabled="($this->isDischarge || $this->isHospitalizationRefusal) ? 'true' : 'false'"
            x-init="$watch('selectedValue', value => { syncTypeWithClass(value); syncEpisodeWithClass(value) })"
            :is-clearable="true"
        />

        <div class="form-group group">
            <div
                x-listbox
                x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/encounter_types']) }"
                x-model="$wire.form.encounter.typeCode"
                x-effect="if ($listbox.isOpen) optionsMounted = true"
                class="encounter-listbox"
                :class="{ 'z-50': $listbox.isOpen }"
            >
                <button
                    x-listbox:button
                    type="button"
                    :id="'interactionType'"
                    :aria-labelledby="null"
                    :disabled="{{ $this->isDischarge || $this->isHospitalizationRefusal ? 'true' : 'false' }}"
                    :aria-invalid="@js($errors->has('form.encounter.typeCode'))"
                    class="input-select peer has-clear @error('form.encounter.typeCode') input-error @enderror"
                    x-text="choices[$wire.form.encounter.typeCode] ?? @js(__('forms.select'))"
                ></button>
                <button
                    type="button"
                    x-cloak
                    x-show="$wire.form.encounter.typeCode != null && $wire.form.encounter.typeCode !== ''"
                    :disabled="{{ $this->isDischarge || $this->isHospitalizationRefusal ? 'true' : 'false' }}"
                    @click="$wire.form.encounter.typeCode = ''; $el.previousElementSibling.focus()"
                    aria-label="{{ __('forms.clear_selection') }}"
                    class="dropdown-clear"
                >
                    @icon('close', 'size-4')
                </button>
                <ul x-listbox:options x-cloak :aria-labelledby="'interactionType'" data-package-choice x-required-choice="true" class="dropdown-panel">
                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                        {{ __('forms.select') }}
                    </li>
                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices).filter(([key]) => allowedTypes().includes(key)) : [])" :key="key">
                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                    </template>
                </ul>
            </div>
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
                    <div
                        x-listbox
                        x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/episode_types']) }"
                        x-model="$wire.form.episode.typeCode"
                        x-effect="if ($listbox.isOpen) optionsMounted = true"
                        class="encounter-listbox"
                        :class="{ 'z-50': $listbox.isOpen }"
                    >
                        <button
                            x-listbox:button
                            type="button"
                            :id="'episodeType'"
                            :aria-labelledby="null"
                            :aria-invalid="@js($errors->has('form.episode.typeCode'))"
                            class="input-select peer has-clear @error('form.episode.typeCode') input-error @enderror"
                            x-text="choices[$wire.form.episode.typeCode] ?? @js(__('forms.select'))"
                        ></button>
                        <button
                            type="button"
                            x-cloak
                            x-show="$wire.form.episode.typeCode != null && $wire.form.episode.typeCode !== ''"
                            @click="$wire.form.episode.typeCode = ''; $el.previousElementSibling.focus()"
                            aria-label="{{ __('forms.clear_selection') }}"
                            class="dropdown-clear"
                        >
                            @icon('close', 'size-4')
                        </button>
                        <ul x-listbox:options x-cloak :aria-labelledby="'episodeType'" data-package-choice x-required-choice="episodeType === 'new'" class="dropdown-panel">
                            <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                {{ __('forms.select') }}
                            </li>
                            <template x-for="[key, text] in (optionsMounted ? Object.entries(choices).filter(([key]) => isEpisodeTypeAllowed(key)) : [])" :key="key">
                                <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                            </template>
                        </ul>
                    </div>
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
                    <div
                        x-listbox
                        x-data="{
                            optionsMounted: false,
                            get choices() { return (Object.fromEntries($wire.episodes.filter(episode => isEpisodeTypeAllowed(episode.type?.code)).map(episode => [episode.uuid, episode.name]))) ?? {}; },

                            get choice() {
                                return $wire.form.episode.id;
                            },

                            set choice(value) {
                                if (value === $wire.form.episode.id) return;
                                $wire.form.episode.id = value;
                                $nextTick(() => {
                                    $wire.$commit()
                                });
                            }
                        }"
                        x-model="choice"
                        x-effect="if ($listbox.isOpen) optionsMounted = true"
                        class="encounter-listbox"
                        :class="{ 'z-50': $listbox.isOpen }"
                    >
                        <button
                            x-listbox:button
                            type="button"
                            :id="'existingEpisodeId'"
                            :aria-labelledby="null"
                            :aria-invalid="@js($errors->has('form.episode.id'))"
                            class="input-select peer has-clear @error('form.episode.id') input-error @enderror"
                            x-text="choices[$wire.form.episode.id] ?? @js(__('forms.select'))"
                        ></button>
                        <button
                            type="button"
                            x-cloak
                            x-show="$wire.form.episode.id != null && $wire.form.episode.id !== ''"
                            @click="choice = ''; $el.previousElementSibling.focus()"
                            aria-label="{{ __('forms.clear_selection') }}"
                            class="dropdown-clear"
                        >
                            @icon('close', 'size-4')
                        </button>
                        <ul x-listbox:options x-cloak :aria-labelledby="'existingEpisodeId'" class="dropdown-panel">
                            <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                {{ __('forms.select') }}
                            </li>
                            <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                            </template>
                        </ul>
                    </div>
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
