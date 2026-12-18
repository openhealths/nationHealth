@use('App\Models\LegalEntity')

@php
    $title ??= $healthcareServiceId ? __('healthcare-services.edit_draft') : __('healthcare-services.add');
@endphp

<section class="section-form">
    <x-header-navigation
        class="breadcrumb-form"
        :title="$title"
        :breadcrumbs="[
            ['label' => __('forms.home'), 'url' => route('dashboard', [legalEntity()])],
            ['label' => __('forms.services'), 'url' => route('healthcare-services.index', [legalEntity()])],
            ['label' => $title],
        ]"
    >
        <x-slot name="titleMarker">
            <x-ehealth-marker />
        </x-slot>
        @yield('healthcare-service-header-actions')
    </x-header-navigation>

    <div class="form shift-content">
        <fieldset
            class="fieldset"
            data-license-options="{{ json_encode($isDisabled ? [] : $this->licenseOptions) }}"
            x-data="{
                isDisabled: $wire.entangle('isDisabled'),
                categoryCode: $wire.entangle('form.categoryCode'),
                specialityType: $wire.entangle('form.specialityType'),
                providingCondition: $wire.entangle('form.providingCondition'),
                typeCode: $wire.entangle('form.typeCode'),
                licenseId: $wire.entangle('form.licenseId'),
                requiredCategories: @js($this->categoryRequiredFields),
                licenseOptions: {},

                isRequired(field) {
                    return this.requiredCategories[field].includes(this.categoryCode);
                },

                init() {
                    if (this.isDisabled) return;

                    this.licenseOptions = JSON.parse(this.$root.dataset.licenseOptions);

                    this.$watch('categoryCode', () => {
                        if (! this.isRequired('speciality')) {
                            this.specialityType = '';
                        }

                        if (! this.isRequired('providingCondition')) {
                            this.providingCondition = '';
                        }

                        if (! this.isRequired('type')) {
                            this.typeCode = '';
                        }

                        if (! (this.licenseId in (this.licenseOptions[this.categoryCode] ?? {}))) {
                            this.licenseId = null;
                        }
                    });
                }
            }"
        >
            <legend class="legend">{{ __('forms.main_information') }}</legend>

            @yield('healthcare-service-details')

            @unless ($isDisabled)
                <div class="form-row-2 form-row-aligned">
                    @if ($healthcareServiceId === null)
                        <x-forms.checkbox-dropdown
                            wire:model="form.divisionIds"
                            :options="$this->divisionOptions"
                            option-text="healthcare-services.for_division"
                            :label="__('forms.division_name')"
                            :is-required="true"
                        />
                    @else
                        <div class="form-group group">
                            <select id="divisionName" class="input-select" disabled>
                                <option selected>{{ $divisionName }}</option>
                            </select>
                            <label for="divisionName" class="label"> {{ __('forms.division_name') }} </label>
                            @error('form.divisionIds')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    <x-forms.listbox
                        :options="$dictionaries['HEALTHCARE_SERVICE_CATEGORIES']"
                        bind="form.categoryCode"
                        :label="__('healthcare-services.category')"
                        is-disabled="isDisabled"
                        :is-required="true"
                    />
                </div>

                <div class="form-row-2">
                    <x-forms.combobox
                        :options="$this->specialityTypes"
                        bind="form.specialityType"
                        bindValue="code"
                        bindParam="name"
                        is-required="isRequired('speciality')"
                        :label="__('healthcare-services.speciality_type')"
                        x-show="isRequired('speciality')"
                        x-cloak
                    />

                    <div class="form-group group" x-show="isRequired('providingCondition')" x-cloak>
                        <select
                            wire:model="form.providingCondition"
                            type="text"
                            name="providingCondition"
                            id="providingCondition"
                            class="input-select @error('form.providingCondition') input-error @enderror"
                            x-bind:required="isRequired('providingCondition')"
                            x-bind:disabled="isDisabled"
                        >
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach ($dictionaries['PROVIDING_CONDITION'] as $key => $providingCondition)
                                <option value="{{ $key }}">{{ $providingCondition }}</option>
                            @endforeach
                        </select>

                        <label for="providingCondition" class="label">
                            {{ __('healthcare-services.providing_condition') }}
                        </label>

                        @error('form.providingCondition')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                @if (legalEntity()->type->name !== LegalEntity::TYPE_PRIMARY_CARE)
                    <div class="form-row-2 form-row-aligned">
                        <div class="form-group group" x-show="isRequired('type')" x-cloak>
                            <div class="relative">
                                <select
                                    wire:model="form.typeCode"
                                    type="text"
                                    name="type"
                                    id="type"
                                    class="input-select @error('form.typeCode') input-error @enderror"
                                    x-bind:disabled="isDisabled"
                                >
                                    <option value="" selected>{{ __('forms.select') }}</option>
                                    @foreach ($dictionaries['HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES'] as $key => $pharmacyDrugsType)
                                        <option value="{{ $key }}">{{ $pharmacyDrugsType }}</option>
                                    @endforeach
                                </select>

                                <label for="type" class="label">{{ __('healthcare-services.type') }}</label>
                            </div>

                            @error('form.typeCode')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <x-forms.listbox
                            options-expression="licenseOptions[categoryCode] ?? {}"
                            bind="form.licenseId"
                            :label="__('healthcare-services.license')"
                            is-disabled="isDisabled || !isRequired('license')"
                            :is-required="true"
                            x-show="isRequired('license')"
                            x-cloak
                        />
                    </div>
                @endif
            @endunless

            <div class="form-row-2 mb-0!">
                <div class="min-w-0 md:col-span-2">
                    <label for="comment" class="label-modal"> {{ __('forms.comment') }} </label>
                    <textarea
                        wire:model="form.comment"
                        id="comment"
                        name="comment"
                        rows="{{ $isDisabled ? 1 : 5 }}"
                        @readonly($isDisabled)
                        placeholder="{{ $isDisabled ? '-' : __('forms.write_comment_here') }}"
                        @class([
                            'default-input min-h-10 resize-none read-only:text-gray-600 dark:read-only:text-gray-300',
                            'field-sizing-content' => $isDisabled,
                        ])
                    >{{ $form->comment ?? '' }}</textarea>
                </div>
            </div>
        </fieldset>

        @include('livewire.division.healthcare-service.parts.working-hours')

        <div class="mt-10 flex justify-start gap-4">
            <a href="{{ url()->previous() }}" type="button" class="button-minor self-start"> {{ __('forms.back') }} </a>

            @yield('healthcare-service-actions')
        </div>
    </div>

    <livewire:components.x-message :key="now()->timestamp" />
</section>
