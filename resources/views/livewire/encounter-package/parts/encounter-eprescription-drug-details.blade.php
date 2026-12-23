@php
    $dictionaries = $this->encounterEPrescriptionDictionaries;
    $units = $dictionaries['MEDICATION_UNIT'];
    $ingredients = collect($drug['ingredients'])->sortByDesc('is_primary');
    $unitLabel = $units[$ingredients->first()['dosage']['denumerator_unit']];
@endphp
<div class="space-y-1 text-gray-700 dark:text-gray-300">
    <p>
        <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.mr_blank_type') }}:</span>
        {{ $drug['mr_blank_type'] ? $dictionaries['MR_BLANK_TYPES'][$drug['mr_blank_type']] : '-' }}
    </p>
    <p>
        <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.drug_list.dosage_form') }}:</span>
        {{ $drug['innm_dosage_form'] ? $dictionaries['MEDICATION_FORM'][$drug['innm_dosage_form']] : '-' }}
    </p>
    <p>
        <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.drug_list.dosage_form_is_dosed') }}:</span>
        {{ $drug['dosage_form_is_dosed'] === null ? '-' : ($drug['dosage_form_is_dosed'] ? __('forms.yes') : __('forms.no')) }}
    </p>
    <div>
        <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.drug_list.ingredient.label') }}:</span>
        <ul class="pl-4">
            @foreach ($ingredients as $ingredient)
                @php
                    $dosage = $ingredient['dosage'];
                @endphp
                <li>
                    {{ $ingredient['name'] }}, {{ $dosage['numerator_value'] }} {{ $units[$dosage['numerator_unit']] }} / {{ $dosage['denumerator_value'] }} {{ $units[$dosage['denumerator_unit']] }}
                    @if ($ingredient['is_primary'])
                        ({{ __('care-plan.primary_ingredient') }})
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
    @if ($drug['daily_dosage'])
        <p>
            <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.drug_list.daily_dosage') }}:</span>
            {{ $drug['daily_dosage'] }} {{ $unitLabel }}
        </p>
    @endif
    @if ($drug['max_daily_dosage'])
        <p>
            <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.drug_list.max_daily_dosage') }}:</span>
            {{ $drug['max_daily_dosage'] }} {{ $unitLabel }}
        </p>
    @endif
    @if ($drug['packages'])
        <div>
            <span class="text-gray-500 dark:text-gray-400">{{ __('dictionaries.drug_list.package.label') }}:</span>
            <ul class="space-y-2 pl-4">
                @foreach ($drug['packages'] as $package)
                    @php
                        $container = $package['container_dosage'];
                        $containerUnit = $units[$container['numerator_unit']];
                    @endphp
                    <li>
                        <p>
                            {{ __('dictionaries.drug_list.package.container_quantity') }}: {{ $container['numerator_value'] }} {{ $containerUnit }}
                        </p>
                        <p>
                            {{ __('dictionaries.drug_list.package.primary_packages_count') }}: {{ $container['denumerator_value'] }} {{ $units[$container['denumerator_unit']] }}
                        </p>
                        <p>
                            {{ __('dictionaries.drug_list.package.min_sale_quantity') }}: {{ $package['package_min_qty'] }} {{ $containerUnit }}
                        </p>
                        <p>
                            {{ __('dictionaries.drug_list.package.package_quantity') }}: {{ $package['package_qty'] }} {{ $containerUnit }}
                        </p>
                        @if (!empty($package['max_request_dosage']))
                            <p>
                                {{ __('dictionaries.drug_list.package.max_request_quantity') }}: {{ $package['max_request_dosage'] }} {{ $containerUnit }}
                            </p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
