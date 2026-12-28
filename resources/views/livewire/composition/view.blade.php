<x-layouts.patient
    :showLegacyMessages="false"
    :personId="$personId"
    :prepersonId="$prepersonId"
    :patientFullName="$patientFullName"
    :hideNavigation="true"
    :title="$record->type?->label() ?? __('compositions.medical_conclusion')"
>
    <x-slot name="headerActions">
        @can('viewAny', \App\Models\MedicalEvents\Sql\Composition::class)
            <a
                class="button-minor"
                href="{{ route(($prepersonId ? 'prepersons' : 'persons') . '.compositions', [legalEntity(), $prepersonId ?? $personId]) }}"
            >
                {{ __('compositions.search_title') }}
            </a>
        @endcan
    </x-slot>
    <livewire:components.x-message :consume-messages="true" />
    <div class="breadcrumb-form shift-content p-4">
        <section class="fieldset-card mt-6 max-w-screen-xl p-6 sm:p-8">
            @include('livewire.composition.parts.summary')
            @if ($compositionLinkId)
                @include('livewire.composition.parts.submission')
            @endif
            @can('update', [$record, $this->patient()])
                <div class="mt-6">
                    <a
                        class="button-primary"
                        href="{{ route(($prepersonId ? 'prepersons' : 'persons') . '.compositions.edit', [legalEntity(), $prepersonId ?? $personId, $record]) }}"
                    >
                        {{ __('compositions.actions.edit_draft') }}
                    </a>
                </div>
            @endcan
        </section>
    </div>
</x-layouts.patient>
