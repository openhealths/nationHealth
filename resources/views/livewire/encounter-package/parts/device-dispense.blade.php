@use(App\Livewire\EncounterPackage\Forms\DeviceDispenseForm)

<div
    class="p-4 sm:p-8"
    id="device-dispenses-section"
    x-data="{
        maxQuantity: @js(DeviceDispenseForm::MAX_QUANTITY),
        deviceDispenses: $wire.entangle('deviceDispenseForm.deviceDispenses'),
        procedures: $wire.entangle('procedureForm.procedures'),

        get deviceRequests() {
            return $wire.deviceRequests || [];
        },

        get dispenseEmployees() {
            return $wire.deviceDispenseEmployees || [];
        },

        deviceTypeDictionaries: {
            'eHealth/assistive_devices': $wire.dictionaries['eHealth/assistive_devices'],
            'device_definition_classification_type': $wire.dictionaries['device_definition_classification_type']
        },
        deviceDefinitions: $wire.dictionaries['custom/device_definitions'],
        employee: @js($deviceDispenseEmployee),
        divisions: @js($divisions),
        legalEntityName: @js(legalEntity()->name),
        modalDeviceDispense: new DeviceDispense(),
        newDeviceDispense: false,
        openDeviceDispenseDrawer: false,
        item: 0,
        loadingDeviceRequests: false,
        deviceRequestDetailsLoadId: null,

        init() {
            if (this.deviceDispenses.some((deviceDispense) => !Array.isArray(deviceDispense.details))) {
                this.deviceDispenses = this.deviceDispenses.map(
                    (deviceDispense) => Array.isArray(deviceDispense.details) ? deviceDispense : new DeviceDispense(deviceDispense)
                );
            }
        },

        activeDeviceRequests() {
            return this.deviceRequests.filter(
                (deviceRequest) =>
                    String(deviceRequest.status).toLowerCase() === 'active' &&
                    deviceRequest.intent === 'order' &&
                    !deviceRequest.programId
            );
        },

        programDeviceRequests() {
            return this.deviceRequests.filter(
                (deviceRequest) =>
                    String(deviceRequest.status).toLowerCase() === 'active' &&
                    deviceRequest.intent === 'order' &&
                    !!deviceRequest.programId
            );
        },

        selectedDeviceRequest() {
            return this.deviceRequests.find(
                (deviceRequest) => deviceRequest.uuid === this.modalDeviceDispense.basedOnId
            ) || null;
        },

        async syncDeviceRequest(preserveDetails = false) {
            const deviceRequest = this.selectedDeviceRequest();

            this.deviceRequestDetailsLoadId = null;
            this.modalDeviceDispense.remainingQuantity = null;
            this.modalDeviceDispense.requestQuantityCode = null;

            if (!preserveDetails) {
                this.modalDeviceDispense.details = [new DeviceDispenseDetail()];
            }

            if (!deviceRequest) {
                return;
            }

            const cachedRemainingQuantity = deviceRequest.remainingQuantity ?? null;
            const modalDeviceDispense = this.modalDeviceDispense;
            const loadId = crypto.randomUUID();

            this.deviceRequestDetailsLoadId = loadId;
            this.modalDeviceDispense.remainingQuantity = cachedRemainingQuantity;

            if (!preserveDetails) {
                this.modalDeviceDispense.details.forEach((detail) => {
                    this.applyDeviceRequest(detail, deviceRequest);
                });
            }

            try {
                const details = await $wire.loadDeviceRequestDetails(deviceRequest.uuid);

                if (
                    this.deviceRequestDetailsLoadId !== loadId ||
                    this.modalDeviceDispense !== modalDeviceDispense ||
                    this.modalDeviceDispense.basedOnId !== deviceRequest.uuid
                ) {
                    return;
                }

                const currentDeviceRequest = this.selectedDeviceRequest();

                this.modalDeviceDispense.remainingQuantity = details?.remainingQuantity ?? null;

                this.modalDeviceDispense.requestQuantityCode =
                    details?.quantityCode ||
                    currentDeviceRequest?.quantityCode ||
                    deviceRequest.quantityCode ||
                    'piece';

                this.modalDeviceDispense.details.forEach((detail) => {
                    detail.quantityCode = this.modalDeviceDispense.requestQuantityCode;
                });
            } finally {
                if (this.deviceRequestDetailsLoadId === loadId) {
                    this.deviceRequestDetailsLoadId = null;
                }
            }
        },

        applyDeviceRequest(detail, deviceRequest, quantityCode = null) {
            detail.quantityCode = quantityCode || deviceRequest.quantityCode || 'piece';
            detail.deviceSelectionType = deviceRequest.deviceSelectionType;
            detail.deviceCode = deviceRequest.deviceSelectionType === 'type' ? deviceRequest.deviceId : '';
            detail.deviceCodeSystem = deviceRequest.deviceSelectionType === 'type' ? deviceRequest.deviceCodeSystem || 'eHealth/assistive_devices' : '';
            detail.deviceDefinitionId = deviceRequest.deviceSelectionType === 'model' ? deviceRequest.deviceId : '';
        },

        addDetail() {
            const detail = new DeviceDispenseDetail();
            const deviceRequest = this.selectedDeviceRequest();

            if (deviceRequest) {
                this.applyDeviceRequest(
                    detail,
                    deviceRequest,
                    this.modalDeviceDispense.requestQuantityCode
                );
            }

            this.modalDeviceDispense.details.push(detail);
        },

        isDeviceRequestModel() {
            return this.selectedDeviceRequest()?.deviceSelectionType === 'model';
        },

        onDeviceSelectionTypeChange(detail) {
            const deviceRequest = this.selectedDeviceRequest();

            detail.deviceCode = '';
            detail.deviceCodeSystem = '';
            detail.deviceDefinitionId = '';

            if (!deviceRequest) {
                return;
            }

            if (deviceRequest.deviceSelectionType === 'model') {
                detail.deviceSelectionType = 'model';
                detail.deviceDefinitionId = deviceRequest.deviceId;

                return;
            }

            if (detail.deviceSelectionType === 'type') {
                detail.deviceCode = deviceRequest.deviceId;
                detail.deviceCodeSystem = deviceRequest.deviceCodeSystem || 'eHealth/assistive_devices';
            }
        },

        deviceRequestNumber(id) {
            if (!id) {
                return '-';
            }

            const request = this.deviceRequests.find((request) => request.uuid === id);
            const number = $wire.savedDeviceRequestNumbers[id] || request?.requestNumber;

            return number && number !== id ? number : '-';
        },

        deviceTypeOptions(detail) {
            const deviceRequest = this.selectedDeviceRequest();
            const isReadonly = @js($isReadonly ?? false);

            if (this.modalDeviceDispense.basedOnId) {
                let code = detail.deviceCode;
                let system = detail.deviceCodeSystem || 'eHealth/assistive_devices';

                if (!isReadonly) {
                    if (deviceRequest?.deviceSelectionType !== 'type') {
                        return [];
                    }

                    code = deviceRequest.deviceId;
                    system = deviceRequest.deviceCodeSystem || 'eHealth/assistive_devices';
                }

                if (!code) {
                    return [];
                }

                const value = String(code);
                const label = this.deviceTypeDictionaries[system]?.[value] || (String(deviceRequest?.deviceId) === value ? deviceRequest.itemName : null);

                return [{
                    value,
                    label: label && label !== value ? label : '-'
                }];
            }

            const system = detail.deviceCodeSystem || 'eHealth/assistive_devices';
            const dictionary = this.deviceTypeDictionaries[system] || {};

            return Object.entries(dictionary).map(([value, label]) => ({
                value,
                label
            }));
        },

        deviceDefinitionOptions() {
            const deviceRequest = this.selectedDeviceRequest();

            if (!deviceRequest) {
                return this.deviceDefinitions || [];
            }

            if (deviceRequest.deviceSelectionType === 'model') {
                return (this.deviceDefinitions || []).filter((deviceDefinition) => deviceDefinition.id === deviceRequest.deviceId);
            }

            const system = deviceRequest.deviceCodeSystem || 'eHealth/assistive_devices';

            return (this.deviceDefinitions || []).filter((deviceDefinition) => (deviceDefinition.typeCodesBySystem?.[system] || []).includes(deviceRequest.deviceId));
        },

        packagingCount(detail) {
            if (detail.deviceSelectionType !== 'model') {
                return 1;
            }

            const deviceDefinition = this.deviceDefinitions.find((deviceDefinition) => deviceDefinition.id === detail.deviceDefinitionId);
            const count = Number(deviceDefinition?.packagingCount);

            return Number.isInteger(count) && count > 0 ? count : 1;
        },

        carePlanId(id) {
            const deviceRequest = this.deviceRequests.find((request) => request.uuid === id);

            return deviceRequest?.carePlanUuid || deviceRequest?.carePlanId || '-';
        },

        employeeName(id) {
            const employee = this.dispenseEmployees.find((employee) => employee.uuid === id);

            return employee?.name || (this.employee.uuid === id ? this.employee.name : '-');
        },

        procedureOptions() {
            const procedures = (this.procedures ?? []).filter(
                (procedure) => @js($isReadonly ?? false) ||
                    procedure.status === 'completed'
            );

            return Object.fromEntries(
                procedures.map((procedure) => [
                    procedure.uuid,
                    this.procedureLabel(procedure)
                ])
            );
        },

        procedureLabel(procedure) {
            const service = Object.values($store['custom/services'] ?? {}).find((service) => service.id === procedure.codeValue);

            return service ? `${service.code} / ${service.name}` : procedure.codeValue || procedure.uuid || '-';
        },

        deviceName(detail) {
            if (detail.deviceSelectionType === 'model') {
                return this.deviceDefinitions.find((deviceDefinition) => deviceDefinition.id === detail.deviceDefinitionId)?.name || '-';
            }

            const system = detail.deviceCodeSystem || 'eHealth/assistive_devices';

            return this.deviceTypeDictionaries[system]?.[detail.deviceCode] || detail.deviceCode || '-';
        },

        deviceSelectionTypeName(detail) {
            return detail.deviceSelectionType === 'model' ? '{{ __('device-dispenses.model') }}' : '{{ __('device-dispenses.type') }}';
        },

        deviceRequestOptionLabel(deviceRequest) {
            return deviceRequest.requestNumber;
        },

        supportingInfoName(supporting) {
            const dictName = $wire.dictionaries['eHealth/LOINC/observation_codes']?.[supporting.code] || $wire.dictionaries['eHealth/ICF/classifiers']?.[supporting.code] || $wire.dictionaries['eHealth/ICPC2/condition_codes']?.[supporting.code];

            if (dictName) {
                return `${supporting.code} - ${dictName}`;
            }

            const service = Object.values($store['custom/services'] ?? {}).find(
                (service) => service.id === supporting.code
            );

            return service ? `${service.code} / ${service.name}` : supporting.code || supporting.uuid || '-';
        },

        statusName(status) {
            const statuses = {
                completed: '{{ __('device-dispenses.status.completed') }}',
                entered_in_error: '{{ __('device-dispenses.status.entered_in_error') }}',
                in_progress: '{{ __('device-dispenses.status.in_progress') }}',
                stopped: '{{ __('device-dispenses.status.stopped') }}',
                unknown: '{{ __('device-dispenses.status.unknown') }}',
                preparation: '{{ __('device-dispenses.status.preparation') }}',
                canceled: '{{ __('device-dispenses.status.canceled') }}'
            };

            return statuses[status] || '-';
        },

        async createDeviceDispense() {
            this.loadingDeviceRequests = true;

            try {
                await $wire.loadActiveDeviceRequests();
            } finally {
                this.loadingDeviceRequests = false;
            }

            this.newDeviceDispense = true;
            this.deviceRequestDetailsLoadId = null;
            this.modalDeviceDispense = new DeviceDispense();
            this.modalDeviceDispense.performerId = this.employee.uuid || '';
            this.modalDeviceDispense.performerName = this.employee.name || '';
            this.modalDeviceDispense.locationId = $wire.form.encounter.divisionId || '';
            this.modalDeviceDispense.whenHandedOverDate = $wire.form.encounter.periodDate || '';
            this.modalDeviceDispense.whenHandedOverTime = $wire.form.encounter.periodStart || '';
            this.openDeviceDispenseDrawer = true;
        },

        async editDeviceDispense(index) {
            this.deviceRequestDetailsLoadId = null;
            this.item = index;
            this.modalDeviceDispense = new DeviceDispense(this.deviceDispenses[index]);
            this.newDeviceDispense = false;
            this.openDeviceDispenseDrawer = true;

            if (!@js($isReadonly ?? false) && this.modalDeviceDispense.basedOnId) {
                await this.syncDeviceRequest(true);
            }
        },

        saveDeviceDispense() {
            if (!this.canSaveDeviceDispense()) {
                return;
            }

            const deviceDispense = JSON.parse(JSON.stringify(this.modalDeviceDispense));
            const deviceRequest = this.selectedDeviceRequest();

            deviceDispense.performerName = this.employeeName(deviceDispense.performerId);

            deviceDispense.details.forEach((detail) => {
                detail.quantity = Number(detail.quantity);
                detail.deviceCodeSystem = detail.deviceSelectionType === 'type' ? deviceRequest?.deviceCodeSystem || detail.deviceCodeSystem || 'eHealth/assistive_devices' : '';
            });

            if (this.newDeviceDispense) {
                this.deviceDispenses.push(deviceDispense);
            } else {
                this.deviceDispenses.splice(this.item, 1, deviceDispense);
            }

            this.openDeviceDispenseDrawer = false;
        },

        isDeviceDispenseDateInvalid() {
            const deviceRequest = this.selectedDeviceRequest();
            const date = this.modalDeviceDispense.whenHandedOverDate;
            const time = this.modalDeviceDispense.whenHandedOverTime;

            if (!deviceRequest?.authoredOnLocal || !date || !time) {
                return false;
            }

            const [day, month, year] = date.split('.');

            if (!day || !month || !year) {
                return false;
            }

            const whenHandedOver = `${year}-${month}-${day} ${time}:00.000000`;

            return whenHandedOver < deviceRequest.authoredOnLocal;
        },

        isDeviceDispenseOutsideEncounterPeriod() {
            const encounter = $wire.form.encounter;
            const date = this.modalDeviceDispense.whenHandedOverDate;
            const time = this.modalDeviceDispense.whenHandedOverTime;

            if (!date || !time || !encounter.periodDate || !encounter.periodStart || !encounter.periodEnd) {
                return false;
            }

            return date !== encounter.periodDate || time < encounter.periodStart || time > encounter.periodEnd;
        },

        isDeviceQuantityInvalid(detail) {
            const quantity = Number(detail.quantity);

            return !Number.isInteger(quantity) || quantity < 1;
        },

        otherDeviceDispensesQuantity() {
            const deviceDispense = this.modalDeviceDispense;

            return this.deviceDispenses
                .filter((dispense, index) => (this.newDeviceDispense || index !== this.item) && dispense.basedOnId === deviceDispense.basedOnId)
                .flatMap((dispense) => dispense.details || [])
                .reduce((quantity, detail) => quantity + Number(detail.quantity || 0), 0);
        },

        maxDeviceQuantity(detailIndex) {
            const deviceRequest = this.selectedDeviceRequest();

            if (!deviceRequest || deviceRequest.quantityDetailsLoaded !== true || deviceRequest.hasQuantityLimit !== true) {
                return this.maxQuantity;
            }

            const remainingQuantity = deviceRequest.remainingQuantity;

            if (remainingQuantity == null) {
                return this.maxQuantity;
            }

            const otherDetailsQuantity = this.modalDeviceDispense.details
                .filter((detail, index) => index !== detailIndex)
                .reduce((quantity, detail) => quantity + Math.max(0, Number(detail.quantity) || 0), 0);

            return Math.min(
                this.maxQuantity,
                Math.max(0, Number(remainingQuantity) - this.otherDeviceDispensesQuantity() - otherDetailsQuantity)
            );
        },

        isDeviceQuantityExceeded(detail, detailIndex) {
            const maximum = this.maxDeviceQuantity(detailIndex);

            return maximum !== null && Number(detail.quantity) > maximum;
        },

        deviceRequestAuthoredOnLabel() {
            const authoredOn = this.selectedDeviceRequest()?.authoredOnLocal;

            if (!authoredOn) {
                return '-';
            }

            const [date, time] = authoredOn.split(' ');

            return `${date.split('-').reverse().join('.')} ${time.split('.')[0]}`;
        },

        canSaveDeviceDispense() {
            const deviceDispense = this.modalDeviceDispense;
            const deviceRequest = this.selectedDeviceRequest();

            if (this.deviceRequestDetailsLoadId !== null) {
                return false;
            }

            const totalQuantity = deviceDispense.details.reduce(
                (quantity, detail) => quantity + Number(detail.quantity || 0),
                0
            );

            const otherQuantity = this.otherDeviceDispensesQuantity();

            const remainingQuantity =
                deviceRequest?.remainingQuantity ?? deviceDispense.remainingQuantity;

            return this.dispenseEmployees.some((employee) => employee.uuid === deviceDispense.performerId) &&
                deviceDispense.locationId &&
                (
                    deviceDispense.primarySource === true ||
                    !!deviceDispense.reportOriginCode
                ) &&
                (
                    (
                        !deviceDispense.externalProviderName &&
                        !deviceDispense.externalProviderEdrpou
                    ) ||
                    (
                        !!deviceDispense.externalProviderName &&
                        /^[0-9]{8}$/.test(deviceDispense.externalProviderEdrpou)
                    )
                ) &&
                deviceDispense.whenHandedOverDate &&
                deviceDispense.whenHandedOverTime &&
                !this.isDeviceDispenseDateInvalid() &&
                !this.isDeviceDispenseOutsideEncounterPeriod() &&
                deviceDispense.details.length > 0 &&
                (
                    !deviceDispense.basedOnId ||
                    (
                        deviceRequest?.quantityDetailsLoaded === true &&
                        (
                            deviceRequest.hasQuantityLimit === false ||
                            (
                                remainingQuantity !== null &&
                                totalQuantity + otherQuantity <= Number(remainingQuantity)
                            )
                        )
                    )
                ) &&
                deviceDispense.details.every((detail, detailIndex) =>
                    (!this.isDeviceRequestModel() || detail.deviceSelectionType === 'model') &&
                    !this.isDeviceQuantityInvalid(detail) &&
                    !this.isDeviceQuantityExceeded(detail, detailIndex) &&
                    Number(detail.quantity) % this.packagingCount(detail) === 0 &&
                    (
                        (
                            detail.deviceSelectionType === 'type' &&
                            detail.deviceCode &&
                            (
                                !deviceDispense.basedOnId ||
                                (
                                    deviceRequest?.deviceSelectionType === 'type' &&
                                    detail.deviceCode === deviceRequest.deviceId &&
                                    detail.deviceCodeSystem === (
                                        deviceRequest.deviceCodeSystem || 'eHealth/assistive_devices'
                                    )
                                )
                            )
                        ) ||
                        (detail.deviceSelectionType === 'model' && detail.deviceDefinitionId)
                    )
                );
        }
    }"
