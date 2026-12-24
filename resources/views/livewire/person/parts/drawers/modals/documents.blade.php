{{-- Documents inside drawer. The documents that end a relationship have their own title and no validity period --}}
<div>
    <fieldset class="mt-6 max-w-full rounded-lg border border-gray-200 p-4 shadow sm:p-8 sm:pb-10 dark:border-gray-700 dark:bg-gray-800">
        <legend class="legend">{{ $title ?? __('patients.confidant_person_documents_relationship') }}</legend>

        <div class="mb-4 overflow-x-auto">
            <table class="table-input w-full">
                <thead class="thead-input">
                    <tr>
                        <th scope="col" class="th-input">{{ __('forms.type') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.number') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.issued_by') }}</th>
                        <th scope="col" class="th-input">{{ __('forms.issued_at') }}</th>
                        @if ($withActiveTo ?? true)
                            <th scope="col" class="th-input">{{ __('forms.valid_until') }}</th>
                        @endif
                        <th scope="col" class="th-input text-center">{{ __('forms.action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <template
                        x-for="(doc, index) in confidantPerson.documentsRelationship"
                        :key="doc.type + '_' + index"
                    >
                        <tr>
                            <td class="td-input" x-text="documentRelationshipTypes[doc.type] || doc.type"></td>
                            <td class="td-input" x-text="doc.number"></td>
                            <td class="td-input" x-text="doc.issuedBy"></td>
                            <td class="td-input" x-text="doc.issuedAt"></td>
                            @if ($withActiveTo ?? true)
                                <td class="td-input" x-text="doc.activeTo || '-'"></td>
                            @endif
                            <td class="td-input text-center">
                                {{-- The menu floats above the scrolled table, so it is not cut off on the last row --}}
                                <x-patient.record-actions>
                                    <button
                                        type="button"
                                        class="dropdown-item"
                                        @click="
                                            close();
                                            editDocument(index);
                                        "
                                    >
                                        @icon('edit', 'size-4 shrink-0')
                                        {{ __('forms.edit') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="dropdown-item dropdown-delete text-red-600! dark:text-red-400!"
                                        @click="
                                            close();
                                            confidantPerson.documentsRelationship.splice(index, 1);
                                        "
                                    >
                                        @icon('delete', 'size-4 shrink-0')
                                        {{ __('forms.delete') }}
                                    </button>
                                </x-patient.record-actions>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <button
            type="button"
            class="item-add"
            @click.prevent="
                resetForm();
                showDocumentDrawer = true;
            "
        >
            {{ __('forms.add_document') }}
        </button>
    </fieldset>
</div>
