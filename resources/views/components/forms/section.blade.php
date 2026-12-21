@props(['title', 'outlined' => false])
<fieldset {{ $attributes->class($outlined ? 'fieldset-outlined mb-16 max-w-7xl p-4 sm:p-8 sm:pb-10' : 'fieldset') }}>
    <legend class="legend">{{ $title }}</legend>
    <div class="form-row-2">
        {{ $slot }}
    </div>
</fieldset>
