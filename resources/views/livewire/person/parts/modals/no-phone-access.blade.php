@use('App\Enums\Person\AuthStep')

<div>
    <legend class="legend mb-8 text-2xl font-bold">{{ __('patients.changing_sms_method') }}</legend>

    <div class="mb-8 flex items-start rounded-lg bg-red-100 p-4 dark:bg-slate-800">
        @icon('alert-circle', 'w-5 h-5 text-red-700 dark:text-red-300 mr-3 mt-0.5')
        <p
            data-message="{{ __('patients.if_patient_not_phone_authentication') }}"
            x-text="$el.dataset.message.replace(':phoneNumber', $wire.phoneNumber ?? '')"
            class="text-sm text-red-800 dark:text-red-200"
        ></p>
    </div>

    <div class="mt-8 flex gap-3">
        <button type="button" @click="localStep = {{ AuthStep::CHANGE_PHONE_INITIAL }}" class="button-minor">
            {{ __('forms.back') }}
        </button>

        <button type="button" @click="localStep = {{ AuthStep::INITIAL }}" class="button-primary-outline">
            {{ __('patients.to_authentication_methods') }}
        </button>
    </div>
</div>
