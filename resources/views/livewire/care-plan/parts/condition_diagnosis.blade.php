<fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
    <legend class="legend">{{ __('care-plan.condition_diagnosis') ?? 'Стан/діагноз' }}</legend>

    <x-tables.index
        :columns="[
            ['label' => __('care-plan.date')],
            ['label' => __('care-plan.name')],
        ]"
        class="mt-4"
    >
        @forelse ($diagnoses as $item)
            <tr>
                <td>{{ $item['date'] }}</td>
                <td class="index-table-td-primary">{{ $item['name'] }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="2" class="!py-3 text-center text-gray-400">
                    {{ __('care-plan.no_diagnoses') }}
                </td>
            </tr>
        @endforelse
    </x-tables.index>
    @error('form.encounter')
        <p class="text-error mt-2">{{ $message }}</p>
    @enderror
</fieldset>
