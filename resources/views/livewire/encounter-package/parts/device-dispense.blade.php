<div
    class="p-4 sm:p-8"
    id="device-dispenses-section"
    x-data="{
        deviceDispenses: $wire.entangle('deviceDispenseForm.deviceDispenses'),
        procedures: $wire.entangle('procedureForm.procedures'),
        // Entangle so Alpine sees eHealth-loaded requests after mount / refresh.
        deviceRequests: $wire.entangle('deviceRequests'),
        deviceTypesDictionary: $wire.dictionaries['device_definition_classification_type'],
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
            // eHealth Encounter Package rejects based_on pointing at a Device Request with a medical program.
            return (this.deviceRequests || []).filter(
                (deviceRequest) =>
                    String(deviceRequest.status).toLowerCase() === 'active' &&
                    deviceRequest.intent === 'order' &&
                    ! deviceRequest.programId
            );
        },

        programDeviceRequests() {
            return (this.deviceRequests || []).filter(
                (deviceRequest) =>
                    String(deviceRequest.status).toLowerCase() === 'active' &&
                    deviceRequest.intent === 'order' &&
                    !!deviceRequest.programId
            );
        },

        selectedDeviceRequest() {
            return (this.deviceRequests || []).find(
                (deviceRequest) => deviceRequest.uuid === this.modalDeviceDispense.basedOnId
            ) || null;
        },

        async syncDeviceRequest() {
            const deviceRequest = this.selectedDeviceRequest();

            this.deviceRequestDetailsLoadId = null;
            this.modalDeviceDispense.remainingQuantity = null;
            this.modalDeviceDispense.requestQuantityCode = null;

            this.modalDeviceDispense.details.forEach((detail) => {
                detail.deviceSelectionType = '';
                detail.deviceCode = '';
                detail.deviceDefinitionId = '';
                detail.quantityCode = 'piece';
            });

            if (! deviceRequest) {
                return;
            }

            const cachedRemainingQuantity = deviceRequest.remainingQuantity ?? null;
            const modalDeviceDispense = this.modalDeviceDispense;
            const loadId = crypto.randomUUID();

            this.deviceRequestDetailsLoadId = loadId;
            this.modalDeviceDispense.remainingQuantity = cachedRemainingQuantity;

            this.modalDeviceDispense.details.forEach((detail) => {
                this.applyDeviceRequest(detail, deviceRequest);
            });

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

                const remainingQuantity =
                    details?.remainingQuantity ??
                    currentDeviceRequest?.remainingQuantity ??
                    cachedRemainingQuantity;

                if (currentDeviceRequest) {
                    currentDeviceRequest.remainingQuantity = remainingQuantity;
                }

                this.modalDeviceDispense.remainingQuantity = remainingQuantity;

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

        onDeviceSelectionTypeChange(detail) {
            const deviceRequest = this.selectedDeviceRequest();

            detail.deviceCode = '';
            detail.deviceDefinitionId = '';

            if (! deviceRequest) {
                return;
            }

            if (deviceRequest.deviceSelectionType === 'model') {
                detail.deviceSelectionType = 'model';
                detail.deviceDefinitionId = deviceRequest.deviceId;

                return;
            }

            if (detail.deviceSelectionType === 'type') {
                detail.deviceCode = deviceRequest.deviceId;
            }
        },

        deviceTypeOptions() {
            const deviceRequest = this.selectedDeviceRequest();
            const options = Object.entries(this.deviceTypesDictionary || {});

            if (! deviceRequest) {
                return options.map(([value, label]) => ({ value, label }));
            }

            if (deviceRequest.deviceSelectionType === 'model') {
                return [];
            }

            return options
                .filter(([value]) => value === deviceRequest.deviceId)
                .map(([value, label]) => ({ value, label }));
        },

        deviceDefinitionOptions() {
            const deviceRequest = this.selectedDeviceRequest();

            if (! deviceRequest) {
                return this.deviceDefinitions || [];
            }

            if (deviceRequest.deviceSelectionType === 'model') {
                return (this.deviceDefinitions || []).filter(
                    (deviceDefinition) => deviceDefinition.id === deviceRequest.deviceId
                );
            }

            return (this.deviceDefinitions || []).filter(
                (deviceDefinition) => (deviceDefinition.typeCodes || []).includes(deviceRequest.deviceId)
            );
        },

        packagingCount(detail) {
            if (detail.deviceSelectionType !== 'model') {
                return 1;
            }

            const deviceDefinition = this.deviceDefinitions.find(
                (deviceDefinition) => deviceDefinition.id === detail.deviceDefinitionId
            );

            const count = Number(deviceDefinition?.packagingCount);

            return Number.isInteger(count) && count > 0 ? count : 1;
        },

        carePlanId(id) {
            const deviceRequest = (this.deviceRequests || []).find((request) => request.uuid === id);

            return deviceRequest?.carePlanUuid || deviceRequest?.carePlanId || '-';
        },

        employeeName(id) {
            return this.employee.uuid === id ? this.employee.name : '-';
        },

        procedureLabel(procedure) {
            const service = Object.values($store['custom/services'] ?? {}).find((service) => service.id === procedure.codeValue);

            return service ? `${service.code} / ${service.name}` : procedure.codeValue || procedure.uuid || '-';
        },

        deviceName(detail) {
            if (detail.deviceSelectionType === 'model') {
                return this.deviceDefinitions.find(
                    (deviceDefinition) => deviceDefinition.id === detail.deviceDefinitionId
                )?.name || '-';
            }

            return this.deviceTypesDictionary[detail.deviceCode] || '-';
        },

        deviceSelectionTypeName(detail) {
            return detail.deviceSelectionType === 'model' ? '{{ __('device-dispenses.model') }}' : '{{ __('device-dispenses.type') }}';
        },

        deviceRequestOptionLabel(deviceRequest) {
            return [deviceRequest.requestNumber, deviceRequest.itemName].filter(Boolean).join(' — ');
        },

        supportingInfoName(supporting) {
            const dictName =
                $wire.dictionaries['eHealth/LOINC/observation_codes']?.[supporting.code] ||
                $wire.dictionaries['eHealth/ICF/classifiers']?.[supporting.code] ||
                $wire.dictionaries['eHealth/ICPC2/condition_codes']?.[supporting.code];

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

        editDeviceDispense(index) {
            this.deviceRequestDetailsLoadId = null;
            this.item = index;
            this.modalDeviceDispense = new DeviceDispense(this.deviceDispenses[index]);
            this.newDeviceDispense = false;
            this.openDeviceDispenseDrawer = true;
        },

        saveDeviceDispense() {
            if (! this.canSaveDeviceDispense()) {
                return;
            }

            const deviceDispense = JSON.parse(JSON.stringify(this.modalDeviceDispense));

            if (this.newDeviceDispense) {
                this.deviceDispenses.push(deviceDispense);
            } else {
                this.deviceDispenses.splice(this.item, 1, deviceDispense);
            }

            this.openDeviceDispenseDrawer = false;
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

            const otherQuantity = this.deviceDispenses
                .filter((dispense, index) =>
                    (this.newDeviceDispense || index !== this.item) &&
                    dispense.basedOnId === deviceDispense.basedOnId
                )
                .flatMap((dispense) => dispense.details || [])
                .reduce(
                    (quantity, detail) => quantity + Number(detail.quantity || 0),
                    0
                );

            const remainingQuantity =
                deviceRequest?.remainingQuantity ?? deviceDispense.remainingQuantity;

            return deviceDispense.performerId &&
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
                deviceDispense.details.length > 0 &&
                (
                    ! deviceDispense.basedOnId ||
                    (
                        deviceRequest?.quantityDetailsLoaded === true &&
                        deviceRequest?.hasQuantityLimit === false
                    ) ||
                    (
                        remainingQuantity !== null &&
                        totalQuantity + otherQuantity <= Number(remainingQuantity)
                    )
                ) &&
                deviceDispense.details.every((detail) =>
                    Number.isInteger(Number(detail.quantity)) &&
                    Number(detail.quantity) > 0 &&
                    Number(detail.quantity) % this.packagingCount(detail) === 0 &&
                    (
                        (detail.deviceSelectionType === 'type' && detail.deviceCode) ||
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
                        <label :for="`deviceDispenseRecord${index}`" class="sr-only">{{ __('forms.select') }}</label>
                        <input
                            type="checkbox"
                            :id="`deviceDispenseRecord${index}`"
                            class="default-checkbox h-5 w-5"
                            disabled
                        />
                    </div>

                    <div class="record-inner-column flex-1">
                        <div class="record-inner-label">{{ __('device-dispenses.product') }}</div>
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
                                    if (! this.openDropdown) return;
                                    this.openDropdown = false;
                                    focusAfter && focusAfter.focus();
                                },
                            }"
                            @keydown.escape.prevent.stop="close($refs.button)"
                            @focusin.window="$refs.panel && ! $refs.panel.contains($event.target) && close()"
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
                                    <span class="sr-only">{{ __('forms.view') }}</span>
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
                                <div class="record-inner-label">{{ __('device-dispenses.date_and_time') }}</div>
                                <div
                                    class="record-inner-subvalue"
                                    x-text="
                                        `${deviceDispense.whenHandedOverDate || '-'} ${deviceDispense.whenHandedOverTime || ''}`
                                    "
                                ></div>
                            </div>
                            <div>
                                <div class="record-inner-label">{{ __('device-dispenses.procedure_id') }}</div>
                                <div
                                    class="record-inner-subvalue break-all"
                                    x-text="deviceDispense.partOfId || '-'"
                                ></div>
                            </div>
                            <div>
                                <div class="record-inner-label">{{ __('device-dispenses.care_plan_id') }}</div>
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
                                <div class="record-inner-label">{{ __('device-dispenses.legal_entity') }}</div>
                                <div
                                    class="record-inner-subvalue"
                                    x-text="deviceDispense.legalEntityName || legalEntityName"
                                ></div>
                            </div>
                            <div>
                                <div class="record-inner-label">{{ __('device-dispenses.employee') }}</div>
                                <div
                                    class="record-inner-subvalue"
                                    x-text="deviceDispense.performerName || employeeName(deviceDispense.performerId)"
                                ></div>
                            </div>
                            <div>
                                <div class="record-inner-label">{{ __('device-dispenses.created_at') }}</div>
                                <div
                                    class="record-inner-subvalue"
                                    x-text="deviceDispense.createdDate || $wire.form.encounter.periodDate || '-'"
                                ></div>
                            </div>
                            <div>
                                <div class="record-inner-label">{{ __('forms.status.label') }}</div>
                                <div
                                    class="record-inner-subvalue"
                                    x-text="statusName(deviceDispense.status)"
                                ></div>
                            </div>

                            <template x-for="(detail, detailIndex) in deviceDispense.details" :key="detailIndex">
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

                                <template x-if="! deviceDispense.supportingInfo?.length">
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
        <button type="button" @click.prevent="createDeviceDispense()" class="item-add my-5">
            {{ __('device-dispenses.dispense') }}
        </button>
    @endunless

    <x-dialog-drawer x-model="openDeviceDispenseDrawer" maxWidth="4/5" wire:ignore>
        <x-slot name="title">{{ __('device-dispenses.new') }}</x-slot>

        <form>
            <fieldset @disabled($isReadonly ?? false) @class(['pointer-event-none' => $isReadonly ?? false])>
                <fieldset class="fieldset">
                    <legend class="legend">
                        {{ __('device-dispenses.general_information') }}
                    </legend>

                    <div class="form-row-2">
                        <div class="form-group group">
                            <div
                                x-listbox
                                x-data="{
                                    optionsMounted: false,
                                    get choices() { return (Object.fromEntries((activeDeviceRequests() ?? []).map(deviceRequest => [deviceRequest.uuid, deviceRequestOptionLabel(deviceRequest)]))) ?? {}; },

                                    get choice() {
                                        return modalDeviceDispense.basedOnId;
                                    },

                                    set choice(value) {
                                        if (value === modalDeviceDispense.basedOnId) return;
                                        modalDeviceDispense.basedOnId = value;
                                        $nextTick(() => {
                                            syncDeviceRequest()
                                        });
                                    }
                                }"
                                x-model="choice"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'deviceDispenseBasedOn'"
                                    :aria-labelledby="null"
                                    class="input-select peer has-clear"
                                    x-text="choices[modalDeviceDispense.basedOnId] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalDeviceDispense.basedOnId != null && modalDeviceDispense.basedOnId !== ''"
                                    @click="choice = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'deviceDispenseBasedOn'" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                            <label for="deviceDispenseBasedOn" class="label">
                                {{ __('device-dispenses.prescription_erequest') }}
                            </label>
                            <p class="mt-1 text-sm text-gray-500">{{ __('device-dispenses.based_on_optional_hint') }}</p>
                            <p
                                x-show="
                                    ! loadingDeviceRequests &&
                                    activeDeviceRequests().length === 0 &&
                                    programDeviceRequests().length === 0
                                "
                                x-cloak
                                class="mt-1 text-sm text-gray-500"
                            >
                                {{ __('device-dispenses.no_active_device_requests') }}
                            </p>
                            <p
                                x-show="
                                    ! loadingDeviceRequests &&
                                    activeDeviceRequests().length === 0 &&
                                    programDeviceRequests().length > 0
                                "
                                x-cloak
                                class="mt-1 text-sm text-amber-600 dark:text-amber-400"
                            >
                                {{ __('device-dispenses.no_device_requests_without_program') }}
                            </p>
                        </div>

                        <div class="form-group group">
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, get choices() { return (Object.fromEntries((procedures ?? []).map(procedure => [procedure.uuid, procedureLabel(procedure)]))) ?? {}; } }"
                                x-model="modalDeviceDispense.partOfId"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'deviceDispenseProcedure'"
                                    :aria-labelledby="null"
                                    class="input-select peer has-clear"
                                    x-text="choices[modalDeviceDispense.partOfId] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalDeviceDispense.partOfId != null && modalDeviceDispense.partOfId !== ''"
                                    @click="modalDeviceDispense.partOfId = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'deviceDispenseProcedure'" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                            <label for="deviceDispenseProcedure" class="label">{{ __('procedures.link') }}</label>
                            <p class="mt-1 text-sm text-gray-500">{{ __('device-dispenses.procedure_optional_hint') }}</p>
                        </div>
                    </div>

                    <div class="form-row-2 mt-6">
                        <div class="form-group group">
                            <input
                                type="text"
                                id="deviceDispensePerformer"
                                class="input-select peer cursor-not-allowed! text-gray-500! dark:text-gray-400!"
                                :value="modalDeviceDispense.performerName || employeeName(modalDeviceDispense.performerId)"
                                disabled
                            />
                            <label for="deviceDispensePerformer" class="label">
                                {{ __('device-dispenses.employee') }}
                            </label>
                        </div>

                        <div class="form-group group">
                            <div
                                x-listbox
                                x-data="{ optionsMounted: false, choices: @js(array_column($divisions, 'name', 'uuid')) }"
                                x-model="modalDeviceDispense.locationId"
                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                class="encounter-listbox"
                                :class="{ 'z-50': $listbox.isOpen }"
                            >
                                <button
                                    x-listbox:button
                                    type="button"
                                    :id="'deviceDispenseLocation'"
                                    :aria-labelledby="null"
                                    class="input-select peer has-clear"
                                    x-text="choices[modalDeviceDispense.locationId] ?? @js(__('forms.select'))"
                                ></button>
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="modalDeviceDispense.locationId != null && modalDeviceDispense.locationId !== ''"
                                    @click="modalDeviceDispense.locationId = ''; $el.previousElementSibling.focus()"
                                    aria-label="{{ __('forms.clear_selection') }}"
                                    class="dropdown-clear"
                                >
                                    @icon('close', 'size-4')
                                </button>
                                <ul x-listbox:options x-cloak :aria-labelledby="'deviceDispenseLocation'" x-required-choice="true" class="dropdown-panel">
                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                        {{ __('forms.select') }}
                                    </li>
                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                    </template>
                                </ul>
                            </div>
                            <label for="deviceDispenseLocation" class="label">
                                {{ __('device-dispenses.division') }} *
                            </label>
                        </div>
                    </div>

                    <div class="form-row-2 mt-6">
                        <div class="form-group group relative flex justify-between">
                            <div class="flex-1">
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
                    </div>
                </fieldset>

                <div class="mb-4 mt-6 flex gap-20 md:mb-5">
                    <h2 class="default-p font-bold">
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
                    class="form-row-2 mt-6"
                    x-show="modalDeviceDispense.primarySource === false"
                    x-cloak
                >
                    <div class="form-group group">
                        <div
                            x-listbox
                            x-data="{ optionsMounted: false, choices: @js($this->dictionaries['eHealth/report_origins']) }"
                            x-model="modalDeviceDispense.reportOriginCode"
                            x-effect="if ($listbox.isOpen) optionsMounted = true"
                            class="encounter-listbox"
                            :class="{ 'z-50': $listbox.isOpen }"
                        >
                            <button
                                x-listbox:button
                                type="button"
                                :id="'deviceDispenseReportOrigin'"
                                :aria-labelledby="null"
                                class="input-select peer has-clear"
                                x-text="choices[modalDeviceDispense.reportOriginCode] ?? @js(__('forms.select'))"
                            ></button>
                            <button
                                type="button"
                                x-cloak
                                x-show="modalDeviceDispense.reportOriginCode != null && modalDeviceDispense.reportOriginCode !== ''"
                                @click="modalDeviceDispense.reportOriginCode = ''; $el.previousElementSibling.focus()"
                                aria-label="{{ __('forms.clear_selection') }}"
                                class="dropdown-clear"
                            >
                                @icon('close', 'size-4')
                            </button>
                            <ul x-listbox:options x-cloak :aria-labelledby="'deviceDispenseReportOrigin'" x-required-choice="modalDeviceDispense.primarySource === false" class="dropdown-panel">
                                <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                    {{ __('forms.select') }}
                                </li>
                                <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                    <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                </template>
                            </ul>
                        </div>

                        <label for="deviceDispenseReportOrigin" class="label">
                            {{ __('device-dispenses.report_origin') }} *
                        </label>
                    </div>
                </div>

                <fieldset class="fieldset mt-6">
                    <legend class="legend">
                        {{ __('device-dispenses.external_provider') }}
                    </legend>

                    <div class="form-row-2">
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
                </fieldset>

                <fieldset class="fieldset mt-6">
                    <legend class="legend">
                        {{ __('device-dispenses.dispense_details') }}
                    </legend>

                    <template
                        x-for="(detail, detailIndex) in modalDeviceDispense.details"
                        :key="detail.key"
                    >
                        <div class="mb-6 space-y-4">
                            <div class="form-row-2">
                                <div class="form-group group">
                                    <div
                                        x-listbox
                                        x-data="{
                                            choices: @js(['type' => __('device-dispenses.type'), 'model' => __('device-dispenses.model')]),

                                            get choice() {
                                                return detail.deviceSelectionType;
                                            },

                                            set choice(value) {
                                                if (value === detail.deviceSelectionType) return;
                                                detail.deviceSelectionType = value;
                                                $nextTick(() => {
                                                    onDeviceSelectionTypeChange(detail)
                                                });
                                            }
                                        }"
                                        x-model="choice"
                                        class="encounter-listbox"
                                        :class="{ 'z-50': $listbox.isOpen }"
                                    >
                                        <button
                                            x-listbox:button
                                            type="button"
                                            :id="`deviceDispenseSelectionType${detailIndex}`"
                                            :aria-labelledby="null"
                                            class="input-select peer has-clear"
                                            x-text="choices[detail.deviceSelectionType] ?? @js(__('forms.select'))"
                                        ></button>
                                        <button
                                            type="button"
                                            x-cloak
                                            x-show="detail.deviceSelectionType != null && detail.deviceSelectionType !== ''"
                                            @click="choice = ''; $el.previousElementSibling.focus()"
                                            aria-label="{{ __('forms.clear_selection') }}"
                                            class="dropdown-clear"
                                        >
                                            @icon('close', 'size-4')
                                        </button>
                                        <ul x-listbox:options x-cloak :aria-labelledby="`deviceDispenseSelectionType${detailIndex}`" x-required-choice="true" class="dropdown-panel">
                                            <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                                {{ __('forms.select') }}
                                            </li>
                                            <template x-for="[key, text] in Object.entries(choices)" :key="key">
                                                <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                            </template>
                                        </ul>
                                    </div>

                                    <label
                                        :for="`deviceDispenseSelectionType${detailIndex}`"
                                        class="label"
                                    >
                                        {{ __('device-dispenses.specify_type_or_model') }}
                                    </label>
                                </div>

                                <div>
                                    <template x-if="detail.deviceSelectionType === 'type'">
                                        <div class="form-group group">
                                            <div
                                                x-listbox
                                                x-data="{ optionsMounted: false, get choices() { return (Object.fromEntries((deviceTypeOptions() ?? []).map(option => [option.value, option.label]))) ?? {}; } }"
                                                x-model="detail.deviceCode"
                                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                                class="encounter-listbox"
                                                :class="{ 'z-50': $listbox.isOpen }"
                                            >
                                                <button
                                                    x-listbox:button
                                                    type="button"
                                                    :id="`deviceDispenseDeviceType${detailIndex}`"
                                                    :aria-labelledby="null"
                                                    class="input-select peer has-clear"
                                                    x-text="choices[detail.deviceCode] ?? @js(__('forms.select'))"
                                                ></button>
                                                <button
                                                    type="button"
                                                    x-cloak
                                                    x-show="detail.deviceCode != null && detail.deviceCode !== ''"
                                                    @click="detail.deviceCode = ''; $el.previousElementSibling.focus()"
                                                    aria-label="{{ __('forms.clear_selection') }}"
                                                    class="dropdown-clear"
                                                >
                                                    @icon('close', 'size-4')
                                                </button>
                                                <ul x-listbox:options x-cloak :aria-labelledby="`deviceDispenseDeviceType${detailIndex}`" x-required-choice="true" class="dropdown-panel">
                                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                                        {{ __('forms.select') }}
                                                    </li>
                                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                                    </template>
                                                </ul>
                                            </div>

                                            <label
                                                :for="`deviceDispenseDeviceType${detailIndex}`"
                                                class="label"
                                            >
                                                {{ __('device-dispenses.device_type') }}
                                            </label>
                                        </div>
                                    </template>

                                    <template x-if="detail.deviceSelectionType === 'model'">
                                        <div class="form-group group">
                                            <div
                                                x-listbox
                                                x-data="{ optionsMounted: false, get choices() { return (Object.fromEntries((deviceDefinitionOptions() ?? []).map(deviceDefinition => [deviceDefinition.id, deviceDefinition.name]))) ?? {}; } }"
                                                x-model="detail.deviceDefinitionId"
                                                x-effect="if ($listbox.isOpen) optionsMounted = true"
                                                class="encounter-listbox"
                                                :class="{ 'z-50': $listbox.isOpen }"
                                            >
                                                <button
                                                    x-listbox:button
                                                    type="button"
                                                    :id="`deviceDispenseDeviceModel${detailIndex}`"
                                                    :aria-labelledby="null"
                                                    class="input-select peer has-clear"
                                                    x-text="choices[detail.deviceDefinitionId] ?? @js(__('forms.select'))"
                                                ></button>
                                                <button
                                                    type="button"
                                                    x-cloak
                                                    x-show="detail.deviceDefinitionId != null && detail.deviceDefinitionId !== ''"
                                                    @click="detail.deviceDefinitionId = ''; $el.previousElementSibling.focus()"
                                                    aria-label="{{ __('forms.clear_selection') }}"
                                                    class="dropdown-clear"
                                                >
                                                    @icon('close', 'size-4')
                                                </button>
                                                <ul x-listbox:options x-cloak :aria-labelledby="`deviceDispenseDeviceModel${detailIndex}`" x-required-choice="true" class="dropdown-panel">
                                                    <li x-listbox:option :value="''" :class="{ active: $listboxOption.isActive }">
                                                        {{ __('forms.select') }}
                                                    </li>
                                                    <template x-for="[key, text] in (optionsMounted ? Object.entries(choices) : [])" :key="key">
                                                        <li x-listbox:option :value="key" :class="{ active: $listboxOption.isActive }" x-text="text"></li>
                                                    </template>
                                                </ul>
                                            </div>

                                            <label
                                                :for="`deviceDispenseDeviceModel${detailIndex}`"
                                                class="label"
                                            >
                                                {{ __('device-dispenses.device_model') }}
                                            </label>
                                        </div>
                                    </template>

                                    <div
                                        class="form-group group"
                                        x-show="! detail.deviceSelectionType"
                                        x-cloak
                                    >
                                        <span
                                            :id="`deviceDispenseDevicePlaceholder${detailIndex}`"
                                            class="input-select peer block cursor-default"
                                        >
                                            {{ __('device-dispenses.select_device_type_or_model_first') }}
                                        </span>

                                        <label
                                            :for="`deviceDispenseDevicePlaceholder${detailIndex}`"
                                            class="label"
                                        >
                                            {{ __('device-dispenses.device_type') }}
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="form-row-2">
                                <div class="form-group group relative">
                                    <input
                                        x-model.number="detail.quantity"
                                        type="number"
                                        :min="packagingCount(detail)"
                                        :step="packagingCount(detail)"
                                        :max="modalDeviceDispense.remainingQuantity"
                                        :id="`deviceDispenseQuantity${detailIndex}`"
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

                                    <button
                                        type="button"
                                        @click="detail.quantity = null"
                                        class="absolute top-1/2 right-2.5 -translate-y-1/2 text-gray-400"
                                        tabindex="-1"
                                    >
                                        @icon('close', 'h-4 w-4')
                                    </button>
                                </div>
                            </div>

                            <p
                                x-show="packagingCount(detail) > 1"
                                :class="Number(detail.quantity) % packagingCount(detail) !== 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400'"
                                class="text-sm"
                                x-cloak
                            >
                                {{ __('device-requests.value_labels.packaging_count') }}:
                                <span x-text="packagingCount(detail)"></span>
                            </p>

                            @unless ($isReadonly ?? false)
                                <button
                                    type="button"
                                    class="button-minor"
                                    x-show="modalDeviceDispense.details.length > 1"
                                    @click="modalDeviceDispense.details.splice(detailIndex, 1)"
                                >
                                    {{ __('forms.delete') }}
                                </button>
                            @endunless
                        </div>
                    </template>

                    @unless ($isReadonly ?? false)
                        <button
                            type="button"
                            class="item-add"
                            @click="addDetail()"
                        >
                            {{ __('device-dispenses.add_detail') }}
                        </button>
                    @endunless
                </fieldset>

                <div class="form-row-1 mt-6">
                    <div>
                        <div class="mt-6">
                            @include('livewire.encounter-package.device-dispense-parts.supporting-info')
                        </div>
                        <label for="deviceDispenseNote" class="label-modal mb-2 block">
                            {{ __('device-dispenses.note') }}
                        </label>
                        <div>
                            <textarea
                                x-model="modalDeviceDispense.note"
                                id="deviceDispenseNote"
                                class="textarea"
                                rows="4"
                                maxlength="3000"
                                placeholder="{{ __('forms.text_for_input') }}"
                            ></textarea>
                        </div>
                    </div>
                </div>

                <div class="mt-8 flex w-full justify-start space-x-4">
                    <button type="button" @click="openDeviceDispenseDrawer = false" class="button-minor">
                        {{ __('forms.cancel') }}
                    </button>
                    @unless ($isReadonly ?? false)
                        <button
                            type="button"
                            x-check-required-choices
                            @click="saveDeviceDispense()"
                            class="button-primary"
                            :disabled="! canSaveDeviceDispense()"
                        >
                            {{ __('forms.add') }}
                        </button>
                    @endunless
                </div>
            </fieldset>
        </form>
    </x-dialog-drawer>
</div>

<script data-navigate-once>
    class DeviceDispenseDetail {
        constructor(obj = null) {
            this.key = crypto.randomUUID();
            this.quantity = 1;
            this.quantityCode = 'piece';
            this.deviceSelectionType = '';
            this.deviceCode = '';
            this.deviceDefinitionId = '';

            if (obj) {
                Object.assign(this, JSON.parse(JSON.stringify(obj)));
            }
        }
    }

    class DeviceDispense {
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
    }
</script>
