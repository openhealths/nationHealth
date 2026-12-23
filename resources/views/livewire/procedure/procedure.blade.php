@php
    use App\Livewire\Procedure\ProcedureView;
    use App\Models\MedicalEvents\Sql\Procedure;
@endphp

<section class="section-form">
    <x-header-navigation class="breadcrumb-form">
        <x-slot name="titleMarker">
            <x-ehealth-marker />
        </x-slot>
        <x-slot name="title">{{ __('procedures.plural') }} - {{ $patientFullName }}</x-slot>
    </x-header-navigation>

    @if ($this instanceof ProcedureView)
        <div class="form mb-4">
            <livewire:components.submission-status
                :recordType="Procedure::class"
                :recordId="$procedureId"
                :recordStatusLabel="$statusLabel"
                :editUrl="$editUrl"
            />
        </div>
    @endif

    <form
        class="form"
        x-data="{
                modalProcedure: new StandaloneProcedure(@js($this->form->procedure)),
                procedureEmployees: @js($procedureEmployees),
                openServiceCatalog: false,
                selectedServiceFromCatalog: null,

                prepareProcedureForSubmit() {
                    this.modalProcedure.usedReferences = this.modalProcedure.usedReferences
                        .filter(reference => reference.id);

                    return JSON.parse(JSON.stringify(this.modalProcedure));
                },

                addUsedReference() {
                    this.modalProcedure.usedReferences.push({ id: '' });
                },

                removeUsedReference(index) {
                    this.modalProcedure.usedReferences.splice(index, 1);
                },

                selectProcedureService(service) {
                    this.modalProcedure.categoryCode = service.category;
                    this.modalProcedure.codeValue = service.id;
                    this.selectedServiceFromCatalog = service;
                    this.openServiceCatalog = false;
                },

                setPerformedType(type) {
                    const now = new Date();
                    const startTime = new Date(now.getTime() - 15 * 60 * 1000);

                    const toFormattedDate = (date) => {
                        const [yyyy, mm, dd] = date.toISOString().split('T')[0].split('-');

                        return `${dd}.${mm}.${yyyy}`;
                    };

                    const timeOptions = {
                        hour: '2-digit',
                        minute: '2-digit',
                        hour12: false
                    };

                    this.modalProcedure.performedType = type;

                    if (type === 'date_time') {
                        this.modalProcedure.performedDate = toFormattedDate(now);
                        this.modalProcedure.performedTime =
                            now.toLocaleTimeString('uk-UA', timeOptions);

                        this.modalProcedure.performedPeriodStartDate = '';
                        this.modalProcedure.performedPeriodStartTime = '';
                        this.modalProcedure.performedPeriodEndDate = '';
                        this.modalProcedure.performedPeriodEndTime = '';

                        return;
                    }

                    if (type === 'period') {
                        this.modalProcedure.performedDate = '';
                        this.modalProcedure.performedTime = '';

                        this.modalProcedure.performedPeriodStartDate =
                            toFormattedDate(startTime);
                        this.modalProcedure.performedPeriodStartTime =
                            startTime.toLocaleTimeString('uk-UA', timeOptions);
                        this.modalProcedure.performedPeriodEndDate =
                            toFormattedDate(now);
                        this.modalProcedure.performedPeriodEndTime =
                            now.toLocaleTimeString('uk-UA', timeOptions);

                        return;
                    }

                    this.modalProcedure.performedDate = '';
                    this.modalProcedure.performedTime = '';
                    this.modalProcedure.performedPeriodStartDate = '';
                    this.modalProcedure.performedPeriodStartTime = '';
                    this.modalProcedure.performedPeriodEndDate = '';
                    this.modalProcedure.performedPeriodEndTime = '';
                }
          }"
        @procedure-service-selected.window="selectProcedureService($event.detail.service)"
    >
        <fieldset @disabled($isReadonly) @class(['pointer-events-none opacity-80' => $isReadonly])>
            @include('livewire.encounter-package.procedure-parts.main-information', ['context' => 'procedure'])
            @include('livewire.encounter-package.procedure-parts.additional-information', ['context' => 'procedure'])
            @if ($isReadonly && !empty(data_get($this->form->procedure, 'encounterId')) && !empty(data_get($this->form->procedure, 'focalDevice')))
                <fieldset class="fieldset">
                    <legend class="legend">{{ __('procedures.associated_medical_device') }}</legend>

                    <div class="space-y-4">
                        @foreach (data_get($this->form->procedure, 'focalDevice', []) as $focalDevice)
                            <div class="form-row-2">
                                <div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ __('procedures.medical_device') }}
                                    </div>
                                    <div class="mt-1 text-sm text-gray-900 dark:text-white">
                                        {{ data_get($focalDevice, 'name') ?: '—' }}
                                    </div>

                                    @if (data_get($focalDevice, 'serialNumber') || data_get($focalDevice, 'statusLabel'))
                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            @if (data_get($focalDevice, 'serialNumber'))
                                                SN: {{ data_get($focalDevice, 'serialNumber') }}.
                                            @endif
                                            @if (data_get($focalDevice, 'statusLabel'))
                                                {{ __('forms.status.label') }}: {{ data_get($focalDevice, 'statusLabel') }}
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                <div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ __('procedures.medical_device_action') }}
                                    </div>
                                    <div class="mt-1 text-sm text-gray-900 dark:text-white">
                                        {{
                                            data_get(
                                                $this->dictionaries,
                                                'procedure_focal_device_actions.' . data_get($focalDevice, 'actionCode'),
                                                '—',
                                            )
                                        }}
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @include('livewire.encounter-package.procedure-parts.reason-references')
            @include('livewire.encounter-package.procedure-parts.used-codes')
            @if (!empty(data_get($this->form->procedure, 'encounterId')))
                @include('livewire.encounter-package.procedure-parts.complication-details', ['context' => 'procedure'])
            @endif
        </fieldset>

        @unless ($isReadonly)
            <x-dialog-drawer
                x-model="openServiceCatalog"
                onCloseClick="openServiceCatalog = false"
                maxWidth="4/5"
                overlayWidth="100%"
                zIndex="50"
            >
                <livewire:dictionary.service-catalog
                    lazy
                    :legal-entity="legalEntity()"
                    :selection-mode="true"
                    selection-event="procedure-service-selected"
                    :allowed-categories="array_keys($this->dictionaries['eHealth/procedure_categories'] ?? [])"
                    :key="'procedure-service-catalog'"
                />

                <div class="mt-8">
                    <button type="button" @click="openServiceCatalog = false" class="button-minor">
                        {{ __('forms.cancel') }}
                    </button>
                </div>
            </x-dialog-drawer>
        @endunless

        <div class="flex gap-8">
            <a href="{{ url()->previous() }}" type="submit" class="button-minor"> {{ __('forms.back') }} </a>

            @unless ($isReadonly)
                <button
                    @click.prevent="$wire.save(prepareProcedureForSubmit())"
                    type="submit"
                    class="button-primary-outline"
                >
                    {{ __('forms.save') }}
                </button>

                <button
                    @click="$wire.openSignatureModal(prepareProcedureForSubmit())"
                    type="button"
                    class="button-primary flex items-center gap-2"
                >
                    @icon('key', 'w-5 h-5')
                    {{ __('forms.complete_the_interaction_and_sign') }}
                    @icon('arrow-right', 'w-5 h-5')
                </button>
            @endunless
        </div>

        @unless ($isReadonly)
            <x-signature-modal method="sign" />
        @endunless
    </form>

    <livewire:components.x-message :key="time()" />
