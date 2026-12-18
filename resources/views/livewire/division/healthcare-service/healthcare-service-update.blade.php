@use('App\Models\HealthcareService')

<section class="section-form">
    <x-header-navigation
        class="breadcrumb-form"
        title="{{ __('forms.medical_service') }}"
        :breadcrumbs="[
            ['label' => __('forms.home'), 'url' => route('dashboard', [legalEntity()])],
            ['label' => __('forms.services'), 'url' => route('healthcare-services.index', [legalEntity()])],
            ['label' => __('forms.medical_service')],
        ]"
    >
        <x-slot name="titleMarker">
            <x-ehealth-marker />
        </x-slot>
    </x-header-navigation>

    <div class="form shift-content">
        <fieldset class="fieldset">
            <div class="form-row-2">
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

            @include('livewire.division.healthcare-service.parts.working-hours')
        </fieldset>

        <div class="mt-10 flex justify-start gap-4">
            <a href="{{ url()->previous() }}" type="button" class="button-minor"> {{ __('forms.back') }} </a>

            @can('update', $this->healthcareService)
                <button wire:click.prevent="update" type="submit" class="button-primary">
                    {{ __('forms.update') }}
                </button>
            @endcan
        </div>
    </div>

    <livewire:components.x-message :key="now()->timestamp" />
</section>
