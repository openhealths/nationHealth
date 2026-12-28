<div class="form-group group">
    <select wire:model.live="form.category" name="form.category" id="form.category" class="input-select peer w-full">
        <option value="" disabled>{{ __('forms.select') }}</option>
        @foreach ($form->categoryOptions() as $code => $description)
            <option value="{{ $code }}">{{ $description }}</option>
        @endforeach
    </select>
    <label for="form.category" class="label"> {{ __('compositions.columns.category') }} * </label>
    @error('form.category')
        <p class="text-error">{{ $message }}</p>
    @enderror
</div>
