<div class="relative overflow-x-auto">
    <fieldset
        class="fieldset"
        id="section-doctor-educations"
        :disabled="$wire.isPositionDataLocked ?? false"
        x-data="{
                  educations: [],
                  employeeType: $wire.entangle('form.employeeType'),
                  employeeTypeDegrees: @js($this->employeeTypeDegrees),
                  openModal: false,
                  modalEducation: new Education(),
                  newEducation: false,
                  item: null,
                  specDict: @js($this->dictionaries['SPECIALITY_TYPE']),
                  degreeDict: @js($this->dictionaries['EDUCATION_DEGREE']),
                  countryDict: @js($this->dictionaries['COUNTRY']),
                  isModalValid() {
                      return this.modalEducation.country
                          && this.modalEducation.city
                          && this.modalEducation.institutionName
                          && this.modalEducation.speciality
                          && this.modalEducation.degree
                          && this.modalEducation.diplomaNumber
                          && this.modalEducation.issuedDate;
                  }
              }"
        x-init="
            (() => {
                const initial = $wire.get('form.doctor.educations');
                educations = Array.isArray(initial) ? JSON.parse(JSON.stringify(initial)) : [];
            })();
            $watch('educations', (val) => {
                $wire.set('form.doctor.educations', Array.isArray(val) ? JSON.parse(JSON.stringify(val)) : [], false);
            });
        "
    >
        <legend class="legend">
            <h2>{{ __('forms.education') }}</h2>
        </legend>

        @error('form.doctor.educations')
            <p class="text-error -mt-2 mb-4">{{ $message }}</p>
        @enderror

        <div class="contents overflow-x-auto group-disabled/employee:block">
            <table class="table-input w-inherit">
                <thead class="thead-input">
                    <tr>
                        <th scope="col" class="th-input">{{ __('forms.country') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.city') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.institutionName') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.speciality') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.degree') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.issuedDate') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.diplomaNumber') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(education, index) in educations" :key="index">
                        <tr>
                            <td class="td-input" x-text="countryDict[education.country]"></td>
                            <td class="td-input" x-text="education.city"></td>
                            <td class="td-input" x-text="education.institutionName"></td>
                            <td class="td-input" x-text="specDict[education.speciality] ?? education.speciality"></td>
                            <td class="td-input" x-text="degreeDict[education.degree] ?? education.degree"></td>
                            <td class="td-input" x-text="education.issuedDate"></td>
                            <td class="td-input" x-text="education.diplomaNumber"></td>
                            <td class="td-input">
                                <div
                                    x-data="{ openDropdown: false }"
                                    @keydown.escape.prevent.stop="openDropdown = false"
                                    @focusin.window="! $refs.panel.contains($event.target) && (openDropdown = false)"
                                    class="relative"
                                >
                                    <button
                                        x-ref="button"
                                        @click="openDropdown = ! openDropdown"
                                        :aria-expanded="openDropdown"
                                        type="button"
                                        class="cursor-pointer"
                                    >
                                        @icon('edit-user-outline', 'svg-hover-action h-6 w-6')
                                    </button>

                                    {{-- Dropdown Panel --}}
                                    <div
                                        x-ref="panel"
                                        x-show="openDropdown"
                                        x-transition.origin.top.left
                                        @click.outside="openDropdown = false"
                                        class="dropdown-panel absolute"
                                        style="left: -120%; display: none"
                                    >
                                        <button
                                            type="button"
                                            @click.prevent="
                                                openModal = true;
                                                if (newEducation !== false || item !== index) {
                                                    item = index;
                                                    modalEducation = new Education(education);
                                                    modalEducation.speciality = specDict[education.speciality] ?? education.speciality;
                                                    newEducation = false;
                                                }
                                                openDropdown = false;
                                            "
                                            class="dropdown-button"
                                        >
                                            {{ __('forms.edit') }}
                                        </button>

                                        <button
                                            type="button"
                                            @click.prevent="
                                                educations.splice(index, 1);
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

        <div>
            <button
                type="button"
                @click="
                    openModal = true;
                    if (newEducation !== true) {
                        newEducation = true;
                        modalEducation = new Education({ country: 'UA' });
                    }
                "
                @click.prevent
                class="item-add my-5"
            >
                {{ __('forms.addEducation') }}
            </button>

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
                    <div
                        wire:ignore.self
                        x-show="openModal"
                        x-transition.opacity
                        class="fixed inset-0 bg-black/25"
                    ></div>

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
                            class="modal-content h-fit w-full max-w-6xl rounded-2xl bg-white shadow-lg"
                        >
                            <h3 class="modal-header" :id="$id('modal-title')">
                                <span x-text="newEducation ? '{{ __('forms.addEducation') }}' : '{{ __('forms.edit') . ' ' . __('forms.education') }}'"></span>
                            </h3>

                            <div wire:ignore data-employee-datepicker-container class="relative"></div>
                            <form @submit.prevent.stop>
                                <div class="form-row-modal">
                                    <div>
                                        <label for="educationCountry" class="label-modal"
                                            >{{ __('forms.country') }}<span class="text-red-600"> *</span></label>
                                        <select
                                            x-model="modalEducation.country"
                                            id="educationCountry"
                                            class="input-modal"
                                            required
                                        >
                                            @foreach ($this->dictionaries['COUNTRY'] as $countryValue => $countryDescription)
                                                <option value="{{ $countryValue }}">{{ $countryDescription }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label for="educationCity" class="label-modal"
                                            >{{ __('forms.city') }}<span class="text-red-600"> *</span></label>
                                        <input
                                            x-model="modalEducation.city"
                                            type="text"
                                            id="educationCity"
                                            class="input-modal"
                                            required
                                        />
                                    </div>
                                    <div>
                                        <label for="educationInstitutionName" class="label-modal"
                                            >{{ __('forms.institutionName') }}
                                            <span class="text-red-600"> *</span></label>
                                        <input
                                            x-model="modalEducation.institutionName"
                                            type="text"
                                            id="educationInstitutionName"
                                            class="input-modal"
                                            required
                                        />
                                    </div>
                                    <div>
                                        <label for="educationSpeciality" class="label-modal"
                                            >{{ __('forms.speciality') }} <span class="text-red-600"> *</span></label>
                                        <input type="text" x-model="modalEducation.speciality" id="educationSpeciality" class="input-modal" maxlength="255" required />
                                    </div>
                                    <div>
                                        <label for="educationDegree" class="label-modal"
                                            >{{ __('forms.degree') }} <span class="text-red-600"> *</span></label>
                                        <select
                                            x-model="modalEducation.degree"
                                            id="educationDegree"
                                            class="input-modal"
                                            required
                                        >
                                            <option value="">{{ __('forms.select_level') }}</option>
                                            <template x-if="employeeType && employeeTypeDegrees[employeeType]">
                                                <template
                                                    x-for="(degreeName, degreeKey) in employeeTypeDegrees[employeeType]"
                                                    :key="degreeKey"
                                                >
                                                    <option :value="degreeKey" x-text="degreeName"></option>
                                                </template>
                                            </template>
                                        </select>
                                    </div>
                                    <div class="relative">
                                        <svg class="svg-input pointer-events-none absolute !top-2/3 left-1 -translate-y-1/2 transform" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M6 5V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h1a2 2 0 0 1 2 2v2H3V7a2 2 0 0 1 2-2h1ZM3 19v-8h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Zm5-6a1 1 0 1 0 0 2h8a1 1 0 1 0 0-2H8Z" clip-rule="evenodd" />
                                        </svg>
                                        <label for="educationIssuedDate" class="label-modal"
                                            >{{ __('forms.issuedDate') }}</label>
                                        <input
                                            x-model="modalEducation.issuedDate"
                                            datepicker-format="{{ frontendDateFormat() }}"
                                            type="text"
                                            name="educationIssuedDate"
                                            id="educationIssuedDate"
                                            class="input-modal datepicker-input"
                                            autocomplete="off"
                                        />
                                    </div>
                                    <div>
                                        <label for="educationDiplomaNumber" class="label-modal"
                                            >{{ __('forms.diplomaNumber') }} <span class="text-red-600"> *</span></label>
                                        <input
                                            x-model="modalEducation.diplomaNumber"
                                            type="text"
                                            id="educationDiplomaNumber"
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
                                            newEducation
                                                ? educations.push({ ...modalEducation })
                                                : (educations[item] = { ...modalEducation });
                                            openModal = false;
                                            newEducation = null;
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
        </div>
    </fieldset>
</div>

<script>
    window.Education ??= class Education {
        country = '';
        city = '';
        institutionName = '';
        speciality = '';
        degree = '';
        issuedDate = '';
        diplomaNumber = '';

        constructor(obj = null) {
            if (obj) {
                Object.assign(this, obj);
            }
        }
    };
</script>
