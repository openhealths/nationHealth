@use('App\Enums\Person\AuthStep')

<div>
    <legend class="legend mb-8 text-2xl font-bold">{{ __('patients.add_auth_method_third_person') }}</legend>

    @include('livewire.person.parts.modals.request-confirmation')

    <div class="mt-8 flex gap-3">
        <button type="button" @click="localStep = {{ AuthStep::ADD_ALIAS_FOR_THIRD_PERSON }}" class="button-minor">
            {{ __('forms.back') }}
        </button>

        <button type="button" @click="localStep = {{ AuthStep::INITIAL }}" class="button-outline-primary">
            {{ __('patients.to_authentication_methods') }}
        </button>

        <button type="button" wire:click="approveAddingNewMethod" class="button-primary">
            {{ __('forms.confirm') }}
        </button>
    </div>
</div>
