<button {{ $attributes->merge(['type' => 'submit'])->class('button-primary gap-2') }}>
    @icon('search', 'size-4')
    {{ __('forms.search') }}
</button>
