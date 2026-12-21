<div class="mb-12 text-gray-900 dark:text-white">
    <h3 class="mb-6 text-lg font-semibold">{{ __('patients.confidant_persons') }}</h3>
    <x-tables.index
        class="overflow-x-auto"
        :columns="[
            ['label' => __('forms.personal_data')],
            ['label' => __('forms.document')],
            ['label' => __('forms.phone')],
            ['label' => __('patients.relationship_active_to')],
            ['label' => __('patients.relationship_confirmation_document')],
            ['label' => __('forms.status.label')],
            ['label' => __('forms.action')],
        ]"
    >
        @foreach ($this->representatives as $relationship)
            @php($person = $relationship->person)
            <tr wire:key="representative-{{ $relationship->id }}">
                <td class="index-table-td-primary">{{ $person->fullName }}</td>
                <td>{{ $person->documents->first()?->number ?? '—' }}</td>
                <td>{{ $person->phones->first()?->number ?? '—' }}</td>
                <td>{{ $relationship->activeTo ?: '—' }}</td>
                <td>{{ $relationship->documentsRelationship->first()?->number ?? '—' }}</td>
                <td><span class="badge-green">{{ __('forms.status.active') }}</span></td>
                <td>
                    <button
                        type="button"
                        wire:click="selectCaregiver({{ $person->id }})"
                        wire:loading.attr="disabled"
                        class="button-primary"
                    >
                        {{ __('forms.select') }}
                    </button>
                </td>
            </tr>
        @endforeach
    </x-tables.index>
</div>
