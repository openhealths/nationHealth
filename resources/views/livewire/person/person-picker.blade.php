@use('App\Enums\Person\Gender')
<div class="space-y-8 text-gray-900 dark:text-white">
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <form wire:submit="searchForPerson" x-data="{ showFilter: true }">
        <h3 class="mb-6 font-semibold">{{ __('patients.patient_search') }}</h3>
        @include('livewire.person.parts.search-filter', ['context' => 'picker'])
        <div class="mt-5 flex flex-wrap gap-3">
            <x-buttons.search />
            <button type="button" wire:click="resetFilters" class="button-primary-outline-red">
                {{ __('forms.reset_all_filters') }}
            </button>
        </div>
    </form>
    @forelse ($results as $patient)
        @php
            $name = collect($patient['names'])->firstWhere('language', $form->language) ?? $patient['names'][0];
            $certificate = collect($patient['documents'] ?? [])->firstWhere('type', 'BIRTH_CERTIFICATE');
        @endphp
        <fieldset class="fieldset-card min-w-0 space-y-5 p-6" wire:key="person-{{ $patient['id'] }}">
            <legend class="legend">
                {{ trim(($name['lastName'] ?? '') . ' ' . $name['firstName'] . ' ' . ($name['secondName'] ?? '')) }}
            </legend>
            <div class="flex flex-wrap gap-6 text-sm">
                @if (!empty($patient['birthDate']))
                    <span>{{ __('forms.birth_date_abbreviated') }} {{ convertToAppDateFormat($patient['birthDate']) }}</span>
                @endif
                <span>{{ data_get($patient, 'phones.0.number') }}</span>
                @if (!empty($patient['gender']))
                    <span>{{ Gender::tryFrom($patient['gender'])?->label() }}</span>
                @endif
            </div>
            <div class="grid items-end gap-4 text-sm sm:grid-cols-2 lg:grid-cols-5">
                <x-forms.readonly-field :label="__('forms.city')" :value="$patient['birthSettlement'] ?? null" />
                <x-forms.readonly-field :label="__('forms.rnokpp')" :value="$patient['taxId'] ?? null" />
                <x-forms.readonly-field
                    :label="__('patients.documents.BIRTH_CERTIFICATE')"
                    :value="$certificate['number'] ?? null"
                />
                <x-forms.readonly-field
                    :label="__('forms.status.label')"
                    :value="__('patients.source.' . $patient['source'])"
                />
                <button
                    type="button"
                    wire:click="select('{{ $patient['id'] }}')"
                    wire:loading.attr="disabled"
                    class="button-primary"
                >
                    {{ __('forms.select') }}
                </button>
            </div>
        </fieldset>
    @empty
        @if ($hasSearched)
            <x-nothing-found :description="__('patients.try_change_search_parameters')" />
        @endif
    @endforelse
    {{ $results->links() }}
</div>
