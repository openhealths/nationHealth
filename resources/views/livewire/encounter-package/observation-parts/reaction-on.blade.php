<fieldset class="fieldset">
    <legend class="legend">{{ __('observations.reaction_on') }}</legend>

    <div>
        @unless ($isReadonly)
            <template x-if="! modalObservation.reactionOn">
                <button type="button" class="item-add my-5" @click.prevent="openReactionDrawer()">
                    {{ __('observations.reaction_on_add') }}
                </button>
            </template>
        @endunless

        <template x-if="modalObservation.reactionOn">
            <div class="overflow-x-auto">
                <table class="table-input w-inherit">
                    <thead class="thead-input">
                        <tr>
                            <th scope="col" class="th-input w-[15%] uppercase">{{ __('forms.date') }}</th>
                            <th scope="col" class="th-input w-[20%] uppercase">{{ __('forms.type') }}</th>
                            <th scope="col" class="th-input w-[55%] uppercase">{{ __('forms.name') }}</th>
                            <th scope="col" class="th-input w-[10%] text-center uppercase">{{ __('forms.action') }}</th>
                        </tr>
                    </thead>

                    <tbody>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <td
                                class="td-input text-[14px] text-gray-900 dark:text-gray-300"
                                x-text="selectedReactionImmunization()?.date || '—'"
                            ></td>

                            <td class="td-input text-[14px] text-gray-900 dark:text-gray-300">
                                {{ __('immunizations.label') }}
                            </td>

                            <td
                                class="td-input text-[14px] text-gray-900 dark:text-white"
                                x-text="reactionImmunizationName(selectedReactionImmunization())"
                            ></td>

                            <td class="td-input text-center">
                                @unless ($isReadonly)
                                    <button
                                        type="button"
                                        @click.prevent="removeReactionImmunization()"
                                        class="inline-flex cursor-pointer items-center justify-center p-1 text-gray-400 transition-colors hover:text-red-500 dark:text-gray-500 dark:hover:text-red-500"
                                    >
                                        @icon('delete', 'w-5 h-5')
                                    </button>
                                @endunless
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </div>
</fieldset>

<x-dialog-drawer
    x-model="showReactionDrawer"
    maxWidth="4/5"
    backdropClickThrough="true"
    stopClickPropagation="true"
    zIndex="70"
    panelZIndex="71"
>
    <x-slot name="title">{{ __('observations.search_medical_records') }}</x-slot>

    <div class="mt-2 mb-4 flex items-center gap-1.5 pl-1 font-bold text-gray-900 dark:text-gray-100">
        @icon('search-outline', 'w-5 h-5 text-gray-800 dark:text-gray-200')
        <span class="text-base">{{ __('observations.records_search') }}</span>
    </div>

    <div class="mb-8 grid grid-cols-1 gap-6 md:grid-cols-2">
        <div class="form-group group">
            <input
                type="text"
                id="reactionMedicalRecordType"
                class="input peer w-full"
                value="{{ __('immunizations.label') }}"
                disabled
                placeholder=" "
            />

            <label for="reactionMedicalRecordType" class="label">
                {{ mb_ucfirst(__('medical-events.medical_records_type')) }}
            </label>
        </div>

        <div class="form-group group">
            @if (($context ?? 'encounter') === 'encounter')
                <div
                    x-listbox
                    x-data="{
                        optionsMounted: false,
                        choices: @js(collect($this->episodes)->mapWithKeys(fn (array $episode) => [$episode['uuid'] => $episode['name'] . ' (' . mb_strtolower(__('episodes.status.active')) . ') від ' . convertToAppDateFormat(data_get($episode, 'period.start'))])->all()),

                        get choice() {
                            return reactionEpisodeId;
                        },

                        set choice(value) {
                            if (value === reactionEpisodeId) return;
                            reactionEpisodeId = value;
                            $nextTick(() => {
                                loadReactionImmunizations()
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
                        :id="'reactionEpisodeId'"
                        :aria-labelledby="null"
                        class="input-select peer has-clear"
                        x-text="choices[reactionEpisodeId] ?? @js(__('forms.select'))"
                    ></button>
                    <button
                        type="button"
                        x-cloak
                        x-show="reactionEpisodeId != null && reactionEpisodeId !== ''"
                        @click="choice = ''; $el.previousElementSibling.focus()"
                        aria-label="{{ __('forms.clear_selection') }}"
                        class="dropdown-clear"
                    >
                        @icon('close', 'size-4')
                    </button>
                    <ul x-listbox:options x-cloak :aria-labelledby="'reactionEpisodeId'" class="dropdown-panel">
                        <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                            {{ __('forms.select') }}
                        </li>
                        <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                            <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                        </template>
                    </ul>
                </div>
            @else
                <select
                    x-model="reactionEpisodeId"
                    id="reactionEpisodeId"
                    class="input-select peer w-full"
                    @change="loadReactionImmunizations()"
                >
                    <option value="">{{ __('forms.select') }}</option>

                    @foreach ($this->episodes as $episode)
                        <option value="{{ data_get($episode, 'uuid') }}">
                            {{ data_get($episode, 'name') }} ({{ mb_strtolower(__('episodes.status.active')) }}) від {{ convertToAppDateFormat(data_get($episode, 'period.start')) }}
                        </option>
                    @endforeach
                </select>
            @endif

            <label for="reactionEpisodeId" class="label"> {{ __('episodes.label') }} </label>
        </div>
    </div>

    <div class="table-scroll">
    <table class="table-input w-inherit">
        <thead class="thead-input">
            <tr>
                <th scope="col" class="th-input w-[15%] uppercase">{{ __('forms.date') }}</th>
                <th scope="col" class="th-input w-[20%] uppercase">{{ __('forms.type') }}</th>
                <th scope="col" class="th-input w-[55%] uppercase">{{ __('forms.name') }}</th>
                <th scope="col" class="th-input w-[10%] text-center uppercase">{{ __('forms.action') }}</th>
            </tr>
        </thead>

        <tbody>
            <template x-for="immunization in reactionCandidates()" :key="immunization.uuid">
                <tr class="border-b border-gray-200 transition-colors hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800/40">
                    <td
                        class="td-input text-[14px] text-gray-900 dark:text-gray-300"
                        x-text="immunization.date || '—'"
                    ></td>

                    <td class="td-input text-[14px] text-gray-900 dark:text-gray-300">
                        {{ __('immunizations.label') }}
                    </td>

                    <td
                        class="td-input text-[14px] text-gray-900 dark:text-white"
                        x-text="reactionImmunizationName(immunization)"
                    ></td>

                    <td class="td-input text-center">
                        <button
                            type="button"
                            @click.prevent="selectReactionImmunization(immunization)"
                            class="inline-flex cursor-pointer items-center justify-center p-1 text-gray-900 transition-colors hover:text-blue-600 dark:text-white dark:hover:text-blue-400"
                        >
                            @icon('plus-circle', 'w-6 h-6')
                        </button>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
    </div>

    <div
        x-show="reactionHasSearched && ! reactionLoading && reactionCandidates().length === 0"
        x-cloak
        class="py-8 text-center text-gray-500 dark:text-gray-400"
    >
        {{ __('forms.nothing_found') }}
    </div>

    <div class="mt-8 flex justify-start">
        <button type="button" class="button-minor" @click="showReactionDrawer = false">{{ __('forms.cancel') }}</button>
    </div>
</x-dialog-drawer>