>
    <div class="space-y-4">
        <template x-for="(deviceDispense, index) in deviceDispenses" :key="deviceDispense.uuid || index">
            <div class="record-inner-card">
                <div class="record-inner-header">
                    <div class="record-inner-checkbox-col">
                        <label :for="`deviceDispenseRecord${index}`" class="sr-only">
                            {{ __('forms.select') }}
                        </label>

                        <input
                            type="checkbox"
                            :id="`deviceDispenseRecord${index}`"
                            class="default-checkbox h-5 w-5"
                            disabled
                        />
                    </div>

                    <div class="record-inner-column flex-1">
                        <div class="record-inner-label">
                            {{ __('device-dispenses.product') }}
                        </div>

                        <div
                            class="record-inner-value text-[16px]"
                            x-text="deviceDispense.details.map((detail) => deviceName(detail)).join(', ')"
                        ></div>
                    </div>

                    <div class="record-inner-action-col">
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
                                    if (!this.openDropdown) {
                                        return;
                                    }

                                    this.openDropdown = false;
                                    focusAfter && focusAfter.focus();
                                },
                            }"
                            @keydown.escape.prevent.stop="close($refs.button)"
                            @focusin.window="$refs.panel && !$refs.panel.contains($event.target) && close()"
                            x-id="['dropdown-button']"
                            class="relative"
                        >
                            @if ($isReadonly ?? false)
                                <a
                                    href="#"
                                    @click.prevent="editDeviceDispense(index)"
                                    class="record-inner-action-btn"
                                    title="{{ __('forms.view') }}"
                                >
                                    @icon('eye', 'w-6 h-6')

                                    <span class="sr-only">
                                        {{ __('forms.view') }}
                                    </span>
                                </a>
                            @else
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

                                <div class="absolute right-0 z-50">
                                    <div
                                        x-ref="panel"
                                        x-show="openDropdown"
                                        x-transition.origin.top.left
                                        @click.outside="close($refs.button)"
                                        :id="$id('dropdown-button')"
                                        x-cloak
                                        class="dropdown-panel relative"
                                    >
                                        <button
                                            type="button"
                                            @click.prevent="
                                                editDeviceDispense(index);
                                                close($refs.button);
                                            "
                                        >
                                            {{ __('forms.edit') }}
                                        </button>

                                        <button
                                            type="button"
                                            class="dropdown-delete"
                                            @click.prevent="
                                                deviceDispenses.splice(index, 1);
                                                close($refs.button);
                                            "
                                        >
                                            {{ __('forms.delete') }}
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="record-inner-body">
                    <div class="record-inner-grid-container">
                        <div class="grid w-full grid-cols-2 gap-x-4 gap-y-4 xl:grid-cols-4">
                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.date_and_time') }}
                                </div>

                                <div
                                    class="record-inner-subvalue"
                                    x-text="`${deviceDispense.whenHandedOverDate || '-'} ${deviceDispense.whenHandedOverTime || ''}`"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.procedure_id') }}
                                </div>

                                <div
                                    class="record-inner-subvalue break-all"
                                    x-text="deviceDispense.partOfId || '-'"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.care_plan_id') }}
                                </div>

                                <div
                                    class="record-inner-subvalue break-all"
                                    x-text="carePlanId(deviceDispense.basedOnId)"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.related_prescription_episode_id') }}
                                </div>

                                <div
                                    class="record-inner-subvalue break-all"
                                    x-text="deviceDispense.originEpisodeId || '-'"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.legal_entity') }}
                                </div>

                                <div
                                    class="record-inner-subvalue"
                                    x-text="deviceDispense.legalEntityName || legalEntityName"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.employee') }}
                                </div>

                                <div
                                    class="record-inner-subvalue"
                                    x-text="deviceDispense.performerName || employeeName(deviceDispense.performerId)"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.created_at') }}
                                </div>

                                <div
                                    class="record-inner-subvalue"
                                    x-text="deviceDispense.createdDate || $wire.form.encounter.periodDate || '-'"
                                ></div>
                            </div>

                            <div>
                                <div class="record-inner-label">
                                    {{ __('forms.status.label') }}
                                </div>

                                <div
                                    class="record-inner-subvalue"
                                    x-text="statusName(deviceDispense.status)"
                                ></div>
                            </div>

                            <template
                                x-for="(detail, detailIndex) in deviceDispense.details"
                                :key="detailIndex"
                            >
                                <div class="col-span-2">
                                    <div class="record-inner-label">
                                        {{ __('device-dispenses.specify_type_or_model') }}
                                    </div>

                                    <div
                                        class="record-inner-subvalue"
                                        x-text="deviceSelectionTypeName(detail)"
                                    ></div>

                                    <div
                                        class="record-inner-label"
                                        x-text="
                                            detail.deviceSelectionType === 'model'
                                                ? '{{ __('device-dispenses.device_model') }}'
                                                : '{{ __('device-dispenses.device_type') }}'
                                        "
                                    ></div>

                                    <div
                                        class="record-inner-subvalue"
                                        x-text="deviceName(detail)"
                                    ></div>

                                    <div class="record-inner-label">
                                        {{ __('device-dispenses.quantity') }}
                                    </div>

                                    <div
                                        class="record-inner-subvalue"
                                        x-text="detail.quantity"
                                    ></div>
                                </div>
                            </template>

                            <div class="col-span-2 xl:col-span-4">
                                <div class="record-inner-label">
                                    {{ __('device-dispenses.supporting_info') }}
                                </div>

                                <template x-if="!deviceDispense.supportingInfo?.length">
                                    <div class="record-inner-subvalue">-</div>
                                </template>

                                <template x-if="deviceDispense.supportingInfo?.length">
                                    <div class="space-y-1">
                                        <template
                                            x-for="supporting in deviceDispense.supportingInfo"
                                            :key="supporting.uuid"
                                        >
                                            <div
                                                class="record-inner-subvalue"
                                                x-text="supportingInfoName(supporting)"
                                            ></div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>

    @unless ($isReadonly ?? false)
        <button
            type="button"
            @click.prevent="createDeviceDispense()"
            class="item-add my-5"
        >
            {{ __('device-dispenses.dispense') }}
        </button>
    @endunless

    <x-dialog-drawer
        x-model="openDeviceDispenseDrawer"
        maxWidth="4/5"
        wire:ignore
    >
        <x-slot name="title">
            <x-ehealth-marker />
            {{ __('device-dispenses.new') }}
        </x-slot>

        <form>
            <fieldset @disabled($isReadonly ?? false) class="min-w-0">
                <div class="grid min-w-0" style="row-gap: 64px;">

                    {{-- Dispense information --}}
                    <fieldset class="fieldset mb-0! w-full min-w-0 max-w-none! rounded-2xl! shadow-none!">
                        <legend class="legend">
                            {{ __('device-dispenses.dispense_information') }}
                        </legend>

                        <div class="form-row-2 form-row-aligned">
                            <div class="form-group group">
                                @if ($isReadonly ?? false)
                                    <input
                                        type="text"
                                        id="deviceDispenseBasedOn"
                                        class="input-select peer cursor-not-allowed!"
                                        :value="deviceRequestNumber(modalDeviceDispense.basedOnId)"
                                        disabled
                                    />
                                @else
                                    <select
                                        x-model="modalDeviceDispense.basedOnId"
                                        @change="syncDeviceRequest()"
                                        id="deviceDispenseBasedOn"
                                        class="input-select peer"
                                    >
                                        <option value="">
                                            {{ __('forms.select') }}
                                        </option>

                                        <template
                                            x-for="deviceRequest in activeDeviceRequests()"
                                            :key="deviceRequest.uuid"
                                        >
                                            <option
                                                :value="deviceRequest.uuid"
                                                x-text="deviceRequestOptionLabel(deviceRequest)"
                                            ></option>
                                        </template>
                                    </select>
                                @endif

                                <label for="deviceDispenseBasedOn" class="label">
                                    {{ __('device-dispenses.prescription_erequest') }}
                                </label>

                                @unless ($isReadonly ?? false)
                                    <div class="mt-1 space-y-1">
                                        <p
                                            x-show="
                                                !loadingDeviceRequests &&
                                                activeDeviceRequests().length === 0 &&
                                                programDeviceRequests().length === 0
                                            "
                                            x-cloak
                                            class="text-sm text-gray-500"
                                        >
                                            {{ __('device-dispenses.no_active_device_requests') }}
                                        </p>

                                        <p
                                            x-show="
                                                !loadingDeviceRequests &&
                                                activeDeviceRequests().length === 0 &&
                                                programDeviceRequests().length > 0
                                            "
                                            x-cloak
                                            class="text-sm text-amber-600 dark:text-amber-400"
                                        >
                                            {{ __('device-dispenses.no_device_requests_without_program') }}
                                        </p>
                                    </div>
                                @endunless
                            </div>

                            <div class="form-group group">
                                <x-forms.listbox
                                    x-model="modalDeviceDispense.partOfId"
                                    id="deviceDispenseProcedure"
                                    options-expression="procedureOptions()"
                                    :is-clearable="true"
                                    :is-disabled="($isReadonly ?? false) ? 'true' : 'false'"
                                />

                                <label for="deviceDispenseProcedure" class="label">
                                    {{ __('procedures.link') }}
                                </label>
                            </div>
                        </div>

                        <div class="form-row-2 form-row-aligned mt-6">
                            @if ($isReadonly ?? false)
                                <div class="form-group group">
                                    <input
                                        type="text"
                                        id="deviceDispensePerformer"
                                        class="input-select peer cursor-not-allowed!"
                                        :value="modalDeviceDispense.performerName || employeeName(modalDeviceDispense.performerId)"
                                        disabled
                                    />

                                    <label for="deviceDispensePerformer" class="label">
                                        {{ __('device-dispenses.employee') }}
                                    </label>
                                </div>
                            @else
                                <x-forms.listbox
                                    x-model="modalDeviceDispense.performerId"
                                    id="deviceDispensePerformer"
                                    options-expression="employeeListboxOptions(dispenseEmployees)"
                                    :label="__('device-dispenses.employee')"
                                    :is-clearable="true"
                                    :is-required="true"
                                    required-when="true"
                                    class="form-group group min-w-0"
                                />
                            @endif

                            <x-forms.listbox
                                x-model="modalDeviceDispense.locationId"
                                id="deviceDispenseLocation"
                                :options="array_column($divisions, 'name', 'uuid')"
                                :label="__('device-dispenses.division')"
                                :is-clearable="true"
                                :is-required="true"
                                :is-disabled="($isReadonly ?? false) ? 'true' : 'false'"
                                required-when="true"
                                class="form-group group min-w-0"
                            />
                        </div>

                        <div class="form-row-2 mt-6 mb-0!">
                            <div class="min-w-0">
                                <div class="form-group group relative flex justify-between">
                                    <div class="min-w-0 flex-1">
                                        <x-forms.date
                                            x-model="modalDeviceDispense.whenHandedOverDate"
                                            x-bind:datepicker-max-date="$wire.form.encounter.periodDate"
                                            id="deviceDispenseWhenHandedOverDate"
                                            required
                                            :label="__('device-dispenses.date_and_time')"
                                        />
                                    </div>

                                    <div class="-ml-px w-32">
                                        <x-forms.time
                                            x-model="modalDeviceDispense.whenHandedOverTime"
                                            id="deviceDispenseWhenHandedOverTime"
                                            required
                                            :aria-label="__('forms.time')"
                                        />
                                    </div>
                                </div>

                                @unless ($isReadonly ?? false)
                                    <div class="space-y-2">
                                        <p
                                            x-show="isDeviceDispenseDateInvalid()"
                                            x-cloak
                                            class="text-error"
                                        >
                                            {{ __('device-dispenses.validation.when_handed_over_before_request') }}

                                            <span class="mt-1 block font-medium">
                                                {{ __('device-dispenses.request_created_at') }}:
                                                <span x-text="deviceRequestAuthoredOnLabel()"></span>
                                            </span>
                                        </p>

                                        <p
                                            x-show="isDeviceDispenseOutsideEncounterPeriod()"
                                            x-cloak
                                            class="text-error"
                                        >
                                            {{ __('device-dispenses.validation.when_handed_over_outside_encounter_period') }}

                                            <span class="mt-1 block font-medium">
                                                {{ __('device-dispenses.encounter_period') }}:
                                                <span
                                                    x-text="`${$wire.form.encounter.periodDate}, ${$wire.form.encounter.periodStart} – ${$wire.form.encounter.periodEnd}`"
                                                ></span>
                                            </span>
                                        </p>
                                    </div>
                                @endunless
                            </div>
                        </div>
                    </fieldset>

                    {{-- Device details --}}
                    <div class="grid min-w-0 gap-16">
                        <template
                            x-for="(detail, detailIndex) in modalDeviceDispense.details"
                            :key="detail.key"
                        >
                            <div class="relative min-w-0">
                                <fieldset class="fieldset mb-0! w-full min-w-0 max-w-none! rounded-2xl! shadow-none!">
                                    <legend class="legend mr-16">
                                        {{ __('device-dispenses.device_information') }}
                                        №<span x-text="detailIndex + 1"></span>
                                    </legend>

                                    <div class="mb-6 grid grid-cols-1 items-start gap-x-6 gap-y-4 md:grid-cols-2">
                                        <div class="form-group group min-w-0">
                                            <select
                                                x-model="detail.deviceSelectionType"
                                                @change="onDeviceSelectionTypeChange(detail)"
                                                :id="`deviceDispenseSelectionType${detailIndex}`"
                                                :disabled="@js($isReadonly ?? false) || isDeviceRequestModel()"
                                                @class([
                                                    'input-select peer md:self-stretch! disabled:cursor-not-allowed!',
                                                    'disabled:text-gray-500! dark:disabled:text-gray-400!' => !($isReadonly ?? false),
                                                ])
                                                required
                                            >
                                                <template x-if="!modalDeviceDispense.basedOnId">
                                                    <option value="">
                                                        {{ __('forms.select') }}
                                                    </option>
                                                </template>

                                                <option value="type">
                                                    {{ __('device-dispenses.type') }}
                                                </option>

                                                <option value="model">
                                                    {{ __('device-dispenses.model') }}
                                                </option>
                                            </select>

                                            <label
                                                :for="`deviceDispenseSelectionType${detailIndex}`"
                                                class="label"
                                            >
                                                {{ __('device-dispenses.specify_type_or_model') }}
                                            </label>
                                        </div>

                                        <div class="form-group group min-w-0">
                                            <div class="min-w-0 md:grid md:self-stretch!">
                                                <template x-if="detail.deviceSelectionType === 'type' && !modalDeviceDispense.basedOnId">
                                                    <div class="relative min-w-0 md:grid">
                                                        <x-forms.listbox
                                                            x-model="detail.deviceCode"
                                                            ::id="`deviceDispenseDeviceType${detailIndex}`"
                                                            options-expression="Object.fromEntries(deviceTypeOptions(detail).map(option => [option.value, option.label]))"
                                                            :is-disabled="($isReadonly ?? false) ? 'true' : '!!modalDeviceDispense.basedOnId'"
                                                            :is-clearable="true"
                                                            required-when="true"
                                                            class="md:grid md:[&_.form-listbox]:grid [&_button:disabled]:cursor-not-allowed! {{ ($isReadonly ?? false) ? '' : '[&_button:disabled]:text-gray-500! dark:[&_button:disabled]:text-gray-400!' }}"
                                                        />

                                                        <label
                                                            :for="`deviceDispenseDeviceType${detailIndex}`"
                                                            class="label"
                                                        >
                                                            {{ __('device-dispenses.device_type') }}
                                                        </label>
                                                    </div>
                                                </template>

                                                <template x-if="detail.deviceSelectionType === 'type' && modalDeviceDispense.basedOnId">
                                                    <div class="relative min-w-0 md:grid">
                                                        <select
                                                            :id="`deviceDispenseDeviceType${detailIndex}`"
                                                            @class([
                                                                'input-select peer md:self-stretch! cursor-not-allowed!',
                                                                'text-gray-500! dark:text-gray-400!' => !($isReadonly ?? false),
                                                            ])
                                                            disabled
                                                        >
                                                            <option
                                                                :value="detail.deviceCode"
                                                                x-text="detail.deviceCode ? deviceTypeOptions(detail)[0]?.label : '{{ __('forms.select') }}'"
                                                            ></option>
                                                        </select>

                                                        <label
                                                            :for="`deviceDispenseDeviceType${detailIndex}`"
                                                            class="label"
                                                        >
                                                            {{ __('device-dispenses.device_type') }}
                                                        </label>
                                                    </div>
                                                </template>

                                                <template x-if="detail.deviceSelectionType === 'model'">
                                                    <div class="relative min-w-0 md:grid">
                                                        <x-forms.listbox
                                                            x-model="detail.deviceDefinitionId"
                                                            ::id="`deviceDispenseDeviceModel${detailIndex}`"
                                                            options-expression="Object.fromEntries(deviceDefinitionOptions().map(deviceDefinition => [deviceDefinition.id, deviceDefinition.name]))"
                                                            :is-disabled="($isReadonly ?? false) ? 'true' : 'isDeviceRequestModel()'"
                                                            :is-clearable="true"
                                                            required-when="true"
                                                            class="md:grid md:[&_.form-listbox]:grid [&_button:disabled]:cursor-not-allowed! {{ ($isReadonly ?? false) ? '' : '[&_button:disabled]:text-gray-500! dark:[&_button:disabled]:text-gray-400!' }}"
                                                        />

                                                        <label
                                                            :for="`deviceDispenseDeviceModel${detailIndex}`"
                                                            class="label"
                                                        >
                                                            {{ __('device-dispenses.device_model') }}
                                                        </label>
                                                    </div>
                                                </template>

                                                <div
                                                    class="relative md:grid"
                                                    x-show="!detail.deviceSelectionType"
                                                    x-cloak
                                                >
                                                    <select
                                                        :id="`deviceDispenseDevicePlaceholder${detailIndex}`"
                                                        @class([
                                                            'input-select peer cursor-not-allowed!',
                                                            'text-gray-500! dark:text-gray-400!' => !($isReadonly ?? false),
                                                        ])
                                                        disabled
                                                    >
                                                        <option value="" selected>
                                                            {{ __('device-dispenses.select_device_type_or_model_first') }}
                                                        </option>
                                                    </select>

                                                    <label
                                                        :for="`deviceDispenseDevicePlaceholder${detailIndex}`"
                                                        class="label"
                                                    >
                                                        {{ __('device-dispenses.device_type') }}
                                                    </label>
                                                </div>
                                            </div>

                                            @unless ($isReadonly ?? false)
                                                <p
                                                    x-show="detail.deviceSelectionType === 'model' && selectedDeviceRequest()?.deviceSelectionType === 'type' && deviceDefinitionOptions().length === 0"
                                                    x-cloak
                                                    class="mt-2 text-error"
                                                >
                                                    {{ __('device-dispenses.validation.no_models_for_request_type') }}
                                                </p>
                                            @endunless
                                        </div>
                                    </div>

                                    <div class="form-row-2 mb-0!">
                                        <div class="min-w-0">
                                            <div class="form-group group relative mb-0!">
                                                <input
                                                    :value="detail.quantity ?? ''"
                                                    type="text"
                                                    inputmode="numeric"
                                                    pattern="[1-9][0-9]*"
                                                    @input="
                                                        if (/^[0-9]*$/.test($event.target.value)) {
                                                            detail.quantity = $event.target.value;
                                                        } else {
                                                            $event.target.value = detail.quantity ?? '';
                                                        }
                                                    "
                                                    :id="`deviceDispenseQuantity${detailIndex}`"
                                                    :class="{'input-error': isDeviceQuantityInvalid(detail) || isDeviceQuantityExceeded(detail, detailIndex)}"
                                                    :aria-invalid="isDeviceQuantityInvalid(detail) || isDeviceQuantityExceeded(detail, detailIndex)"
                                                    class="input peer"
                                                    placeholder=" "
                                                    required
                                                />

                                                <label
                                                    :for="`deviceDispenseQuantity${detailIndex}`"
                                                    class="label"
                                                >
                                                    {{ __('device-dispenses.quantity_integer') }}
                                                </label>

                                                @unless ($isReadonly ?? false)
                                                    <button
                                                        type="button"
                                                        @click="detail.quantity = null"
                                                        class="absolute top-1/2 right-2.5 -translate-y-1/2 text-gray-400"
                                                        tabindex="-1"
                                                    >
                                                        @icon('close', 'h-4 w-4')
                                                    </button>
                                                @endunless
                                            </div>

                                            @unless ($isReadonly ?? false)
                                                <p
                                                    x-show="isDeviceQuantityInvalid(detail)"
                                                    x-cloak
                                                    class="text-error"
                                                >
                                                    {{ __('device-dispenses.validation.invalid_quantity') }}
                                                </p>
                                            @endunless

                                            @unless ($isReadonly ?? false)
                                                <p
                                                    x-show="isDeviceQuantityExceeded(detail, detailIndex)"
                                                    x-cloak
                                                    class="text-error"
                                                    x-text="@js(__('device-dispenses.validation.quantity_exceeds_max')).replace(':max', maxDeviceQuantity(detailIndex))"
                                                ></p>
                                            @endunless

                                            <p
                                                x-show="packagingCount(detail) > 1"
                                                :class="Number(detail.quantity) % packagingCount(detail) !== 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400'"
                                                class="mt-2 text-sm"
                                                x-cloak
                                            >
                                                {{ __('device-requests.value_labels.packaging_count') }}:
                                                <span x-text="packagingCount(detail)"></span>
                                            </p>
                                        </div>
                                    </div>

                                    @unless ($isReadonly ?? false)
                                        <button
                                            type="button"
                                            class="item-add mt-6"
                                            x-show="detailIndex === modalDeviceDispense.details.length - 1"
                                            @click="addDetail()"
                                        >
                                            {{ __('device-dispenses.add_device') }}
                                        </button>
                                    @endunless
                                </fieldset>

                                @unless ($isReadonly ?? false)
                                    <button
                                        type="button"
                                        x-show="modalDeviceDispense.details.length > 1"
                                        x-cloak
                                        @click="modalDeviceDispense.details.splice(detailIndex, 1)"
                                        class="absolute top-3 right-4 z-10 flex shrink-0 -translate-y-1/2 cursor-pointer items-center justify-center rounded-full border border-gray-300 bg-white text-gray-700 transition-colors hover:text-red-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300"
                                        style="width: 56px; height: 56px;"
                                        aria-label="{{ __('forms.delete') }}"
                                        title="{{ __('forms.delete') }}"
                                    >
                                        <span style="display: block; width: 28px; height: 28px; flex: none;">
                                            @icon('delete', 'block w-full h-full')
                                        </span>
                                    </button>
                                @endunless
                            </div>
                        </template>

                        @unless ($isReadonly ?? false)
                            <button
                                type="button"
                                class="item-add"
                                x-show="modalDeviceDispense.details.length === 0"
                                @click="addDetail()"
                            >
                                {{ __('device-dispenses.add_device') }}
                            </button>
                        @endunless
                    </div>

                    {{-- Supporting medical information --}}
                    @include('livewire.encounter-package.device-dispense-parts.supporting-info')

                    {{-- Additional information --}}
                    <fieldset class="fieldset mb-0! w-full min-w-0 max-w-none! rounded-2xl! shadow-none!">
                        <legend class="legend">
                            {{ __('device-dispenses.additional') }}
                        </legend>

                        <div>
                            <label for="deviceDispenseNote" class="label-modal">
                                {{ __('device-dispenses.note_label') }}
                            </label>

                            <textarea
                                x-model="modalDeviceDispense.note"
                                id="deviceDispenseNote"
                                class="textarea min-h-10 resize-none field-sizing-content"
                                rows="1"
                                maxlength="3000"
                                placeholder="{{ __('device-dispenses.note_label') }}"
                            ></textarea>
                        </div>

                        {{--
                        <div class="mb-8 grid grid-cols-1 gap-6 md:grid-cols-2 md:items-center">
                            <div class="flex min-w-0 flex-wrap items-center gap-4">
                                <h2 class="default-p ms-0! font-bold">
                                    {{ __('medical-events.information_source') }}
                                </h2>

                                <div class="flex items-center">
                                    <input
                                        x-model.boolean="modalDeviceDispense.primarySource"
                                        @change="modalDeviceDispense.reportOriginCode = ''"
                                        id="deviceDispenseSourcePerformer"
                                        type="radio"
                                        value="true"
                                        name="deviceDispensePrimarySource"
                                        class="default-radio"
                                    />

                                    <label
                                        for="deviceDispenseSourcePerformer"
                                        class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300"
                                    >
                                        {{ __('medical-events.performer') }}
                                    </label>
                                </div>

                                <div class="flex items-center">
                                    <input
                                        x-model.boolean="modalDeviceDispense.primarySource"
                                        id="deviceDispenseSourceOther"
                                        type="radio"
                                        value="false"
                                        name="deviceDispensePrimarySource"
                                        class="default-radio"
                                    />

                                    <label
                                        for="deviceDispenseSourceOther"
                                        class="ms-2 text-sm font-medium text-gray-900 dark:text-gray-300"
                                    >
                                        {{ __('medical-events.other_source') }}
                                    </label>
                                </div>
                            </div>

                            <div
                                x-show="modalDeviceDispense.primarySource === false"
                                x-cloak
                                class="form-group group"
                            >
                                <x-forms.listbox
                                    x-model="modalDeviceDispense.reportOriginCode"
                                    id="deviceDispenseReportOrigin"
                                    :options="$this->dictionaries['eHealth/report_origins']"
                                    :label="__('device-dispenses.source_reference')"
                                    :is-clearable="true"
                                    :is-disabled="($isReadonly ?? false) ? 'true' : 'false'"
                                    required-when="modalDeviceDispense.primarySource === false"
                                />
                            </div>
                        </div>

                        <h2 class="mb-8 text-lg font-bold text-gray-900 dark:text-white">
                            {{ __('device-dispenses.external_provider') }}
                        </h2>

                        <div class="form-row-2 form-row-aligned mb-0!">
                            <div class="form-group group">
                                <input
                                    x-model.trim="modalDeviceDispense.externalProviderName"
                                    type="text"
                                    id="deviceDispenseExternalProviderName"
                                    class="input peer"
                                    maxlength="255"
                                    placeholder=" "
                                    :required="!!modalDeviceDispense.externalProviderEdrpou"
                                />

                                <label for="deviceDispenseExternalProviderName" class="label">
                                    {{ __('device-dispenses.provider_legal_entity_name') }}
                                </label>
                            </div>

                            <div class="form-group group">
                                <input
                                    x-model.trim="modalDeviceDispense.externalProviderEdrpou"
                                    x-mask="99999999"
                                    type="text"
                                    id="deviceDispenseExternalProviderEdrpou"
                                    class="input peer"
                                    inputmode="numeric"
                                    pattern="[0-9]{8}"
                                    maxlength="8"
                                    placeholder=" "
                                    :required="!!modalDeviceDispense.externalProviderName"
                                />

                                <label for="deviceDispenseExternalProviderEdrpou" class="label">
                                    {{ __('device-dispenses.provider_legal_entity_edrpou') }}
                                </label>
                            </div>
                        </div>
                        --}}
                    </fieldset>
                </div>
            </fieldset>

            <div class="mt-8 flex w-full justify-start space-x-4">
                <button
                    type="button"
                    @click="openDeviceDispenseDrawer = false"
                    class="button-minor"
                >
                    {{ ($isReadonly ?? false) ? __('forms.close') : __('forms.cancel') }}
                </button>

                @unless ($isReadonly ?? false)
                    <button
                        type="button"
                        x-check-required-choices
                        @click="saveDeviceDispense()"
                        class="button-primary"
                        :disabled="!canSaveDeviceDispense()"
                    >
                        {{ __('forms.add') }}
                    </button>
                @endunless
            </div>
        </form>
    </x-dialog-drawer>
