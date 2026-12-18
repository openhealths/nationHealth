<div>
    <div
        x-data="{
            showSignatureModal: $wire.entangle('showSignatureModal'),
            showRequestPreviewModal: $wire.entangle('showRequestPreviewModal'),
        }"
        x-on:close-signature-modal.window="showSignatureModal = false"
        x-on:open-signature-modal.window="showSignatureModal = true"
        x-on:close-request-preview-modal.window="showRequestPreviewModal = false"
        x-on:open-request-preview-modal.window="showRequestPreviewModal = true"
    >
        <x-header-navigation class="breadcrumb-form shift-content">
            <x-slot name="titleMarker">
                <x-ehealth-marker scope="mixed" />
            </x-slot>
            <x-slot name="title">{{ $pageTitle ?? '' }}</x-slot>
        </x-header-navigation>

        <section
            class="section-form shift-content"
            x-data="{
                employeeType: $wire.entangle('form.employeeType'),
                isMedicalType() {
                    return {{ Js::from(config('ehealth.medical_employees')) }}.includes(this.employeeType);
                }
            }"
        >
            <form wire:submit.prevent="save" class="form space-y-8">
                {{-- 1: Position --}}
                @include('livewire.employee.parts.position')

                {{-- 2: Doctor/Specialist data --}}
                <template x-if="isMedicalType()">
                    <div class="space-y-8" wire:key="doctor-specific-fields">
                        @include('livewire.employee.parts.education')
                        @include('livewire.employee.parts.specialities')
                        @include('livewire.employee.parts.science_degree')
                        @include('livewire.employee.parts.qualifications')
                    </div>
                </template>

                {{-- 3: Party (disabled via PHP logic) --}}
                @include('livewire.employee.parts.party')

                {{-- 4: Documents (disabled via PHP logic) --}}
                @include('livewire.employee.parts.documents')

                {{-- 5: Buttons --}}
                @include('livewire.employee.parts.form-actions')
            </form>
        </section>

        @include('livewire.employee.parts.modals.request-preview-modal')
        <x-signature-modal method="sign" />
    </div>
</div>
