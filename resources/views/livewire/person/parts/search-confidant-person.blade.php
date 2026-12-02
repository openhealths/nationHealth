@use('Carbon\CarbonImmutable')

<div x-data="{ showFilter: true }">
    <section>
        <div class="text-gray-900 dark:text-white text-xl leading-normal mb-6">
            {{ __('patients.patient_legal_representative') }}
        </div>
        @include('livewire.person.parts.search-filter', ['context' => 'confidantPerson'])

        <div class="py-4">
            <button type="button" wire:click.prevent="searchForPerson" class="flex items-center gap-2 button-primary">
                @icon('search', 'w-4 h-4')
                <span>
                    {{ __('patients.search_for_confidant') }}
                </span>
            </button>
        </div>
    </section>

    <!-- Patient list -->
    <div class="my-6">
        @if ($confidantPerson && count($confidantPerson) > 0)
            <x-tables.index
                :columns="[
                    ['label' => __('forms.full_name')],
                    ['label' => __('forms.phone')],
                    ['label' => __('Д.Н.')],
                    ['label' => __('forms.rnokpp') . '(' . __('forms.ipn') . ')'],
                    ['label' => __('forms.action')],
                ]"
                class="overflow-x-auto"
                table-class="min-w-full!"
            >
                @foreach ($confidantPerson as $confidantPatient)
                    @php
                        $confidantPrimaryName = collect($confidantPatient['names'] ?? [])
                            ->firstWhere('language', 'uk') ?? ($confidantPatient['names'][0] ?? []);
                    @endphp
                    <tr wire:key="{{ $confidantPatient['personUuid'] ?? $confidantPatient['id'] }}">
                        <td class="index-table-td-primary">
                            {{ $confidantPrimaryName['lastName'] ?? '' }} {{ $confidantPrimaryName['firstName'] ?? '' }} {{ $confidantPrimaryName['secondName'] ?? '' }}
                        </td>
                        <td>
                            {{ $confidantPatient['phones'][0]['number'] ?? '-' }}
                        </td>
                        <td>
                            {{ data_get($confidantPatient, 'birthDate')
                                ? CarbonImmutable::parse(data_get($confidantPatient, 'birthDate'))->format('j.m.Y')
                                : '' }}
                        </td>
                        <td>
                            {{ $confidantPatient['taxId'] ?? '-' }}
                        </td>
                        <td>
                            @if (($selectedConfidantPersonId === ($confidantPatient['id'] ?? ''))
                                || ($selectedConfidantPersonId === ($confidantPatient['personUuid'] ?? '')))
                                <button
                                    type="button"
                                    class="cursor-pointer flex items-center gap-1 text-red-600"
                                    wire:click.prevent="removeConfidantPerson"
                                    @click="showFilter = true"
                                >
                                    @icon('delete', 'w-4 h-4')
                                    <span class="text-sm font-medium">
                                        {{ __('forms.delete') }}
                                    </span>
                                </button>
                            @else
                                <button
                                    type="button"
                                    class="cursor-pointer flex items-center gap-1 text-blue-600"
                                    wire:click.prevent="chooseConfidantPerson('{{ $confidantPatient['personUuid'] ?? $confidantPatient['id'] }}')"
                                >
                                    @icon('button', 'w-10 h-10')
                                </button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-tables.index>
        @elseif ($searchPerformed && empty($confidantPerson))
            <div class="rounded-lg p-4 bg-gray-100 dark:bg-gray-700">
                <div class="flex items-center gap-2">
                    @icon('alert-circle', 'w-4.5 h-4.5 dark:text-white')
                    <p class="font-semibold default-p">
                        {{ __('patients.nobody_found') }}
                    </p>
                </div>
                <span class="default-p">
                    {{ __('patients.try_change_search_parameters') }}
                </span>
            </div>
        @endif
    </div>
</div>
