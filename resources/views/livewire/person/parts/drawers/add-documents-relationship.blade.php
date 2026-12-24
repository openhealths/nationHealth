{{-- Document drawer works for both managed relationship and person request flows. --}}

{{-- Document Drawer Overlay --}}
<div
    x-show="showDocumentDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    x-cloak
    @click="showDocumentDrawer = false"
    class="fixed inset-0 bg-gray-900/50"
    style="z-index: 46"
></div>

{{-- Document Drawer --}}
<div
    x-show="showDocumentDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="translate-x-full"
    x-transition:enter-end="translate-x-0"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="translate-x-0"
    x-transition:leave-end="translate-x-full"
    x-cloak
    class="fixed top-0 right-0 h-screen bg-white pt-20 shadow-2xl dark:bg-gray-800"
    style="z-index: 47; width: 50%"
    tabindex="-1"
    {{-- The drawer can be included more than once on a page, so every instance gets its own field ids --}}
    x-id="['document-type', 'document-number', 'document-issued-by', 'document-issued-at', 'document-expiry-date']"
>
    <div class="border-b border-gray-200 bg-white px-6 py-4 dark:border-gray-700 dark:bg-gray-800">
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">
            <x-ehealth-marker />
            <span x-text="isEditing ? '{{ __('forms.edit_document') }}' : '{{ __('forms.add_document') }}'"></span>
        </h2>
    </div>

    <div class="overflow-y-auto bg-white p-6 dark:bg-gray-800" style="height: calc(100% - 70px)">
        <div class="mt-4">
            <div class="form-row-3">
                <div class="form-group group">
                    <select
                        name="documentRelationshipType"
                        :id="$id('document-type')"
                        class="input-select peer"
                        x-model="newDocument.type"
                        @change="newDocument.typeLabel = $event.target.options[$event.target.selectedIndex].text"
                        required
                    >
                        <option value="" selected>{{ __('forms.select') }}</option>
                        @foreach ($this->dictionaries['DOCUMENT_RELATIONSHIP_TYPE'] as $key => $document)
                            <option value="{{ $key }}">{{ $document }}</option>
                        @endforeach
                    </select>
                    <label :for="$id('document-type')" class="label"> {{ __('forms.document_type') }} </label>
                </div>

                <div class="form-group group">
                    <input
                        type="text"
                        name="documentNumber"
                        :id="$id('document-number')"
                        class="peer input"
                        placeholder=" "
                        autocomplete="off"
                        x-model="newDocument.number"
                        required
                    />
                    <label :for="$id('document-number')" class="label"> {{ __('forms.document_number') }} </label>
                </div>

                <div class="form-group group">
                    <input
                        type="text"
                        name="documentIssuedBy"
                        :id="$id('document-issued-by')"
                        class="peer input"
                        placeholder=" "
                        autocomplete="off"
                        x-model="newDocument.issuedBy"
                        required
                    />
                    <label :for="$id('document-issued-by')" class="label"> {{ __('forms.issued_by') }} </label>
                </div>
            </div>

            <div class="form-row-3">
                <div class="form-group group">
                    <div class="datepicker-wrapper">
                        <input
                            type="text"
                            datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                            name="documentIssueDate"
                            :id="$id('document-issued-at')"
                            class="datepicker-input with-leading-icon peer input"
                            placeholder=" "
                            autocomplete="off"
                            x-model="newDocument.issuedAt"
                            required
                        />
                        <label :for="$id('document-issued-at')" class="wrapped-label">
                            {{ __('forms.issued_date') }}
                        </label>
                    </div>
                </div>

                @if ($withActiveTo ?? true)
                    <div class="form-group group">
                        <div class="datepicker-wrapper">
                            <input
                                type="text"
                                datepicker-min-date="{{ now()->addDay()->format(config('app.date_format')) }}"
                                name="documentExpiryDate"
                                :id="$id('document-expiry-date')"
                                class="datepicker-input with-leading-icon peer input"
                                placeholder=" "
                                autocomplete="off"
                                x-model="newDocument.expiryDate"
                            />
                            <label :for="$id('document-expiry-date')" class="wrapped-label">
                                {{ __('forms.valid_until') }}
                            </label>
                        </div>
                    </div>
                @endif
            </div>

            <div class="mt-6 flex justify-start gap-3">
                <button type="button" class="button-minor" @click="showDocumentDrawer = false">
                    {{ __('forms.cancel') }}
                </button>

                <button
                    type="button"
                    class="button-primary"
                    :disabled="! newDocument.type ||
                    ! newDocument.number ||
                    ! newDocument.issuedBy ||
                    ! newDocument.issuedAt"
                    @click="
                        addNewConfidant();
                        showDocumentDrawer = false;
                    "
                >
                    <span x-text="isEditing ? '{{ __('forms.save') }}' : '{{ __('forms.add_document') }}'">
                        {{ __('forms.add_document') }}
                    </span>
                </button>
            </div>
        </div>
    </div>
</div>
