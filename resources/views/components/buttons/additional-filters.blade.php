<button {{ $attributes->merge(['type' => 'button'])->class('button-minor gap-2 whitespace-nowrap') }}>
    @icon('adjustments', 'size-4 text-gray-600 dark:text-gray-400')
    {{ __('forms.additional_search_parameters') }}
</button>
