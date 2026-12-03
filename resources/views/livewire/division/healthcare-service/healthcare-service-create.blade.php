@use('App\Models\HealthcareService')

@section('healthcare-service-actions')
    @can('create', HealthcareService::class)
        <div>
            <fieldset disabled :disabled="!selectionMatchesRoute" class="flex flex-wrap gap-4">
                <button wire:click.prevent="createLocally" type="submit" class="button-primary-outline">
                    {{ __('forms.save') }}
                </button>

                <button wire:click="create" type="submit" class="button-primary">{{ __('forms.save_and_send') }}</button>
            </fieldset>
            <div role="status">
                <template x-if="selected?.length === 0">
                    <p class="text-error">{{ __('healthcare-services.select_division_required') }}</p>
                </template>
            </div>
        </div>
    @endcan
@endsection

<div
    x-data="{
        selected: null,

        get selectionMatchesRoute() {
            return this.selected?.length === 1 && this.selected[0] === @js($form->divisionId);
        }
    }"
>
    @include('livewire.division.healthcare-service.healthcare-service')
</div>
