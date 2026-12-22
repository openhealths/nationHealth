@use(App\Enums\Person\AuthenticationMethod)

{{-- A request authorized with documents sends no SMS and is approved with the scanned copies alone --}}
@php($approvedWithDocuments = data_get($confidantRequestAuthenticationMethod, 'type') === AuthenticationMethod::OFFLINE->value)

{{-- Auth Drawer Overlay --}}
<div
    x-show="showAuthDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    x-cloak
    @click="showAuthDrawer = false"
    class="fixed inset-0 bg-gray-900/50"
    style="z-index: 46"
></div>

{{-- Auth Drawer --}}
<div
    x-show="showAuthDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="translate-x-full"
    x-transition:enter-end="translate-x-0"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="translate-x-0"
    x-transition:leave-end="translate-x-full"
    x-cloak
    class="fixed top-0 right-0 h-screen bg-white pt-20 shadow-2xl dark:bg-gray-800"
    style="z-index: 47; width: 50%"
    id="auth-drawer"
    tabindex="-1"
    x-data="{
        localTimer: 60,
        timerInterval: null,
        startTimer() {
            this.localTimer = 60;
            if (this.timerInterval) clearInterval(this.timerInterval);
            this.timerInterval = setInterval(() => {
                if (this.localTimer > 0) this.localTimer--;
            }, 1000);
        },

        clearChosenFiles() {
            this.$root.querySelectorAll('input[type=file]').forEach((input) => (input.value = ''));
        },
    }"
    {{-- The server forgets the files on every opening, so the names chosen earlier must not stay visible --}}
    x-init="
        $watch('showAuthDrawer', (value) => {
            if (value) {
                startTimer();
                clearChosenFiles();
            }
        })
    "
>
    <div class="border-b border-gray-200 bg-white px-6 py-4 dark:border-gray-700 dark:bg-gray-800">
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">
            {{ $approvedWithDocuments ? __('patients.authentication_documents') : __('patients.authentication_SMS') }}
        </h2>
    </div>

    <div class="overflow-y-auto bg-white p-6 dark:bg-gray-800" style="height: calc(100% - 70px)">
        @if (data_get($confidantRequestAuthenticationMethod, 'type') === AuthenticationMethod::OTP->value)
            <div class="mb-8 flex items-start rounded-lg bg-gray-100 p-4 dark:bg-slate-800">
                @icon('alert-circle', 'w-5 h-5 text-slate-600 dark:text-slate-400 mr-3 mt-0.5')
                <p class="text-sm text-gray-800 dark:text-gray-200">
                    {{ __('patients.please_check_patient_number') }}
                    <span class="font-bold text-slate-900 dark:text-white">
                        {{ data_get($confidantRequestAuthenticationMethod, 'phone_number') }}
                    </span>
                </p>
            </div>
        @endif

        @if (!$approvedWithDocuments)
            <legend class="legend">{{ __('patients.code_sms') }}</legend>
        @endif

        @foreach ($this->uploadedDocuments as $key => $document)
            {{-- Keyed by the upload link, so that a file chosen for an earlier request is not shown for this one --}}
            <div class="flex pb-4" wire:key="{{ $document['url'] }}">
                <div class="grow">
                    <label
                        class="mb-3 block text-sm font-medium text-gray-900 dark:text-white"
                        for="fileInput-{{ $key }}"
                    >
                        {{ __('patients.documents.' . Str::afterLast($document['type'], '.')) }}
                    </label>
                    <div class="flex items-center gap-4">
                        <input
                            type="file"
                            class="block cursor-pointer rounded-lg border border-gray-300 bg-gray-50 text-sm text-gray-900 focus:outline-none xl:w-1/2 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-400 dark:placeholder-gray-400"
                            id="fileInput-{{ $key }}"
                            wire:model.live="form.uploadedDocuments.{{ $key }}"
                            accept=".jpeg,.jpg"
                        />
                    </div>

                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-300">
                        {{ __('forms.max_file_size_and_format') }}
                    </p>

                    @error("form.uploadedDocuments.$key")
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        @endforeach

        @if (!$approvedWithDocuments)
            <div class="form-row-3 mt-8">
                <div class="form-group group">
                    <input
                        type="text"
                        wire:model="form.verificationCode"
                        inputmode="numeric"
                        name="authVerificationCode"
                        id="authVerificationCode"
                        class="peer input"
                        placeholder=" "
                        autocomplete="off"
                        maxlength="4"
                        x-mask="9999"
                    />
                    <label for="authVerificationCode" class="label">
                        {{ __('forms.confirmation_code_from_SMS') }}
                    </label>
                </div>

                {{-- A new code waits as long as the first one before it can be requested again --}}
                <button
                    type="button"
                    @click="startTimer()"
                    wire:click.prevent="resendCodeOnConfidantPersonRelationship"
                    :disabled="localTimer > 0"
                    class="button-minor gap-2 self-center whitespace-nowrap"
                >
                    @icon('mail', 'w-4 h-4')
                    <span>{{ __('forms.send_again') }}</span>
                    <template x-if="localTimer > 0">
                        <span x-text="`(через ${localTimer} c)`"></span>
                    </template>
                </button>
            </div>
        @endif

        <div class="flex gap-3 @if ($approvedWithDocuments) mt-8 @endif">
            <button type="button" @click="showAuthDrawer = false" class="button-minor">{{ __('forms.back') }}</button>

            <div class="flex gap-3">
                <button
                    type="button"
                    @click="
                        showDocumentDrawer = false;
                        showConfidantPersonDrawer = false;
                        showAuthDrawer = false;
                        $wire.openAuthMethodModal();
                    "
                    class="button-outline-primary"
                >
                    {{ __('patients.to_authentication_methods') }}
                </button>

                <button
                    type="button"
                    wire:click.prevent="approveConfidantPersonRelationshipRequest"
                    class="button-primary"
                >
                    {{ __('forms.confirm') }}
                </button>
            </div>
        </div>
    </div>
</div>

@include('livewire.person.parts.drawers.add-signature')
