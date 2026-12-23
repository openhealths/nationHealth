<div class="relative overflow-x-auto">
    <fieldset
        class="fieldset"
        id="section-doctor-specialities"
        :disabled="$wire.isPositionDataLocked ?? false"
        x-data="{
            specialities: [],
            employeeType: $wire.entangle('form.employeeType'),
            employeeTypeSpecialities: @js($this->employeeTypeSpecialities),
            employeeTypeLevels: @js($this->employeeTypeLevels),
            employeeTypeSpecQualifications: @js($this->employeeTypeSpecQualifications),
            activeSpecialities: @js($this->activeSpecialities),
            activeSpecialityLevels: @js($this->activeSpecialityLevels),
            activeSpecQualifications: @js($this->activeSpecQualifications),
            openModal: false,
            modalSpeciality: new Speciality(),
            newSpeciality: false,
            item: null,
            primaryConflict: false,
            primaryLocked: false,
            additionalSpecialitiesOpen: false,
            specDict: @js($this->dictionaries['SPECIALITY_TYPE']),
            levelDict: @js($this->dictionaries['SPECIALITY_LEVEL']),
            specQualDict: @js($this->dictionaries['SPEC_QUALIFICATION_TYPE']),

            currentEmployeeType() {
                return this.$wire?.form?.employeeType ?? this.employeeType;
            },

            availableSpecialities() {
                if (! this.isPrimary(this.modalSpeciality)) {
                    return this.activeSpecialities;
                }

                return this.employeeTypeSpecialities[this.currentEmployeeType()] ?? {};
            },

            availableLevels() {
                if (! this.isPrimary(this.modalSpeciality)) {
                    return this.activeSpecialityLevels;
                }

                return this.employeeTypeLevels[this.currentEmployeeType()] ?? {};
            },

            availableSpecQualifications() {
                if (! this.isPrimary(this.modalSpeciality)) {
                    return this.activeSpecQualifications;
                }

                return this.employeeTypeSpecQualifications[this.currentEmployeeType()] ?? {};
            },

            isLegacySpeciality() {
                return Boolean(
                    this.modalSpeciality.speciality
                        && ! this.availableSpecialities()[this.modalSpeciality.speciality]
                );
            },

            handlePrimaryToggle() {
                this.primaryConflict = this.modalSpeciality.specialityOfficio && ! this.canMarkAsPrimary();

                if (! this.isPrimary(this.modalSpeciality)) {
                    return;
                }

                if (this.modalSpeciality.speciality && ! this.availableSpecialities()[this.modalSpeciality.speciality]) {
                    this.modalSpeciality.speciality = '';
                }

                if (this.modalSpeciality.level && ! this.availableLevels()[this.modalSpeciality.level]) {
                    this.modalSpeciality.level = '';
                }

                if (
                    this.modalSpeciality.qualificationType
                    && ! this.availableSpecQualifications()[this.modalSpeciality.qualificationType]
                ) {
                    this.modalSpeciality.qualificationType = '';
                }
            },

            isModalValid() {
                return this.modalSpeciality.speciality
                    && this.modalSpeciality.attestationName
                    && this.modalSpeciality.level
                    && this.modalSpeciality.qualificationType
                    && this.modalSpeciality.attestationDate
                    && this.modalSpeciality.certificateNumber;
            },

            isPrimary(speciality) {
                const value = speciality.specialityOfficio ?? speciality.speciality_officio;
                return value === true || value === 1 || value === '1';
            },

            isPrimaryLocked(speciality) {
                return this.primaryLocked && Boolean(speciality) && this.isPrimary(speciality);
            },

            isModalPrimaryLocked() {
                return ! this.newSpeciality && this.isPrimaryLocked(this.specialities[this.item]);
            },

            specialityEntries(primary) {
                return this.specialities
                    .map((speciality, index) => ({ speciality, index }))
                    .filter(({ speciality }) => this.isPrimary(speciality) === primary);
            },

            hasOtherPrimary(excludeIndex = null) {
                return (this.specialities || []).some((speciality, index) => {
                    if (excludeIndex !== null && index === excludeIndex) {
                        return false;
                    }

                    return this.isPrimary(speciality);
                });
            },

            canMarkAsPrimary() {
                return ! this.hasOtherPrimary(this.newSpeciality ? null : this.item);
            },

            isPrimaryToggleDisabled() {
                return this.isModalPrimaryLocked()
                    || (! this.canMarkAsPrimary() && ! this.modalSpeciality.specialityOfficio);
            },

            openAddSpecialityModal() {
                if (this.newSpeciality !== true) {
                    this.primaryConflict = false;
                    this.newSpeciality = true;
                    this.modalSpeciality = new Speciality();
                    if (this.hasOtherPrimary()) {
                        this.modalSpeciality.specialityOfficio = false;
                        this.primaryConflict = true;
                    }
                }
                this.openModal = true;
            },

            saveSpeciality() {
                this.primaryConflict = false;
                if (this.modalSpeciality.specialityOfficio && ! this.canMarkAsPrimary()) {
                    this.primaryConflict = true;
                    return;
                }

                if (this.newSpeciality) {
                    this.specialities.push({ ...this.modalSpeciality });
                } else {
                    this.specialities[this.item] = { ...this.modalSpeciality };
                }
                if (! this.isPrimary(this.modalSpeciality)) {
                    this.additionalSpecialitiesOpen = true;
                }
                this.openModal = false;
                this.newSpeciality = null;
            }
        }"
        x-init="
            (() => {
                const initial = $wire.get('form.doctor.specialities');
                specialities = Array.isArray(initial) ? JSON.parse(JSON.stringify(initial)) : [];
                primaryLocked = @js($this->isCorePositionDataLocked) && specialityEntries(true).length > 0;
            })();
            $watch('employeeType', () => handlePrimaryToggle());
            $watch('specialities', (val) => {
                $wire.set('form.doctor.specialities', Array.isArray(val) ? JSON.parse(JSON.stringify(val)) : [], false);
            });
        "
    >
        <legend class="legend">
            <h2>{{ __('forms.specialities') }}</h2>
        </legend>

        @error('form.doctor.specialities')
            <p class="text-error -mt-2 mb-4">{{ $message }}</p>
        @enderror

        <p class="text-error mb-4" x-cloak x-show="specialityEntries(true).length > 1">
            {{ __('employees.multiple_position_specialities') }}
        </p>

        @foreach ([true, false] as $primaryGroup)
            @if ($primaryGroup)
                <h3 class="mb-3 font-semibold">{{ __('employees.position_speciality') }}</h3>
                <p class="mb-3 text-sm text-gray-500" x-show="specialityEntries(true).length === 0">
                    {{ __('employees.no_position_speciality') }}
                </p>
            @else
                <details
                    class="mt-6"
                    :open="additionalSpecialitiesOpen"
                    @toggle="additionalSpecialitiesOpen = $el.open"
                    x-show="specialityEntries(false).length > 0"
                    x-cloak
                >
                    <summary class="mb-3 cursor-pointer font-semibold">
                        {{ __('employees.additional_person_specialities') }} (<span
                            x-text="specialityEntries(false).length"
                        ></span
                        >)
                    </summary>
                    <p class="mb-3 text-sm text-gray-500">{{ __('employees.shared_specialities_notice') }}</p>
            @endif

            <div class="contents overflow-x-auto group-disabled/employee:block">
                <table class="table-input w-full" data-speciality-group="{{ $primaryGroup ? 'position' : 'person' }}">
                    <thead class="thead-input">
                        <tr>
                            <th class="th-input">{{ __('forms.speciality') }}</th>
                            <th class="th-input">{{ __('forms.issued_by') }}</th>
                            <th class="th-input">{{ __('forms.speciality_level') }}</th>
                            <th class="th-input">{{ __('forms.qualificationType') }}</th>
                            <th class="th-input">{{ __('forms.speciality_officio') }}</th>
                            <th class="th-input">{{ __('forms.certificate_number') }}</th>
                            <th class="th-input">{{ __('forms.attestation_date') }}</th>
                            <th class="th-input">{{ __('forms.valid_until') }}</th>
                            <th class="th-input">{{ __('forms.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="{ speciality, index } in specialityEntries(@js($primaryGroup))" :key="index">
                            <tr>
                                <td class="td-input" x-text="specDict[speciality.speciality] ?? speciality.speciality"></td>
                                <td class="td-input" x-text="speciality.attestationName"></td>
                                <td class="td-input" x-text="levelDict[speciality.level] ?? speciality.level"></td>
                                <td class="td-input" x-text="specQualDict[speciality.qualificationType] ?? speciality.qualificationType ?? '—'"></td>
                                <td class="td-input text-left">
                                    <template x-if="isPrimary(speciality)">
                                        <svg class="h-6 w-6 text-green-500" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 11.917 9.724 16.5 19 7.5" />
                                        </svg>
                                    </template>
                                    <template x-if="! isPrimary(speciality)">
                                        <svg class="h-6 w-6 text-red-500" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18 17.94 6M18 18 6.06 6" />
                                        </svg>
                                    </template>
                                </td>
                                <td class="td-input" x-text="speciality.certificateNumber"></td>
                                <td class="td-input" x-text="speciality.attestationDate"></td>
                                <td class="td-input" x-text="speciality.validToDate"></td>
                                <td class="td-input">
                                    <div
                                        x-data="{ openDropdown: false }"
                                        @keydown.escape.prevent.stop="openDropdown = false"
                                        @focusin.window="! $refs.panel.contains($event.target) && (openDropdown = false)"
                                        x-id="['dropdown-button']"
                                        class="relative"
                                    >
                                        <button
                                            x-ref="button"
                                            @click="openDropdown = ! openDropdown"
                                            :aria-expanded="openDropdown"
                                            :aria-controls="$id('dropdown-button')"
                                            type="button"
                                            class="cursor-pointer"
                                            x-show="! speciality.specialityOfficio || ! ($wire.isPositionDataLocked ?? false)"
                                        >
                                            @icon('edit-user-outline', 'svg-hover-action h-6 w-6')
                                        </button>

                                        <div
                                            x-ref="panel"
                                            x-show="openDropdown"
                                            x-transition.origin.top.left
                                            @click.outside="openDropdown = false"
                                            :id="$id('dropdown-button')"
                                            class="dropdown-panel absolute"
                                            style="left: -120%; display: none"
                                        >
                                            <button
                                                type="button"
                                                @click.prevent="
                                                    openModal = true;
                                                    if (newSpeciality !== false || item !== index) {
                                                        item = index;
                                                        modalSpeciality = new Speciality(speciality);
                                                        newSpeciality = false;
                                                        primaryConflict = false;
                                                    }
                                                    openDropdown = false;
                                                "
                                                class="dropdown-button"
                                            >
                                                {{ __('forms.edit') }}
                                            </button>

                                            <button
                                                type="button"
                                                x-show="! isPrimaryLocked(speciality)"
                                                @click.prevent="
                                                    specialities.splice(index, 1);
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

            @if (!$primaryGroup)
                </details>
            @endif
        @endforeach

        <div>
            <button type="button" @click.prevent="openAddSpecialityModal()" class="item-add my-5">
                {{ __('forms.addSpeciality') }}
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
                            class="modal-content h-fit w-full max-w-4xl rounded-2xl bg-white shadow-lg"
                        >
                            <h3 class="modal-header" :id="$id('modal-title')" tabindex="-1" autofocus>
                                <span x-text="newSpeciality ? '{{ __('forms.addSpeciality') }}' : '{{ __('forms.edit') . ' ' . __('forms.speciality') }}'"></span>
                            </h3>
                            <div wire:ignore data-employee-datepicker-container class="relative"></div>
                            <form @submit.prevent.stop>
                                <div class="form-row-modal">
                                    <div>
                                        <label for="specialitySpeciality" class="label-modal"
                                            >{{ __('forms.speciality') }} <span class="text-red-600"> *</span></label>
                                        <x-select2
                                            modelPath="modalSpeciality.speciality"
                                            dictionaryName="SPECIALITY_TYPE"
                                            options="availableSpecialities()"
                                            id="specialitySpeciality"
                                            x-bind:disabled="isModalPrimaryLocked()"
                                            x-effect="if (! openModal) hideOptions();"
                                        />
                                        <p
                                            x-show="isLegacySpeciality()"
                                            class="mt-2 text-sm text-amber-700 dark:text-amber-300"
                                        >
                                            {{ __('employees.legacy_speciality_notice') }}
                                        </p>
                                    </div>

                                    <div class="flex flex-col justify-end">
                                        <label
                                            class="mt-6 inline-flex items-center"
                                            :class="{
                                                'opacity-50 cursor-not-allowed': isPrimaryToggleDisabled(),
                                            }"
                                        >
                                            <input
                                                type="checkbox"
                                                x-model="modalSpeciality.specialityOfficio"
                                                :disabled="isPrimaryToggleDisabled()"
                                                @change="handlePrimaryToggle()"
                                                class="h-4 w-4 rounded border-gray-300 bg-gray-100 text-blue-600 focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-blue-500"
                                            />
                                            <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('forms.speciality_officio') }}</span>
                                        </label>
                                        <p
                                            class="mt-1 text-xs text-red-500 dark:text-red-400"
                                            x-show="primaryConflict"
                                            x-cloak
                                        >
                                            {{ __('errors.ehealth.messages.multiple_primary_specialities') }}
                                        </p>
                                        <p
                                            class="mt-1 text-xs text-red-500 dark:text-red-400"
                                            x-show="
                                                modalSpeciality.specialityOfficio === null ||
                                                modalSpeciality.specialityOfficio === undefined
                                            "
                                        >
                                            {{ __('forms.field_empty') }}
                                        </p>
                                    </div>

                                    <div>
                                        <label for="specialityAttestationName" class="label-modal"
                                            >{{ __('forms.issued_by') }} <span class="text-red-600"> *</span></label>
                                        <input
                                            x-model="modalSpeciality.attestationName"
                                            type="text"
                                            id="specialityAttestationName"
                                            class="input-modal"
                                            required
                                        />
                                    </div>

                                    <div>
                                        <label for="specialityLevel" class="label-modal"
                                            >{{ __('forms.speciality_level') }}
                                            <span class="text-red-600"> *</span></label>
                                        <select
                                            x-model="modalSpeciality.level"
                                            id="specialityLevel"
                                            class="input-modal"
                                            required
                                        >
                                            <option value="">{{ __('forms.select_level') }}</option>
                                            <template
                                                x-if="
                                                    modalSpeciality.level && ! availableLevels()[modalSpeciality.level]
                                                "
                                            >
                                                <option
                                                    :value="modalSpeciality.level"
                                                    x-text="levelDict[modalSpeciality.level] ?? modalSpeciality.level"
                                                ></option>
                                            </template>
                                            <template
                                                x-for="(levelName, levelKey) in availableLevels()"
                                                :key="levelKey"
                                            >
                                                <option :value="levelKey" x-text="levelName"></option>
                                            </template>
                                        </select>
                                    </div>

                                    <div>
                                        <label for="specialityQualificationType" class="label-modal"
                                            >{{ __('forms.qualificationType') }}
                                            <span class="text-red-600"> *</span></label>
                                        <select
                                            x-model="modalSpeciality.qualificationType"
                                            id="specialityQualificationType"
                                            class="input-modal"
                                            required
                                        >
                                            <option value="">{{ __('forms.select_qualification_type') }}</option>
                                            <template
                                                x-if="
                                                    modalSpeciality.qualificationType &&
                                                    ! availableSpecQualifications()[modalSpeciality.qualificationType]
                                                "
                                            >
                                                <option
                                                    :value="modalSpeciality.qualificationType"
                                                    x-text="
                                                        specQualDict[modalSpeciality.qualificationType] ??
                                                        modalSpeciality.qualificationType
                                                    "
                                                ></option>
                                            </template>
                                            <template
                                                x-for="(qualName, qualKey) in availableSpecQualifications()"
                                                :key="qualKey"
                                            >
                                                <option :value="qualKey" x-text="qualName"></option>
                                            </template>
                                        </select>
                                    </div>

                                    <div>
                                        <label for="specialityCertificateNumber" class="label-modal"
                                            >{{ __('forms.certificateNumber') }}
                                            <span class="text-red-600"> *</span></label>
                                        <input
                                            x-model="modalSpeciality.certificateNumber"
                                            type="text"
                                            id="specialityCertificateNumber"
                                            class="input-modal"
                                        />
                                    </div>
                                    <div class="relative">
                                        <svg class="svg-input pointer-events-none absolute !top-2/3 left-1 -translate-y-1/2 transform" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M6 5V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h1a2 2 0 0 1 2 2v2H3V7a2 2 0 0 1 2-2h1ZM3 19v-8h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Zm5-6a1 1 0 1 0 0 2h8a1 1 0 1 0 0-2H8Z" clip-rule="evenodd" />
                                        </svg>
                                        <label for="specialityAttestationDate" class="label-modal"
                                            >{{ __('forms.attestationDate') }}<span class="text-red-600">
                                                *</span
                                            ></label>
                                        <input
                                            x-model="modalSpeciality.attestationDate"
                                            datepicker-format="{{ frontendDateFormat() }}"
                                            type="text"
                                            name="specialityAttestationDate"
                                            id="specialityAttestationDate"
                                            class="input-modal datepicker-input"
                                            autocomplete="off"
                                        />
                                    </div>
                                    <div class="relative">
                                        <svg class="svg-input pointer-events-none absolute !top-2/3 left-1 -translate-y-1/2 transform" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M6 5V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h1a2 2 0 0 1 2 2v2H3V7a2 2 0 0 1 2-2h1ZM3 19v-8h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Zm5-6a1 1 0 1 0 0 2h8a1 1 0 1 0 0-2H8Z" clip-rule="evenodd" />
                                        </svg>
                                        <label
                                            for="specialityValidToDate"
                                            class="label-modal"
                                        >{{ __('forms.valid_until') }}</label>
                                        <input
                                            x-model="modalSpeciality.validToDate"
                                            datepicker-format="{{ frontendDateFormat() }}"
                                            type="text"
                                            name="specialityValidToDate"
                                            id="specialityValidToDate"
                                            class="input-modal datepicker-input"
                                            autocomplete="off"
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
                                        @click.prevent="saveSpeciality()"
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
    window.Speciality ??= class Speciality {
        speciality = '';
        specialityOfficio = false;
        level = '';
        attestationName = '';
        attestationDate = '';
        certificateNumber = '';
        qualificationType = '';
        validToDate = '';

        constructor(obj = null) {
            if (obj) {
                Object.assign(this, obj);
                const officio = obj.specialityOfficio ?? obj.speciality_officio ?? false;
                this.specialityOfficio = officio === true || officio === 1 || officio === '1';
            }
        }
    };
</script>
