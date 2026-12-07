<div class="relative">
    {{-- This required for table overflow scrolling --}}
    <fieldset
        class="fieldset"
        {{-- Binding vaccinationProtocolCodes to Alpine, it will be re-used in the modal.
                Note that it's necessary for modal to work properly --}}
        x-data="{
            openModal: false,
            modalVaccinationProtocol: new VaccinationProtocol(),
            newVaccinationProtocol: false,
            item: 0,
            vaccinationTargetDiseasesDictionary: $wire.dictionaries['eHealth/vaccination_target_diseases'],

            targetDiseaseCodesFromOtherProtocols() {
                return this.modalImmunization.vaccinationProtocols
                    .filter((protocol, protocolIndex) => this.newVaccinationProtocol || protocolIndex !== this.item)
                    .flatMap((protocol) =>
                        Array.isArray(protocol.targetDiseaseCodes) ? protocol.targetDiseaseCodes.filter(Boolean) : [],
                    );
            },

            isTargetDiseaseAlreadySelected(targetDiseaseCode, currentIndex) {
                if (! targetDiseaseCode) {
                    return false;
                }

                const selectedInCurrentProtocol = this.modalVaccinationProtocol.targetDiseaseCodes.some(
                    (selectedCode, index) => index !== currentIndex && selectedCode === targetDiseaseCode,
                );

                const selectedInOtherProtocol = this.targetDiseaseCodesFromOtherProtocols().includes(targetDiseaseCode);

                return selectedInCurrentProtocol || selectedInOtherProtocol;
            },

            hasDuplicateTargetDiseases() {
                const selectedCodes = this.modalVaccinationProtocol.targetDiseaseCodes.filter(Boolean);
                const hasDuplicatesInsideCurrentProtocol = new Set(selectedCodes).size !== selectedCodes.length;
                const otherProtocolCodes = new Set(this.targetDiseaseCodesFromOtherProtocols());
                const isUsedInAnotherProtocol = selectedCodes.some((targetDiseaseCode) =>
                    otherProtocolCodes.has(targetDiseaseCode),
                );

                return hasDuplicatesInsideCurrentProtocol || isUsedInAnotherProtocol;
            },

            hasInvalidTargetDiseasesInCurrentProtocol() {
                return this.modalVaccinationProtocol.targetDiseaseCodes.some(
                    (targetDiseaseCode) => ! targetDiseaseCode || ! this.isTargetDiseaseAllowed(targetDiseaseCode),
                );
            },

            canAddTargetDiseaseField() {
                const unavailableCodes = new Set([
                    ...this.targetDiseaseCodesFromOtherProtocols(),
                    ...this.modalVaccinationProtocol.targetDiseaseCodes.filter(Boolean),
                ]);

                return this.allowedTargetDiseases().some((targetDisease) => ! unavailableCodes.has(targetDisease.code));
            },

            canAddVaccinationProtocol() {
                const usedCodes = new Set(
                    this.modalImmunization.vaccinationProtocols.flatMap((protocol) =>
                        Array.isArray(protocol.targetDiseaseCodes) ? protocol.targetDiseaseCodes.filter(Boolean) : [],
                    ),
                );

                return this.allowedTargetDiseases().some((targetDisease) => ! usedCodes.has(targetDisease.code));
            },
        }"
    >
        <legend class="legend">
            <h2>{{ __('immunizations.vaccination_protocol') }}</h2>
        </legend>

        <div class="table-scroll">
        <table class="table-input w-inherit">
            <thead class="thead-input">
                <tr>
                    <th scope="col" class="th-input">{{ __('immunizations.dose_sequence') }}</th>
                    <th scope="col" class="th-input">{{ __('immunizations.series') }}</th>
                    <th scope="col" class="th-input">{{ __('immunizations.target_diseases') }}</th>
                    <th scope="col" class="th-input">{{ __('forms.action') }}</th>
                </tr>
            </thead>
            <tbody>
                <template x-for="(vaccinationProtocol, index) in modalImmunization.vaccinationProtocols">
                    <tr>
                        <td class="td-input" x-text="vaccinationProtocol.doseSequence"></td>
                        <td class="td-input" x-text="vaccinationProtocol.series"></td>
                        <td
                            class="td-input"
                            x-text="
                                vaccinationProtocol.targetDiseaseCodes
                                    .map(
                                        (targetDiseaseCode) =>
                                            vaccinationTargetDiseasesDictionary[targetDiseaseCode] ?? targetDiseaseCode,
                                    )
                                    .join(', ')
                            "
                        ></td>
                        <td class="td-input">
                            {{-- That all that is needed for the dropdown --}}
                            <div
                                x-data="{
                                    openDropdown: false,
                                    toggle() {
                                        if (this.openDropdown) {
                                            return this.close();
                                        }

                                        this.$refs.button.focus();

                                        this.openDropdown = true;
                                    },
                                    close(focusAfter) {
                                        if (! this.openDropdown) return;

                                        this.openDropdown = false;

                                        focusAfter && focusAfter.focus();
                                    },
                                }"
                                @keydown.escape.prevent.stop="close($refs.button)"
                                @focusin.window="! $refs.panel.contains($event.target) && close()"
                                x-id="['dropdown-button']"
                                class="relative"
                            >
                                {{-- Dropdown Button --}}
                                <button
                                    x-ref="button"
                                    @click="toggle()"
                                    :aria-expanded="openDropdown"
                                    :aria-controls="$id('dropdown-button')"
                                    type="button"
                                    class="record-inner-action-btn"
                                >
                                    @icon('edit-user-outline', 'svg-hover-action h-6 w-6')
                                </button>

                                {{-- Dropdown Panel --}}
                                <div class="absolute left-1/2">
                                    {{-- Center a dropdown panel --}}
                                    <div
                                        x-ref="panel"
                                        x-show="openDropdown"
                                        x-transition.origin.top.left
                                        @click.outside="close($refs.button)"
                                        :id="$id('dropdown-button')"
                                        x-cloak
                                        class="dropdown-panel relative -left-1/2!"
                                        {{-- Center a dropdown panel --}}
                                    >
                                        <button
                                            @click="
                                                openModal = true; {{-- Open the modal --}}
                                                item = index; {{-- Identify the item we are corrently editing --}}
                                                {{-- Replace the previous vaccinationProtocol with the current, don't assign object directly (modalVaccinationProtocol = vaccinationProtocol) to avoid reactiveness --}}
                                                modalVaccinationProtocol = new VaccinationProtocol(vaccinationProtocol);
                                                newVaccinationProtocol = false; {{-- This vaccinationProtocol is already created --}}
                                            "
                                            @click.prevent
                                            class="dropdown-button"
                                        >
                                            {{ __('forms.edit') }}
                                        </button>

                                        <button
                                            class="dropdown-button dropdown-delete"
                                            @click.prevent="
                                                modalImmunization.vaccinationProtocols.splice(index, 1);
                                                close($refs.button);
                                            "
                                        >
                                            {{ __('forms.delete') }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        </div>

        <p class="text-error mt-1 text-xs" x-show="modalImmunization.vaccinationProtocols.length === 0">
            {{ __('immunizations.vaccination_protocol_required') }}
        </p>

        <p
            class="text-error mt-1 text-xs"
            x-show="
                modalImmunization.primarySource &&
                modalImmunization.vaccinationProtocols.some(
                    (protocol) => ! protocol.doseSequence || ! protocol.series || ! protocol.seriesDoses,
                )
            "
        >
            {{ __('immunizations.vaccination_protocol_required_fields') }}
        </p>

        <div>
            {{-- Button to trigger the modal --}}
            <button
                @click.prevent="
                    openModal = true;
                    newVaccinationProtocol = true;
                    modalVaccinationProtocol = new VaccinationProtocol();
                "
                class="item-add my-5"
                :disabled="! modalImmunization.vaccineCode || ! canAddVaccinationProtocol()"
            >
                {{ __('forms.add') }}
            </button>

            {{-- Modal --}}
            <template x-teleport="body">
                {{-- This moves the modal at the end of the body tag --}}
                <div
                    x-show="openModal"
                    x-cloak
                    @keydown.escape.prevent.stop="openModal = false"
                    role="dialog"
                    aria-modal="true"
                    x-id="['modal-title']"
                    :aria-labelledby="$id('modal-title')"
                    {{-- This associates the modal with unique ID --}}
                    class="modal"
                >
                    {{-- Overlay --}}
                    <div x-show="openModal" x-transition.opacity class="fixed inset-0 bg-black/25"></div>

                    {{-- Panel --}}
                    <div
                        x-show="openModal"
                        x-transition
                        @click.self="openModal = false"
                        class="relative flex min-h-screen items-center justify-center p-4"
                    >
                        <div
                            x-trap.noscroll.inert="openModal"
                            class="modal-content h-fit w-full lg:max-w-4xl"
                        >
                            {{-- Title --}}
                            <h3 class="modal-header" :id="$id('modal-title')">
                                {{ __('immunizations.new_vaccination_protocol') }}
                            </h3>

                            {{-- Content --}}
                            <form>
                                <template
                                    x-for="(targetDiseaseCode, index) in modalVaccinationProtocol.targetDiseaseCodes"
                                    :key="index"
                                >
                                    <div class="form-row-modal md:mb-0">
                                        <div class="form-group group">
                                            <label :for="'vaccinationTargetDisease-' + index" class="label-modal">
                                                {{ __('immunizations.target_diseases') }}
                                            </label>
                                            <div
                                                x-listbox
                                                x-data="{ optionsMounted: false, get choices() { return (Object.fromEntries((allowedTargetDiseases() ?? []).map(targetDisease => [targetDisease.code, targetDisease.name]))) ?? {}; } }"
                                                x-model="modalVaccinationProtocol.targetDiseaseCodes[index]"
                                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                                class="encounter-listbox"
                                                :class="{ 'z-50': $listbox.isOpen }"
                                            >
                                                <button
                                                    x-listbox:button
                                                    type="button"
                                                    :id="'vaccinationTargetDisease-' + index"
                                                    :aria-labelledby="null"
                                                    class="input-modal peer has-clear"
                                                    x-text="choices[modalVaccinationProtocol.targetDiseaseCodes[index]] ?? @js(__('forms.select'))"
                                                ></button>
                                                <button
                                                    type="button"
                                                    x-cloak
                                                    x-show="modalVaccinationProtocol.targetDiseaseCodes[index] != null && modalVaccinationProtocol.targetDiseaseCodes[index] !== ''"
                                                    @click="modalVaccinationProtocol.targetDiseaseCodes[index] = ''; $el.previousElementSibling.focus()"
                                                    aria-label="{{ __('forms.clear_selection') }}"
                                                    class="dropdown-clear"
                                                >
                                                    @icon('close', 'size-4')
                                                </button>
                                                <ul x-listbox:options x-cloak :aria-labelledby="'vaccinationTargetDisease-' + index" x-required-choice="true" class="dropdown-panel">
                                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                                        {{ __('forms.select') }}
                                                    </li>
                                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="JSON.stringify([key, isTargetDiseaseAlreadySelected(key, index)])">
                                                        <li
                                                            x-listbox:option
                                                            :value="key"
                                                            :disabled="isTargetDiseaseAlreadySelected(key, index)"
                                                            :aria-disabled="isTargetDiseaseAlreadySelected(key, index)"
                                                            :class="{ active: $listboxOption.isActive }"
                                                            x-text="text"
                                                        ></li>
                                                    </template>
                                                </ul>
                                            </div>

                                            <p
                                                class="text-error text-xs"
                                                x-show="
                                                    ! Object.keys(vaccinationTargetDiseasesDictionary).includes(
                                                        modalVaccinationProtocol.targetDiseaseCodes[index],
                                                    )
                                                "
                                            >
                                                {{ __('forms.field_empty') }}
                                            </p>

                                            <p
                                                class="text-error text-xs"
                                                x-show="
                                                    modalVaccinationProtocol.targetDiseaseCodes[index] &&
                                                    ! isTargetDiseaseAllowed(
                                                        modalVaccinationProtocol.targetDiseaseCodes[index],
                                                    )
                                                "
                                            >
                                                {{ __('immunizations.vaccine_target_disease_mismatch') }}
                                            </p>

                                            <p
                                                class="text-error text-xs"
                                                x-show="
                                                    modalVaccinationProtocol.targetDiseaseCodes[index] &&
                                                    isTargetDiseaseAlreadySelected(
                                                        modalVaccinationProtocol.targetDiseaseCodes[index],
                                                        index,
                                                    )
                                                "
                                            >
                                                {{ __('immunizations.duplicate_target_disease_in_protocol') }}
                                            </p>
                                        </div>

                                        <!-- Remove Button -->
                                        <template
                                            x-if="
                                                index == modalVaccinationProtocol.targetDiseaseCodes.length - 1 &&
                                                index != 0
                                            "
                                        >
                                            <button
                                                type="button"
                                                @click="(modalVaccinationProtocol.targetDiseaseCodes.pop(), index--)"
                                                class="item-remove"
                                            >
                                                {{ __('forms.delete') }}
                                            </button>
                                        </template>
                                        <!-- Add Button -->
                                        <template x-if="index === modalVaccinationProtocol.targetDiseaseCodes.length - 1">
                                            <button
                                                type="button"
                                                @click="modalVaccinationProtocol.targetDiseaseCodes.push('')"
                                                class="item-add lg:justify-self-start"
                                                :class="{
                                                    'lg:justify-self-start': index > 0,
                                                }"
                                                :disabled="! canAddTargetDiseaseField()"
                                            >
                                                {{ __('forms.add') }}
                                            </button>
                                        </template>
                                    </div>
                                </template>

                                <div class="form-row-modal">
                                    <div>
                                        <label for="authority" class="label-modal">
                                            {{ __('immunizations.protocol_author') }}
                                        </label>
                                        <select
                                            x-model="modalVaccinationProtocol.authorityCode"
                                            id="authority"
                                            class="input-modal"
                                            type="text"
                                            required
                                        >
                                            <option value="" selected>{{ __('forms.select') }}</option>
                                            @foreach ($this->dictionaries['eHealth/vaccination_authorities'] as $key => $vaccinationAuthority)
                                                <option value="{{ $key }}">{{ $vaccinationAuthority }}</option>
                                            @endforeach
                                        </select>

                                        {{-- Check if the picked value is the one from the dictionary --}}
                                        <p
                                            class="text-error text-xs"
                                            x-show="
                                                ! Object.keys(
                                                    $wire.dictionaries['eHealth/vaccination_authorities'],
                                                ).includes(modalVaccinationProtocol.authorityCode)
                                            "
                                        >
                                            {{ __('forms.field_empty') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="form-row-modal">
                                    <div class="form-group group">
                                        <label for="doseSequence" class="label-modal">
                                            {{ __('immunizations.dose_sequence') }}
                                        </label>
                                        <input
                                            x-model.number="modalVaccinationProtocol.doseSequence"
                                            type="number"
                                            name="doseSequence"
                                            id="doseSequence"
                                            class="input-modal"
                                            autocomplete="off"
                                            required
                                        />

                                        <p
                                            class="text-error text-xs"
                                            x-show="
                                                (modalVaccinationProtocol.authorityCode === 'MoH' ||
                                                    modalImmunization.primarySource) &&
                                                ! modalVaccinationProtocol.doseSequence
                                            "
                                        >
                                            {{ __('forms.field_empty') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="form-row-modal">
                                    <div class="form-group group">
                                        <label for="series" class="label-modal">
                                            {{ __('immunizations.series') }}
                                        </label>
                                        <input
                                            x-model="modalVaccinationProtocol.series"
                                            type="text"
                                            name="series"
                                            id="series"
                                            class="input-modal"
                                            autocomplete="off"
                                            required
                                        />

                                        <p
                                            class="text-error text-xs"
                                            x-show="
                                                (modalVaccinationProtocol.authorityCode === 'MoH' ||
                                                    modalImmunization.primarySource) &&
                                                ! modalVaccinationProtocol.series
                                            "
                                        >
                                            {{ __('forms.field_empty') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="form-row-modal">
                                    <div class="form-group group">
                                        <label for="seriesDoses" class="label-modal">
                                            {{ __('immunizations.series_of_doses_by_protocol') }}
                                        </label>
                                        <input
                                            x-model.number="modalVaccinationProtocol.seriesDoses"
                                            type="number"
                                            name="seriesDoses"
                                            id="seriesDoses"
                                            class="input-modal"
                                            autocomplete="off"
                                            required
                                        />

                                        <p
                                            class="text-error text-xs"
                                            x-show="
                                                (modalVaccinationProtocol.authorityCode === 'MoH' ||
                                                    modalImmunization.primarySource) &&
                                                ! modalVaccinationProtocol.seriesDoses
                                            "
                                        >
                                            {{ __('forms.field_empty') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="form-row-modal">
                                    <div class="form-group group">
                                        <label for="vaccinationProtocolDescription" class="label-modal">
                                            {{ __('immunizations.protocol_description') }}
                                        </label>
                                        <textarea
                                            class="textarea"
                                            x-model="modalVaccinationProtocol.description"
                                            id="vaccinationProtocolDescription"
                                            name="description"
                                            rows="4"
                                            placeholder="{{ __('forms.write_comment_here') }}"
                                        ></textarea>
                                    </div>
                                </div>

                                <div class="mt-6 flex justify-between space-x-2">
                                    <button
                                        @click.prevent
                                        type="button"
                                        @click="openModal = false"
                                        class="button-minor"
                                    >
                                        {{ __('forms.cancel') }}
                                    </button>

                                    <button
                                        @click.prevent
                                        x-check-required-choices
                                        @click="
                                            newVaccinationProtocol !== false
                                                ? modalImmunization.vaccinationProtocols.push(modalVaccinationProtocol)
                                                : (modalImmunization.vaccinationProtocols[item] =
                                                      modalVaccinationProtocol);

                                            openModal = false;
                                        "
                                        class="button-primary"
                                        :disabled="modalVaccinationProtocol.targetDiseaseCodes.length === 0 ||
                                        hasInvalidTargetDiseasesInCurrentProtocol() ||
                                        hasDuplicateTargetDiseases() ||
                                        ! modalVaccinationProtocol.authorityCode.trim() ||
                                        ((modalVaccinationProtocol.authorityCode === 'MoH' ||
                                            modalImmunization.primarySource) &&
                                            (! modalVaccinationProtocol.doseSequence ||
                                                ! modalVaccinationProtocol.series ||
                                                ! modalVaccinationProtocol.seriesDoses))"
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

<script data-navigate-once>
    /**
     * Representation of the user's personal VaccinationProtocol
     */
    class VaccinationProtocol {
        constructor(obj = null) {
            this.doseSequence = '';
            this.description = '';
            this.authorityCode = '';
            this.series = '';
            this.seriesDoses = '';
            this.targetDiseaseCodes = [''];

            if (obj) {
                Object.assign(this, JSON.parse(JSON.stringify(obj)));
            }
        }
    }
</script>
