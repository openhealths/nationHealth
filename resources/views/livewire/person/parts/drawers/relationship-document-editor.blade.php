<x-dialog-drawer
    x-model="editorOpen"
    :noTeleport="true"
    maxWidth="3/5"
    topClass="top-[57px]"
    overlayWidth="100%"
    zIndex="46"
    :stopClickPropagation="true"
>
    <x-slot name="title">
        <span x-show="editingKey !== null">{{ __('patients.document_preview.edit') }}</span>
        <span x-show="editingKey === null">{{ __('forms.add_document') }}</span>
    </x-slot>

    <form data-employee-modal class="relative" @invalid.capture="attempted = true" @submit.prevent="stageDocument()">
        <div wire:ignore data-employee-datepicker-container class="relative" @mousedown.prevent></div>

        <div class="grid min-w-0 grid-cols-1 gap-x-6 gap-y-8 pt-6 md:grid-cols-3">
            <div class="form-group group">
                <select id="previewDocumentType" class="peer input-select" x-model="draft.type" required>
                    <option value="" selected>{{ __('forms.select') }}</option>
                    <template x-for="(label, type) in relationshipTypes" :key="type">
                        <option :value="type" :selected="draft.type === type" x-text="label"></option>
                    </template>
                </select>
                <label for="previewDocumentType" class="label">{{ __('forms.document_type') }}</label>
            </div>

            <div class="form-group group">
                <input
                    id="previewDocumentNumber"
                    class="input peer"
                    x-model="draft.number"
                    pattern=".*\S.*"
                    placeholder=" "
                    required
                />
                <label for="previewDocumentNumber" class="label">{{ __('forms.document_number') }}</label>
            </div>

            <div class="form-group group">
                <input
                    id="previewDocumentIssuedBy"
                    class="input peer"
                    x-model="draft.issuedBy"
                    pattern=".*\S.*"
                    placeholder=" "
                    required
                />
                <label for="previewDocumentIssuedBy" class="label">{{ __('forms.issued_by') }}</label>
            </div>

            <div class="form-group group datepicker-wrapper">
                <input
                    id="previewDocumentIssuedAt"
                    type="text"
                    class="datepicker-input with-leading-icon input peer"
                    placeholder=" "
                    autocomplete="off"
                    datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                    x-model="draft.issuedAt"
                    @focus="
                        $el.value = draft.issuedAt;
                        if (! $el.value || isoDate($el.value)) $el.datepicker?.update();
                    "
                    @blur="$el.datepicker?.hide()"
                    required
                />
                <label for="previewDocumentIssuedAt" class="wrapped-label">
                    {{ __('forms.document_issued_at') }}
                </label>
            </div>

            <div class="form-group group datepicker-wrapper">
                <input
                    id="previewDocumentExpiry"
                    type="text"
                    class="datepicker-input with-leading-icon input peer"
                    placeholder=" "
                    autocomplete="off"
                    datepicker-min-date="{{ now()->addDay()->format(config('app.date_format')) }}"
                    x-model="draft.expirationDate"
                    @focus="
                        $el.value = draft.expirationDate;
                        if (! $el.value || isoDate($el.value)) $el.datepicker?.update();
                    "
                    @blur="$el.datepicker?.hide()"
                />
                <label for="previewDocumentExpiry" class="wrapped-label"> {{ __('forms.valid_until') }} </label>
            </div>
        </div>

        <p x-show="draft.issuedAt && ! datesValid" class="text-error">
            {{ __('patients.document_preview.date_error') }}
        </p>

        <div class="my-10 max-w-xl">
            <label for="previewDocumentScan" class="default-label">{{ __('forms.document_scans') }} *</label>
            <div class="file-input-wrapper focus-within:ring-2 focus-within:ring-blue-500">
                <label for="previewDocumentScan" class="file-input-button"> {{ __('forms.choose_file') }} </label>
                <span x-show="scanName" class="file-input-text" x-text="scanName"></span>
                <span x-show="! scanName" class="file-input-text">{{ __('forms.no_file_chosen') }}</span>
                <input
                    type="file"
                    id="previewDocumentScan"
                    accept="image/jpeg,.jpg,.jpeg"
                    aria-describedby="previewScanHint"
                    :required="! scanName"
                    :aria-invalid="invalidScan"
                    class="sr-only"
                    @change="chooseScan($el)"
                />
            </div>
            <p
                id="previewScanHint"
                class="mt-2 text-sm"
                :class="invalidScan ? 'text-error' : 'text-gray-500 dark:text-gray-400'"
            >
                {{ __('forms.max_file_size_and_format') }}
            </p>
        </div>

        <p x-show="attempted && ! canStage" role="alert" class="text-error mb-4">{{ __('forms.form_required_note') }}</p>

        <div class="flex flex-wrap gap-3">
            <button type="button" class="button-minor" @click="editorOpen = false">{{ __('forms.cancel') }}</button>
            <button type="submit" class="button-primary">
                <span x-show="editingKey !== null">{{ __('patients.document_preview.edit') }}</span>
                <span x-show="editingKey === null">{{ __('forms.add_document') }}</span>
            </button>
        </div>
    </form>
</x-dialog-drawer>