</div>

<script data-navigate-once>
    window.DeviceDispenseDetail ??= class DeviceDispenseDetail {
        constructor(obj = null) {
            this.key = crypto.randomUUID();
            this.quantity = 1;
            this.quantityCode = 'piece';
            this.deviceSelectionType = '';
            this.deviceCode = '';
            this.deviceCodeSystem = '';
            this.deviceDefinitionId = '';

            if (obj) {
                Object.assign(this, JSON.parse(JSON.stringify(obj)));
            }
        }
    };

    window.DeviceDispense ??= class DeviceDispense {
        constructor(obj = null) {
            this.uuid = crypto.randomUUID();
            this.primarySource = true;
            this.reportOriginCode = '';
            this.externalProviderName = '';
            this.externalProviderEdrpou = '';
            this.basedOnId = '';
            this.partOfId = '';
            this.performerId = '';
            this.locationId = '';
            this.whenHandedOverDate = '';
            this.whenHandedOverTime = '';
            this.remainingQuantity = null;
            this.requestQuantityCode = null;
            this.details = [new DeviceDispenseDetail()];
            this.note = '';
            this.supportingInfo = [];
            this.status = 'completed';
            this.originEpisodeId = '';
            this.contextEpisodeId = '';
            this.legalEntityName = '';
            this.performerName = '';
            this.createdDate = '';

            if (obj) {
                const {
                    quantity = 1,
                    quantityCode = 'piece',
                    deviceSelectionType = '',
                    deviceCode = '',
                    deviceDefinitionId = '',
                    ...deviceDispense
                } = JSON.parse(JSON.stringify(obj));

                Object.assign(this, deviceDispense);

                const details = Array.isArray(deviceDispense.details)
                    ? deviceDispense.details
                    : [{
                        quantity,
                        quantityCode,
                        deviceSelectionType,
                        deviceCode,
                        deviceDefinitionId
                    }];

                this.details = details.map(
                    (detail) => new DeviceDispenseDetail(detail)
                );

                if (this.basedOnId && !this.requestQuantityCode) {
                    this.requestQuantityCode = this.details[0]?.quantityCode || null;
                }
            }
        }
    };
</script>