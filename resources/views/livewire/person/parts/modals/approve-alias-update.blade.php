@use('App\Enums\Person\AuthStep')

<div>
    <legend class="legend mb-8 text-2xl font-bold">{{ __('patients.update_method_alias') }}</legend>

    @include('livewire.person.parts.modals.request-confirmation')

    <div class="mt-8 flex gap-3">
        <button type="button" @click="localStep = {{ AuthStep::CHANGE_ALIAS }}" class="button-minor">
            {{ __('forms.back') }}
        </button>

        <button type="button" wire:click="approveUpdatingAlias" class="button-primary">{{ __('forms.update') }}</button>
    </div>
</div>
