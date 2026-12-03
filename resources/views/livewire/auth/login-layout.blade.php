<div class="fragment">
    <x-authentication-card>

        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">
            {{ __('forms.enter') }}
        </h2>

        <form
            wire:submit.prevent="login"
            x-data="{
                chooseRoleMsg: @js(__('auth.login.choose_role')),
                roleMsg: '',
                role: $wire.entangle('role'),
                isLocalAuth: $wire.entangle('isLocalAuth'),
                showRoleSelect: $wire.entangle('showRoleSelect'),
                isSingleRoleAuth: $wire.entangle('isSingleRoleAuth'),
                init() {
                    this.roleMsg = this.chooseRoleMsg;

                    this.$watch('isSingleRoleAuth', value => {
                        if (this.isSingleRoleAuth && !this.isLocalAuth) {
                            this.showRoleSelect = true;
                        } else if (this.isFirstLogin) {
                            this.showRoleSelect = true;
                        } else {
                            this.showRoleSelect = false;
                            this.isSingleRoleAuth = false; // Reset single role auth when checkbox is still checked (for isLocalAuth case)
                            this.role = null;
                        }
                    });

                    this.$watch('role', value => {
                        this.roleMsg = value ? '' : this.chooseRoleMsg;
                    });
                }
            }"
        >
            <div class="form-group group">
                <input
                    wire:model="email"
                    @readonly($isEmailLocked)
                    required
                    type="email"
                    placeholder=" "
                    id="email"
                    autocomplete="off"
                    name="email"
                    aria-describedby="@error('email') hasEmailErrorHelp @enderror"
                    class="input @error('email') input-error border-red-500 focus:border-red-500 @enderror @if($isEmailLocked) cursor-not-allowed opacity-70 @endif peer"
                />

                @error('email')
                    <p id="hasEmailErrorHelp" class="text-error">
                        {{ $message }}
                    </p>
                @enderror

                <label for="email" class="label z-10">
                    {{ __('forms.email') }}
                </label>
            </div>

            {{-- Legal Entity Select --}}
            <x-forms.combobox
                :options="$legalEntitiesList"
                x-show="!isLocalAuth"
                x-cloak
                x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 scale-95"
                x-transition:enter-end="opacity-100 scale-100"
                is-required="!isLocalAuth"
                bind="legalEntityUuid"
                bindValue='uuid'
                bindParam='name'
                :label="__('Медичний Заклад')"
                class="z-100! mt-6"
            />

            {{-- Role select --}}
            <div x-show="showRoleSelect && !isLocalAuth" x-cloak>
                <div class="form-group group">
                    <x-forms.listbox :is-clearable="true">
                        <select wire:model="role" class="input-select peer">
                            <option value="" selected>{{ __('forms.select') }}</option>
                            @foreach($rolesList as $role)
                                <option value="{{ $role }}">{{ __("users.role.$role") }}</option>
                            @endforeach
                        </select>
                    </x-forms.listbox>

                    <p x-text="roleMsg" class="text-error"></p>
                </div>
            </div>

            @yield('showPassword')

            <div class="flex items-center justify-end mt-4">
                <button type="submit" id="submitButton" class="login-button cursor-pointer">
                    {{ __('forms.enter') }}
                </button>
            </div>
        </form>
    </x-authentication-card>

    <x-forms.loading />
    <livewire:components.x-message :key="now()->timestamp" />
</div>
