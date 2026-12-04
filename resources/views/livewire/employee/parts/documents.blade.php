<div class="relative overflow-x-auto">
    <fieldset
        class="fieldset"
        id="section-documents"
        :disabled="$wire.isPersonalDataLocked && ! $wire.onlyCompleteDocumentIssuance"
        x-data="{
                  documents: [],
                  storedIssuance: [],
                  openModal: false,
                  modalDocument: new Doc(),
                  issuerInvalid: false,
                  newDocument: false,
                  item: null,
                  dictionary: @js($this->dictionaries['DOCUMENT_TYPE'])
              }"
        x-init="
            (() => {
                const initial = $wire.get('form.documents');
                documents = Array.isArray(initial) ? JSON.parse(JSON.stringify(initial)) : [];
                // In completion mode only issue details that are empty in the database stay editable,
                // so a value typed on this page can still be corrected before saving.
                storedIssuance = documents.map((doc) => ({
                    issuedBy: doc.issuedBy?.trim().length > 0,
                    issuedAt: doc.issuedAt?.length > 0,
                }));
            })();
            $watch('documents', (val) => {
                $wire.set('form.documents', Array.isArray(val) ? JSON.parse(JSON.stringify(val)) : [], true);
            });
        "
    >
        <legend class="legend">
            <h2>{{ __('forms.document') }}</h2>
        </legend>

        @error('form.documents')
            <p class="text-error -mt-2 mb-4">{{ $message }}</p>
        @enderror

        @foreach ($this->form->documents ?? [] as $index => $document)
            @error("form.documents.{$index}.issuedBy")
                <p id="form.documents.{{ $index }}.issuedBy" class="text-error -mt-2 mb-2">{{ $document['number'] ?? '' }} — {{ $message }}</p>
            @enderror
            @error("form.documents.{$index}.number")
                <p class="text-error -mt-2 mb-2">{{ $message }}</p>
            @enderror
            @error("form.documents.{$index}.issuedAt")
                <p class="text-error -mt-2 mb-2">{{ $message }}</p>
            @enderror
            @error("form.documents.{$index}.issued_at")
                <p class="text-error -mt-2 mb-2">{{ $message }}</p>
            @enderror
        @endforeach

        <table class="table-input w-inherit">
            <thead class="thead-input">
                <tr>
                    <th scope="col" class="td-input">{{ __('forms.document_type') }}</th>
                    <th scope="col" class="td-input">{{ __('forms.number') }}</th>
                    <th scope="col" class="td-input">{{ __('forms.issued_by') }}</th>
                    <th scope="col" class="td-input">{{ __('forms.issued_at') }}</th>
                    <th scope="col" class="td-input">{{ __('forms.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                <template x-for="(document, index) in documents" :key="index">
                    <tr>
                        <td class="td-input" x-text="dictionary[document.type]"></td>
                        <td class="td-input" x-text="document.number"></td>
                        <td class="td-input" x-text="document.issuedBy"></td>
                        <td class="td-input" x-text="document.issuedAt"></td>
                        <td class="td-input">
                            <div
                                x-data="{
                               openDropdown: false,
                               toggle() {
                                   if (this.openDropdown) {
                                       return this.close()
                                   }

                                   this.$refs.button.focus()

                                   this.openDropdown = true
                               },
                               close(focusAfter) {
                                   if (! this.openDropdown) return

                                   this.openDropdown = false

                                   focusAfter &amp;&amp; focusAfter.focus()
                               }
                             }"
                                @keydown.escape.prevent.stop="close($refs.button)"
                                @focusin.window="! $refs.panel.contains($event.target) &amp;&amp; close()"
                                x-id="['dropdown-button']"
                                class="relative"
                                bis_skin_checked="1"
                            >
                                <button
                                    x-ref="button"
                                    :disabled="$wire.onlyCompleteDocumentIssuance && storedIssuance[index]?.issuedBy === true && storedIssuance[index]?.issuedAt === true"
                                    @click="toggle()"
                                    :aria-expanded="openDropdown"
                                    :aria-controls="$id('dropdown-button')"
                                    type="button"
                                    class="cursor-pointer"
                                    aria-expanded="false"
                                    aria-controls="dropdown-button-1"
                                >
                                    @icon('edit-user-outline', 'svg-hover-action h-6 w-6')
                                </button>

                                <div class="absolute" style="left: -120%" bis_skin_checked="1">
                                    <div
                                        x-ref="panel"
                                        x-show="openDropdown"
                                        x-transition.origin.top.left=""
                                        @click.outside="close($refs.button)"
                                        :id="$id('dropdown-button')"
                                        class="dropdown-panel relative"
                                        style="left: -50%; display: none"
                                        id="dropdown-button-1"
                                        bis_skin_checked="1"
                                    >
                                        <button
                                            type="button"
                                            @click.prevent="
                                                openModal = true;
                                                if (newDocument !== false || item !== index) {
                                                    item = index;
                                                    modalDocument = new Doc(document);
                                                    newDocument = false;
                                                }
                                                issuerInvalid = ! modalDocument.issuedBy?.trim();
                                                openDropdown = false;
                                            "
                                            class="dropdown-button"
                                        >
                                            {{ __('forms.edit') }}
                                        </button>

                                        <button
                                            type="button"
                                            :disabled="$wire.isPersonalDataLocked"
                                            @click.prevent="
                                                documents.splice(index, 1);
                                                close($refs.button);
                                            "
                                            class="dropdown-button dropdown-delete"
                                        >
                                            Видалити
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>

        <div>
            {{-- Button to trigger the modal --}}
            <button
                type="button"
                :disabled="$wire.isPersonalDataLocked"
                @click="
                        openModal = true; {{-- Open the Modal --}}
                        if (newDocument !== true) {
                            newDocument = true; {{-- We are adding a new document --}}
                            modalDocument = new Doc(); {{-- Replace the data of the previous document with a new one--}}
                        }
                        issuerInvalid = false;
                    "
                @click.prevent
                class="item-add my-5"
            >
                {{ __('forms.add_document') }}
            </button>

            {{-- Modal --}}
            <template x-teleport="body" wire:ignore>
                {{-- This moves the modal at the end of the body tag --}}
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
                    {{-- This associates the modal with unique ID --}}
                    class="modal"
                >
                    {{-- Overlay --}}
                    <div
                        wire:ignore.self
                        x-show="openModal"
                        x-transition.opacity
                        class="fixed inset-0 bg-black/25"
                    ></div>

                    {{-- Panel --}}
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
                            {{-- Title --}}
                            <h3 class="modal-header" :id="$id('modal-title')">
                                <span x-text="newDocument ? '{{ __('forms.add_document') }}' : '{{ __('forms.edit') . ' ' . __('forms.document') }}'"></span>
                            </h3>

                            {{-- Content --}}
                            <div wire:ignore data-employee-datepicker-container class="relative"></div>
                            <form
                                @submit.prevent.stop="
                                    newDocument
                                        ? documents.push({ ...modalDocument })
                                        : (documents[item] = { ...modalDocument });
                                    openModal = false;
                                    newDocument = null;
                                "
                            >
                                <div class="form-row-modal">
                                    <div>
                                        <label for="documentType" class="label-modal"
                                            >{{ __('forms.document_type') }}<span class="text-red-600"> *</span></label>
                                        <select
                                            x-model="modalDocument.type"
                                            id="documentType"
                                            class="input-modal"
                                            type="text"
                                            :disabled="$wire.isPersonalDataLocked"
                                            required
                                        >
                                            <option value="">{{ __('forms.select_document_type') }}</option>
                                            @foreach ($this->dictionaries['DOCUMENT_TYPE'] as $typeValue => $typeDescription)
                                                <option value="{{ $typeValue }}">{{ $typeDescription }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div>
                                        <label for="documentNumber" class="label-modal"
                                            >{{ __('forms.document_number') }}<span class="text-red-600">
                                                *</span
                                            ></label>
                                        <input
                                            x-model="modalDocument.number"
                                            type="text"
                                            name="documentNumber"
                                            id="documentNumber"
                                            class="input-modal"
                                            :readonly="$wire.isPersonalDataLocked"
                                            required
                                        />
                                    </div>

                                    <div>
                                        <label for="documentIssuedBy" class="label-modal">
                                            {{ __('forms.issued_by') }}<span class="text-red-600" aria-hidden="true"> *</span>
                                        </label>
                                        <input
                                            x-model="modalDocument.issuedBy"
                                            type="text"
                                            name="documentIssuedBy"
                                            id="documentIssuedBy"
                                            class="input-modal"
                                            required
                                            :readonly="$wire.onlyCompleteDocumentIssuance && storedIssuance[item]?.issuedBy === true"
                                            pattern=".*\S.*"
                                            @invalid="issuerInvalid = true"
                                            @blur="issuerInvalid = ! $el.validity.valid"
                                            @input="if (issuerInvalid) issuerInvalid = ! $el.validity.valid"
                                            :aria-invalid="issuerInvalid.toString()"
                                            :aria-describedby="issuerInvalid ? 'documentIssuedByError' : null"
                                        />
                                        <p id="documentIssuedByError" class="text-error" x-show="issuerInvalid" x-cloak>
                                            {{ __('validation.custom.employee.document_issuer_required') }}
                                        </p>
                                    </div>

                                    <div class="relative">
                                        <svg class="svg-input pointer-events-none absolute !top-2/3 left-1 -translate-y-1/2 transform" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M6 5V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h3V4a1 1 0 1 1 2 0v1h1a2 2 0 0 1 2 2v2H3V7a2 2 0 0 1 2-2h1ZM3 19v-8h18v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Zm5-6a1 1 0 1 0 0 2h8a1 1 0 1 0 0-2H8Z" clip-rule="evenodd" />
                                        </svg>
                                        <label for="documentIssuedAt" class="label-modal">
                                            {{ __('forms.issued_at') }}<span class="text-red-600" aria-hidden="true"> *</span>
                                        </label>
                                        <input
                                            x-model="modalDocument.issuedAt"
                                            datepicker-format="{{ frontendDateFormat() }}"
                                            type="text"
                                            name="documentIssuedAt"
                                            id="documentIssuedAt"
                                            class="input-modal datepicker-input"
                                            autocomplete="off"
                                            :disabled="$wire.onlyCompleteDocumentIssuance && storedIssuance[item]?.issuedAt === true"
                                            :required="! ($wire.onlyCompleteDocumentIssuance && storedIssuance[item]?.issuedAt === true)"
                                        />
                                    </div>
                                </div>
                                <p class="mb-2 text-sm text-gray-400">{{ __('forms.form_required_note') }}</p>
                                <div class="mt-6 flex flex-row items-center gap-4 border-t border-gray-200 pt-6">
                                    <button type="button" @click="openModal = false" class="button-minor">
                                        {{ __('forms.cancel') }}
                                    </button>

                                    <button
                                        type="submit"
                                        class="button-primary"
                                        :class="{
                                            'opacity-50 cursor-not-allowed': ! (
                                                modalDocument.type &&
                                                modalDocument.number
                                            ),
                                        }"
                                        :disabled="! (
                                            modalDocument.type &&
                                            modalDocument.number
                                        )"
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
    /**
     * Representation of the user's personal document
     */
    // Livewire runs inline scripts again during navigation; keep the constructor reusable.
    window.Doc ??= class Doc {
        type = '';
        number = '';
        issuedBy = '';
        issuedAt = '';

        constructor(obj = null) {
            if (obj) {
                Object.assign(this, obj);
            }
        }
    };
</script>
