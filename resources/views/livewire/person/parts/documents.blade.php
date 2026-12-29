@use('App\Livewire\Person\Forms\PersonForm')

{{-- Component to input values to the table through the Modal, built with Alpine --}}
<div class="relative">
    {{-- This required for table overflow scrolling --}}
    <fieldset
        class="fieldset"
        data-expiration-date-required-types="{{ implode(',', PersonForm::EXPIRATION_DATE_REQUIRED_DOCUMENT_TYPES) }}"
        data-expiration-date-conditional-type="{{ PersonForm::EXPIRATION_DATE_ISSUED_AT_CONDITIONAL_TYPE }}"
        data-expiration-date-required-from="{{ PersonForm::EXPIRATION_DATE_ISSUED_AT_REQUIRED_FROM }}"
        {{-- Binding documents to Alpine, it will be re-used in the modal.
                Note that it's necessary for modal to work properly --}}
        x-data="{
                  documents: $wire.entangle('form.person.documents'),
                  openModal: false,
                  modalDocument: new Document(),
                  newDocument: false,
                  item: 0,
                  dictionary: $wire.dictionaries['DOCUMENT_TYPE'],
                  issuingCountryDictionary: $wire.dictionaries['ISSUING_COUNTRY'],
                  uaOnlyTypes: ['{{ implode("', '", config('ehealth.person_documents.document_types_issuing_country_ua_only') ?? []) }}'],
                  notUaTypes: ['{{ implode("', '", config('ehealth.person_documents.document_types_issuing_country_not_ua') ?? []) }}'],
                  expirationDateRequiredTypes: $el.dataset.expirationDateRequiredTypes.split(','),
                  expirationDateConditionalType: $el.dataset.expirationDateConditionalType,
                  expirationDateRequiredFrom: $el.dataset.expirationDateRequiredFrom,
                  noSelfRegistrationAge: {{ config('ehealth.system_global_parameters.no_self_registration_age') }},
                  fullLegalCapacityAge: {{ config('ehealth.system_global_parameters.person_full_legal_capacity_age') }},
                  {{-- Documents proving legal capacity are accepted only for a minor who is old enough to register on their own --}}
                  get isLegalCapacityAge() {
                      const [day, month, year] = ($wire.form.person?.birthDate ?? '').split('.');

                      if (! day || ! month || year?.length !== 4) {
                          return false;
                      }

                      const birthDate = new Date(Number(year), Number(month) - 1, Number(day));
                      const today = new Date();
                      const monthDifference = today.getMonth() - birthDate.getMonth();
                      let age = today.getFullYear() - birthDate.getFullYear();

                      if (monthDifference < 0 || (monthDifference === 0 && today.getDate() < birthDate.getDate())) {
                          age--;
                      }

                      return age >= this.noSelfRegistrationAge && age < this.fullLegalCapacityAge;
                  },

                  {{-- A filled in expiration date has to be later than today --}}
                  get isExpirationDatePast() {
                      const [day, month, year] = (this.modalDocument.expirationDate ?? '').split('.');

                      if (! day || ! month || year?.length !== 4) {
                          return false;
                      }

                      const expirationDate = new Date(Number(year), Number(month) - 1, Number(day));
                      const today = new Date();
                      today.setHours(0, 0, 0, 0);

                      return expirationDate <= today;
                  },

                  {{-- Some document types need an expiration date, a residence permit only when issued from the cutoff date --}}
                  get isExpirationDateRequired() {
                      if (! this.expirationDateRequiredTypes.includes(this.modalDocument.type)) {
                          return false;
                      }

                      if (this.modalDocument.type !== this.expirationDateConditionalType) {
                          return true;
                      }

                      const [day, month, year] = (this.modalDocument.issuedAt ?? '').split('.');

                      return year?.length === 4 && `${year}-${month}-${day}` >= this.expirationDateRequiredFrom;
                  }
              }"
    >
        <legend class="legend">
            <h2>{{ __('patients.identity_document') }}</h2>
        </legend>

        <div class="table-scroll">
            <table class="table-input w-inherit">
                <thead class="thead-input">
                    <tr>
                        <th scope="col" class="th-input">{{ __('forms.type') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.number') }}</th>
                        <th scope="col" class="th-input">{{ __('patients.issuing_country') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.issued_by') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.issued_at') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.valid_until') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(document, index) in documents">
                        <tr>
                            <td class="td-input" x-text="dictionary[document.type]"></td>
                            <td class="td-input" x-text="document.number"></td>
                            <td class="td-input" x-text="issuingCountryDictionary[document.issuingCountry]"></td>
                            <td class="td-input" x-text="document.issuedBy"></td>
                            <td class="td-input" x-text="document.issuedAt"></td>
                            <td class="td-input" x-text="document.expirationDate"></td>
                            <td class="td-input">
                                <x-patient.record-actions>
                                    <button
                                        type="button"
                                        class="dropdown-item"
                                        @click="
                                            close();
                                            item = index;
                                            modalDocument = new Document(document);
                                            newDocument = false;
                                            openModal = true;
                                        "
                                    >
                                        @icon('edit2', 'size-4')
                                        {{ __('forms.edit') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="dropdown-item dropdown-delete"
                                        @click="
                                            close();
                                            documents.splice(index, 1);
                                        "
                                    >
                                        @icon('delete', 'size-4')
                                        {{ __('forms.delete') }}
                                    </button>
                                </x-patient.record-actions>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        @error('form.person.documents')
            <p class="text-error">{{ $message }}</p>
        @enderror
        {{-- The document fields are filled in inside the modal, so their errors are listed under the table --}}
        @foreach (collect($errors->get('form.person.documents.*'))->flatten()->unique() as $message)
            <p class="text-error">{{ $message }}</p>
        @endforeach

        <div>
            {{-- Button to trigger the modal --}}
            <button
                type="button"
                @click.prevent="
                        openModal = true; {{-- Open the Modal --}}
                        newDocument = true; {{-- We are adding a new document --}}
                        modalDocument = new Document(); {{-- Replace the data of the previous document with a new one--}}
                    "
                class="item-add my-5"
            >
                {{ __('forms.add') }}
            </button>

            {{-- Modal --}}
            <template x-teleport="body">
                {{-- This moves the modal at the end of the body tag --}}
                <div
                    x-show="openModal"
                    x-cloak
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
                        class="relative flex min-h-screen items-center justify-center p-4"
                    >
                        <div x-trap.noscroll.inert="openModal" class="modal-content h-fit w-full lg:max-w-7xl">
                            {{-- Title --}}
                            <h3 class="modal-header" :id="$id('modal-title')">{{ __('forms.document') }}</h3>

                            {{-- Content --}}
                            <form>
                                <div class="form-row-modal">
                                    {{-- Type --}}
                                    <div>
                                        <label for="documentType" class="label-modal"
                                            >{{ __('forms.type') }}
                                            <span class="text-red-600"> *</span>
                                        </label>
                                        <select
                                            x-model="modalDocument.type"
                                            @change="
                                                modalDocument.issuingCountry = uaOnlyTypes.includes(modalDocument.type)
                                                    ? 'UA'
                                                    : ''
                                            "
                                            id="documentType"
                                            class="input-modal"
                                            type="text"
                                            required
                                        >
                                            <option selected value="">{{ __('forms.select') }} *</option>
                                            @foreach ($this->documentTypes as $key => $documentType)
                                                <option value="{{ $key }}">{{ $documentType }}</option>
                                            @endforeach
                                            <template x-if="isLegalCapacityAge">
                                                <optgroup label="{{ __('patients.legal_capacity_documents') }}">
                                                    @foreach ($this->legalCapacityDocumentTypes as $key => $documentType)
                                                        <option value="{{ $key }}">{{ $documentType }}</option>
                                                    @endforeach
                                                </optgroup>
                                            </template>
                                        </select>
                                    </div>

                                    {{-- Country of issue: required for every type except the UA-only ones, which are set to UA automatically.
                                         Types outside both configurations accept any country, UA included --}}
                                    <div
                                        x-show="modalDocument.type && ! uaOnlyTypes.includes(modalDocument.type)"
                                        x-cloak
                                    >
                                        <label for="documentIssuingCountry" class="label-modal">
                                            {{ __('patients.issuing_country') }}
                                            <span class="text-red-600"> *</span>
                                        </label>
                                        <select
                                            x-model="modalDocument.issuingCountry"
                                            id="documentIssuingCountry"
                                            class="input-modal"
                                        >
                                            <option value="" selected>{{ __('forms.select') }} *</option>
                                            @foreach ($this->dictionaries['ISSUING_COUNTRY'] as $key => $country)
                                                <option
                                                    value="{{ $key }}"
                                                    @if ($key === 'UA')
                                                        :disabled="notUaTypes.includes(modalDocument.type)"
                                                    @endif
                                                >
                                                    {{ $country }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    {{-- Issue number --}}
                                    <div>
                                        <label for="documentNumber" class="label-modal">
                                            {{ __('forms.document_number') }}
                                            <span class="text-red-600"> *</span>
                                        </label>
                                        <input
                                            x-model="modalDocument.number"
                                            type="text"
                                            name="documentNumber"
                                            id="documentNumber"
                                            class="input-modal"
                                            autocomplete="off"
                                            required
                                        />
                                    </div>

                                    {{-- Authority which issued --}}
                                    <div>
                                        <label for="documentIssuedBy" class="label-modal">
                                            {{ __('forms.issued_by') }}
                                            <span class="text-red-600"> *</span>
                                        </label>
                                        <input
                                            x-model="modalDocument.issuedBy"
                                            type="text"
                                            name="documentIssuedBy"
                                            id="documentIssuedBy"
                                            class="input-modal"
                                            autocomplete="off"
                                        />
                                    </div>

                                    {{-- The date when was issued --}}
                                    <div>
                                        <label for="documentIssuedAt" class="label-modal">
                                            {{ __('forms.document_issued_at') }}
                                            <span class="text-red-600"> *</span>
                                        </label>
                                        <div class="relative">
                                            @icon('calendar-week', 'w-5 h-5 svg-input absolute left-1 top-1/2! transform -translate-y-1/2 pointer-events-none')

                                            <input
                                                x-model="modalDocument.issuedAt"
                                                datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                                                type="text"
                                                name="documentIssuedAt"
                                                id="documentIssuedAt"
                                                class="input-modal datepicker-input"
                                                autocomplete="off"
                                            />
                                        </div>
                                    </div>

                                    {{-- The date when expired --}}
                                    <div>
                                        <label for="documentExpirationDate" class="label-modal">
                                            {{ __('forms.valid_until') }}
                                            <span x-show="isExpirationDateRequired" class="text-red-600"> *</span>
                                        </label>
                                        <div class="relative">
                                            @icon('calendar-week', 'w-5 h-5 svg-input absolute left-1 top-1/2! transform -translate-y-1/2 pointer-events-none')

                                            <input
                                                x-model="modalDocument.expirationDate"
                                                datepicker-min-date="{{ now()->addDay()->format(config('app.date_format')) }}"
                                                type="text"
                                                name="documentExpirationDate"
                                                id="documentExpirationDate"
                                                class="input-modal datepicker-input"
                                                autocomplete="off"
                                            />
                                        </div>
                                        <p x-show="isExpirationDatePast" class="text-error">
                                            {{ __('validation.custom.person.expiration_date_in_future') }}
                                        </p>
                                    </div>
                                </div>
                                <p class="mb-2 text-sm text-gray-400">{{ __('forms.form_required_note') }}</p>
                                {{-- Action buttons --}}
                                <div class="mt-6 flex justify-between space-x-2">
                                    <button type="button" @click="openModal = false" class="button-minor">
                                        {{ __('forms.cancel') }}
                                    </button>

                                    <button
                                        class="button-primary"
                                        @click.prevent="
                                            newDocument !== false
                                                ? documents.push(modalDocument)
                                                : (documents[item] = modalDocument);

                                            openModal = false;
                                        "
                                        :disabled="! modalDocument.type.trim() ||
                                        ! modalDocument.number.trim() ||
                                        ! modalDocument.issuedBy.trim() ||
                                        ! modalDocument.issuedAt.trim() ||
                                        (! uaOnlyTypes.includes(modalDocument.type) && ! modalDocument.issuingCountry) ||
                                        isExpirationDatePast"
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
     * Representation of the user's personal document
     */
    class Document {
        type = '';
        number = '';
        issuingCountry = '';
        issuedBy = '';
        issuedAt = '';
        expirationDate = '';

        constructor(obj = null) {
            if (obj) {
                Object.assign(this, obj);
            }
        }
    }
</script>
