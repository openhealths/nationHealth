@use('App\Enums\Person\AuthStep')

<div>
    <legend class="legend mb-8 text-2xl font-bold">{{ __('patients.deactivate_method') }}</legend>

    @include('livewire.person.parts.modals.request-confirmation')

    <div class="mt-8 flex gap-3">
        <button type="button" @click="localStep = {{ AuthStep::INITIAL }}" class="button-minor">
            {{ __('forms.back') }}
        </button>

        <button type="button" wire:click="approveDeactivatingAuthMethod" class="button-primary">
            {{ __('forms.confirm') }}
        </button>
    </div>
</div>
