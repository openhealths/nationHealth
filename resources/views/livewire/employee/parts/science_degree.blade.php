<div class="relative overflow-x-auto">
    <fieldset
        class="fieldset"
        id="section-doctor-science-degree"
        :disabled="$wire.isPositionDataLocked ?? false"
        {{-- Avoid $wire.entangle on objects: Livewire JSON-clones via stringify and can RPC missing toJSON. --}}
        x-data="{
                  scienceDegree: {},
                  employeeType: $wire.entangle('form.employeeType'),
                  openModal: false,
                  modalScienceDegree: new ScienceDegree(),
                  isNew: null,
                  degreeDict: @js($this->dictionaries['SCIENCE_DEGREE']),
                  specDict: @js($this->dictionaries['SPECIALITY_TYPE']),
                  countryDict: @js($this->dictionaries['COUNTRY']),
                  isModalValid() {
                      return this.modalScienceDegree.degree
                          && this.modalScienceDegree.country
                          && this.modalScienceDegree.city
                          && this.modalScienceDegree.institutionName
                          && this.modalScienceDegree.speciality
                          && this.modalScienceDegree.diplomaNumber;
                  }
              }"
        x-init="
            const initial = $wire.get('form.doctor.scienceDegree');
            scienceDegree = initial && typeof initial === 'object' ? { ...initial } : {};
            $watch('scienceDegree', (val) => {
                $wire.set('form.doctor.scienceDegree', val && typeof val === 'object' ? { ...val } : {}, false);
            });
        "
    >
        <legend class="legend">
            <h2>{{ __('forms.science_degree') }}</h2>
        </legend>

        @error('form.doctor.scienceDegree')
            <p class="text-error -mt-2 mb-4">{{ $message }}</p>
        @enderror

        <div class="contents overflow-x-auto group-disabled/employee:block">
            <table class="table-input w-full">
                <thead class="thead-input">
                    <tr>
                        <th class="th-input">{{ __('forms.degree') }}</th>
                        <th class="th-input">{{ __('forms.country') }}</th>
                        <th class="th-input">{{ __('forms.city') }}</th>
                        <th class="th-input">{{ __('forms.issuedDate') }}</th>
                        <th class="th-input">{{ __('forms.institutionName') }}</th>
                        <th class="th-input">{{ __('forms.speciality') }}</th>
                        <th class="th-input">{{ __('forms.diplomaNumber') }}</th>
                        <th class="th-input">{{ __('forms.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-if="scienceDegree && scienceDegree.degree">
                        <tr>
                            <td class="td-input" x-text="degreeDict[scienceDegree.degree] ?? scienceDegree.degree"></td>
                            <td class="td-input" x-text="countryDict[scienceDegree.country]"></td>
                            <td class="td-input" x-text="scienceDegree.city"></td>
                            <td class="td-input" x-text="scienceDegree.issuedDate"></td>
                            <td class="td-input" x-text="scienceDegree.institutionName"></td>
                            <td class="td-input" x-text="specDict[scienceDegree.speciality] ?? scienceDegree.speciality"></td>
                            <td class="td-input" x-text="scienceDegree.diplomaNumber"></td>
                            <td class="td-input">
                                <div
                                    x-data="{ openDropdown: false }"
                                    @keydown.escape.prevent.stop="openDropdown = false"
                                    @focusin.window="! $refs.panel.contains($event.target) && (openDropdown = false)"
                                    x-id="['dropdown-button']"
                                    class="relative"
                                >
                                    {{-- Головна кнопка для випадаючого меню --}}
                                    <button
                                        x-ref="button"
                                        @click="openDropdown = ! openDropdown"
                                        :aria-expanded="openDropdown"
                                        :aria-controls="$id('dropdown-button')"
                                        type="button"
                                        class="cursor-pointer"
                                    >
                                        {{-- Іконка редагування, яка тепер відкриває меню --}}
                                        @icon('edit-user-outline', 'svg-hover-action h-6 w-6')
                                    </button>

                                    {{-- Панель випадаючого меню --}}
                                    <div
                                        x-ref="panel"
                                        x-show="openDropdown"
                                        x-transition.origin.top.left
                                        @click.outside="openDropdown = false"
                                        :id="$id('dropdown-button')"
                                        class="dropdown-panel absolute"
                                        style="left: -120%; display: none"
                                    >
                                        {{-- Кнопка "Редагувати" --}}
                                        <button
                                            type="button"
                                            @click.prevent="
                                                openModal = true;
                                                if (isNew !== false) {
                                                    isNew = false;
                                                    modalScienceDegree = new ScienceDegree(scienceDegree);
                                                    modalScienceDegree.speciality = specDict[scienceDegree.speciality] ?? scienceDegree.speciality;
                                                }
                                                openDropdown = false;
                                            "
                                            class="dropdown-button"
                                        >
                                            {{ __('forms.edit') }}
                                        </button>

                                        {{-- Кнопка "Видалити" --}}
                                        <button
                                            type="button"
                                            @click.prevent="
                                                scienceDegree = {};
                                                openDropdown = false;
                                            "
                                            class="dropdown-button dropdown-delete"
                                        >
                                            {{ __('forms.delete') }}
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <template x-if="! scienceDegree || ! scienceDegree.degree">
            <div>
                <button
                    type="button"
                    @click.prevent="
                        openModal = true;
                        if (isNew !== true) {
                            isNew = true;
                            modalScienceDegree = new ScienceDegree({ country: 'UA' });
                        }
                    "
                    class="item-add my-5"
                >
                    {{ __('forms.addScienceDegree') }}
                </button>
            </div>
        </template>

        <template x-teleport="body" wire:ignore>
            <div
                data-employee-modal
                wire:ignore.self
                x-show="openModal"
                style="display: none"
                @keydown.escape="
                    (() => {
                        if (
                            ! $event.defaultPrevented &&
                            ! $event.isComposing &&
                            $event.keyCode !== 229 &&
                            ! $event.altKey &&
                            ! $event.ctrlKey &&
                            ! $event.metaKey &&
                            ! $event.shiftKey
                        ) {
                            $event.preventDefault();
                            $event.stopPropagation();
                            openModal = false;
                        }
                    })()
                "
                role="dialog"
                aria-modal="true"
                x-id="['modal-title']"
                :aria-labelledby="$id('modal-title')"
                class="modal"
            >
                <div wire:ignore.self x-show="openModal" x-transition.opacity class="fixed inset-0 bg-black/25"></div>
                <div
                    x-data="{ pressedOnBackdrop: false }"
                    @pointerdown="pressedOnBackdrop = $event.target === $el"
                    @pointercancel="pressedOnBackdrop = false"
                    @click.self="if (pressedOnBackdrop && ! $event.defaultPrevented) openModal = false;"
                    wire:ignore.self
                    x-show="openModal"
                    x-transition
                    class="modal-wrapper"
                >
                    <div
                        wire:ignore.self
                        @click.stop
                        x-trap.noscroll.inert="openModal"
                        class="modal-content h-fit w-full max-w-4xl rounded-2xl bg-white shadow-lg"
                    >
                        <h3 class="modal-header" :id="$id('modal-title')">
                            <span x-text="isNew ? '{{ __('forms.addScienceDegree') }}' : '{{ __('forms.edit') . ' ' . __('forms.science_degree') }}'"></span>
                        </h3>

                        <div wire:ignore data-employee-datepicker-container class="relative"></div>
                        <form @submit.prevent.stop>
                            <div class="form-row-modal">
                                <div>
                                    <label for="scienceDegreeDegree" class="label-modal"
                                        >{{ __('forms.degree') }} <span class="text-red-600"> *</span></label>
                                    <select
                                        x-model="modalScienceDegree.degree"
                                        id="scienceDegreeDegree"
                                        class="input-modal"
                                        required
                                    >
                                        <option value="">{{ __('forms.select_level') }}</option>
                                        @foreach ($this->scienceDegreeOptions as $degreeValue => $degreeDescription)
                                            <option value="{{ $degreeValue }}">{{ $degreeDescription }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label for="scienceDegreeCountry" class="label-modal"
                                        >{{ __('forms.country') }} <span class="text-red-600"> *</span></label>
                                    <select
                                        x-model="modalScienceDegree.country"
                                        id="scienceDegreeCountry"
                                        class="input-modal"
                                        required
                                    >
                                        @foreach ($this->dictionaries['COUNTRY'] as $countryValue => $countryDescription)
                                            <option value="{{ $countryValue }}">{{ $countryDescription }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label for="scienceCity" class="label-modal"
                                        >{{ __('forms.city') }} <span class="text-red-600"> *</span></label>
                                    <input
                                        x-model="modalScienceDegree.city"
                                        type="text"
                                        id="scienceCity"
                                        class="input-modal"
                                        required
                                    />
                                </div>
                                <div class="relative">
                                    <svg class="svg-input pointer-events-none absolute !top-2/3 left-1 -translate-y-1/2 transform" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M6 5V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h1a2 2 0 0 1 2 2v2H3V7a2 2 0 0 1 2-2h1ZM3 19v-8h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Zm5-6a1 1 0 1 0 0 2h8a1 1 0 1 0 0-2H8Z" clip-rule="evenodd" />
                                    </svg>
                                    <label for="scienceDegreeIssuedDate" class="label-modal"
                                        >{{ __('forms.issuedDate') }}</label>
                                    <input
                                        x-model="modalScienceDegree.issuedDate"
                                        datepicker-format="{{ frontendDateFormat() }}"
                                        type="text"
                                        name="scienceDegreeIssuedDate"
                                        id="scienceDegreeIssuedDate"
                                        class="input-modal datepicker-input"
                                        autocomplete="off"
                                    />
                                </div>
                                <div>
                                    <label for="scienceDegreeInstitutionName" class="label-modal"
                                        >{{ __('forms.institutionName') }} <span class="text-red-600"> *</span></label>
                                    <input
                                        x-model="modalScienceDegree.institutionName"
                                        type="text"
                                        id="scienceDegreeInstitutionName"
                                        class="input-modal"
                                        required
                                    />
                                </div>
                                <div>
                                    <label for="scienceDegreeSpeciality" class="label-modal"
                                        >{{ __('forms.speciality') }} <span class="text-red-600"> *</span></label>
                                    <input
                                        type="text"
                                        x-model="modalScienceDegree.speciality"
                                        id="scienceDegreeSpeciality"
                                        class="input-modal"
                                        maxlength="255"
                                        required
                                    />
                                </div>
                                <div>
                                    <label
                                        for="scienceDegreeDiplomaNumber"
                                        class="label-modal"
                                    >{{ __('forms.diplomaNumber') }}</label>
                                    <input
                                        x-model="modalScienceDegree.diplomaNumber"
                                        type="text"
                                        id="scienceDegreeDiplomaNumber"
                                        class="input-modal"
                                    />
                                </div>
                            </div>
                            <p class="mb-2 text-sm text-gray-400">{{ __('forms.form_required_note') }}</p>
                            <div class="mt-6 flex flex-row items-center gap-4 border-t border-gray-200 pt-6">
                                <button type="button" @click="openModal = false" class="button-minor">
                                    {{ __('forms.cancel') }}
                                </button>
                                <button
                                    type="button"
                                    @click.prevent="
                                        scienceDegree = { ...modalScienceDegree };
                                        openModal = false;
                                        isNew = null;
                                    "
                                    class="button-primary"
                                    :class="{ 'opacity-50 cursor-not-allowed': ! isModalValid() }"
                                    :disabled="! isModalValid()"
                                >
                                    {{ __('forms.save') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </template>
    </fieldset>
</div>

<script>
    window.ScienceDegree ??= class ScienceDegree {
        degree = '';
        country = 'UA';
        city = '';
        issuedDate = '';
        institutionName = '';
        speciality = '';
        diplomaNumber = '';

        constructor(obj = null) {
            if (obj) {
                Object.assign(this, obj);
            }
        }
    };
</script>