</section>

<script data-navigate-once>
    /**
     * Representation of the user's personal procedure
     */
    class StandaloneProcedure {
        constructor(obj = null) {
            const now = new Date();
            const startTime = new Date(now.getTime() - 15 * 60 * 1000);
            const toFormattedDate = (date) => {
                const [yyyy, mm, dd] = date.toISOString().split('T')[0].split('-');

                return `${dd}.${mm}.${yyyy}`;
            };

            this.status = '';
            this.basedOnIdentifier = '';
            this.referralNumber = '';
            this.usedReferences = [];
            this.categoryCode = '';
            this.codeValue = '';
            this.divisionId = '';
            this.outcomeCode = '';
            this.primarySource = true;
            this.reportOriginCode = '';
            this.reportOriginText = '';
            this.isReferralAvailable = true;
            this.referralType = '';
            this.paperReferralRequisition = '';
            this.paperReferralRequesterEmployeeName = '';
            this.paperReferralRequesterLegalEntityEdrpou = '';
            this.paperReferralRequesterLegalEntityName = '';
            this.paperReferralServiceRequestDate = '';
            this.paperReferralNote = '';
            this.note = '';
            this.reasonReferences = [];
            this.usedCodes = [];
            this.complicationDetails = [];
            this.encounterId = '';
            this.performedPeriodStartDate = toFormattedDate(startTime);
            this.performedPeriodStartTime = startTime.toLocaleTimeString('uk-UA', {
                hour: '2-digit',
                minute: '2-digit',
                hour12: false,
            });
            this.performedPeriodEndDate = toFormattedDate(now);
            this.performedPeriodEndTime = now.toLocaleTimeString('uk-UA', {
                hour: '2-digit',
                minute: '2-digit',
                hour12: false,
            });
            this.performerEmployeeId = '';
            this.performedType = 'period';
            this.performedDate = '';
            this.performedTime = '';

            if (obj) {
                Object.assign(this, JSON.parse(JSON.stringify(obj)));
            }
        }
    }
</script>

{{-- The services reach the page once through an @script instead of travelling with the component state --}}
@unless (Livewire::isLivewireRequest())
    @script
        <script>
            Alpine.store('custom/services', @json(dictionary()->services()->flattened()));
        </script>
    @endscript
@endunless
