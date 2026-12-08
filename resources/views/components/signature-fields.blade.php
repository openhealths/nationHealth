@props(['model' => 'form', 'method', 'open' => null, 'preview' => false, 'drawer' => false])

@php
    $keyContainerExtensions = ['dat', 'pfx', 'pk8', 'zs2', 'jks', 'p7s'];
@endphp

{{-- KNEDP, key and password for signing. The key is read in the browser, and the key and password are kept there until
     the signing action ($method) is called: they are passed as its arguments, so they never become component properties,
     the server does not return them in the component snapshot, no other request carries them, and the key file is never
     stored on the server --}}
<div
    x-data="{
        @if ($preview) provider: '', @endif
        keyContainer: '',
        keyContainerFileName: '',
        keyContainerError: '',
        password: '',
        keyContainerReader: null,
        removeSigningInterceptor: null,

        init() {
            @unless ($preview)
                this.removeSigningInterceptor = $wire.$intercept(this.$root.dataset.method, ({ action }) => {
                    action.params.push(this.keyContainer, this.password);
                });
            @endunless

            // Closing the dialog forgets the key and password; they are kept only for a retry in the open dialog
            if (this.$root.dataset.open) {
                this.$watch(this.$root.dataset.open, (open) => open || this.forgetKey());
            }
        },

        destroy() {
            this.removeSigningInterceptor?.();
        },

        forgetKey() {
            @if ($preview) this.provider = ''; @endif
            this.keyContainerReader?.abort();
            this.keyContainer = '';
            this.keyContainerFileName = '';
            this.keyContainerError = '';
            this.password = '';
        },

        readKeyContainer(event) {
            const file = event.target.files[0];

            // Cleared, so the same file can be chosen again
            event.target.value = '';

            if (! file) {
                return;
            }

            // The previous key is dropped at once, and its unfinished reading is stopped, so it is not signed with
            // while the new file is read or after reading fails
            this.keyContainerReader?.abort();
            this.keyContainer = '';
            this.keyContainerFileName = '';
            this.keyContainerError = '';

            // The file dialog can be switched to all files, so a file of another type is refused before it is read
            const extension = `.${file.name.split('.').pop().toLowerCase()}`;
            if (! event.target.accept.split(',').includes(extension)) {
                this.keyContainerError = this.$root.dataset.keyContainerExtensionError;

                return;
            }

            @if ($preview)
                this.keyContainerFileName = file.name;
                return;
            @endif

            const reader = new FileReader();
            this.keyContainerReader = reader;
            reader.onload = () => {
                this.keyContainer = reader.result.split(',')[1];
                this.keyContainerFileName = file.name;
            };
            reader.onerror = () => {
                this.keyContainerError = this.$root.dataset.keyContainerReadError;
            };
            reader.readAsDataURL(file);
        },

        get chosenKeyContainerName() {
            return this.keyContainerFileName || this.$root.dataset.noFileLabel;
        },
    }"
    x-id="['signature-knedp', 'signature-key-container', 'signature-password']"
    data-method="{{ $method }}"
    data-open="{{ $open }}"
    data-no-file-label="{{ __('forms.no_file_chosen') }}"
    data-key-container-extension-error="{{
        __('validation.extensions', [
            'attribute' => __('validation.attributes.keyContainer'),
            'values' => implode(', ', $keyContainerExtensions),
        ])
    }}"
    data-key-container-read-error="{{ __('validation.uploaded', ['attribute' => __('validation.attributes.keyContainer')]) }}"
    @class(['flex flex-col', $drawer ? 'gap-7' : 'gap-6'])
>
    {{-- KEP Provider --}}
    <div>
        <label
            :for="$id('signature-knedp')"
            @class([$drawer ? 'block text-xs text-gray-500 dark:text-gray-400' : 'default-label'])
        >
            {{ __('forms.knedp') }} *
        </label>
        {{-- Deferred: avoid a Livewire round-trip on every KNEDP change before sign --}}
        <select
            @class([$drawer ? 'input-select w-full' : 'input-modal'])
            @if ($preview) x-model="provider" required @else wire:model="{{ $model }}.knedp" @endif
            name="knedp"
            :id="$id('signature-knedp')"
        >
            <option value="" selected>{{ $drawer ? '-- ' . __('forms.select') . ' --' : __('forms.select') }}</option>
            @foreach (signatureService()->getCertificateAuthorities() as $certificateType)
                <option value="{{ $certificateType['id'] }}" wire:key="{{ $certificateType['id'] }}">
                    {{ $certificateType['name'] }}
                </option>
            @endforeach
        </select>

        @error($model . '.knedp')
            <p class="text-error">{{ $message }}</p>
        @enderror
    </div>

    {{-- Key File --}}
    <div>
        <label
            :for="$id('signature-key-container')"
            @class([$drawer ? 'mb-2 block text-xs text-gray-500 dark:text-gray-400' : 'default-label'])
        >
            {{ __($drawer ? 'forms.key_container_path' : 'forms.key_container_upload') }} *
        </label>
        <div @class([$drawer ? 'relative rounded-lg focus-within:ring-2 focus-within:ring-blue-500' : 'file-input-wrapper'])>
            @if ($drawer)
                <label
                    :for="$id('signature-key-container')"
                    @dragover.prevent
                    @drop.prevent="
                        if ($event.dataTransfer.files.length) {
                            $refs.keyInput.files = $event.dataTransfer.files;
                            $refs.keyInput.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    "
                    class="flex h-48 w-full cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed border-gray-300 bg-gray-50 px-4 text-center text-gray-500 hover:bg-gray-100 sm:h-76 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-400 dark:hover:bg-gray-600"
                >
                    @icon('cloud-upload', 'mb-2 size-10 shrink-0')
                    <span x-show="!keyContainerFileName" class="text-sm">
                        <strong>{{ __('forms.drag_key_file_here') }}</strong>
                        {{ __('forms.or_upload_from_device') }}
                    </span>
                    <span x-show="keyContainerFileName" x-text="keyContainerFileName" class="max-w-full truncate text-sm font-semibold"></span>
                    <span class="text-xs">{{ __('forms.key_file_extension_hint') }}</span>
                </label>
            @else
                <label :for="$id('signature-key-container')" class="file-input-button">
                    {{ __('forms.choose_file') }}
                </label>
                <span class="file-input-text" x-text="chosenKeyContainerName"></span>
            @endif
            <input
                type="file"
                x-ref="keyInput"
                class="sr-only"
                :id="$id('signature-key-container')"
                accept=".{{ implode(',.', $keyContainerExtensions) }}"
                @if ($preview) :required="!keyContainerFileName" @endif
                @change="readKeyContainer($event)"
            />
        </div>

        <p class="text-error" x-show="keyContainerError" x-text="keyContainerError"></p>

        @error($model . '.keyContainer')
            <p class="text-error">{{ $message }}</p>
        @enderror
    </div>

    {{-- Password --}}
    <div>
        @unless ($drawer)
            <label :for="$id('signature-password')" class="default-label">{{ __('forms.password') }} *</label>
        @endunless
        <x-password-field>
            <input
                type="password"
                x-model="password"
                @required($preview)
                @class([$drawer ? 'peer input w-full' : 'default-input'])
                @if ($drawer) placeholder=" " @endif
                :id="$id('signature-password')"
                autocomplete="off"
            />
            @if ($drawer)
                <label :for="$id('signature-password')" class="label">
                    {{ __('forms.password') }}{{ $preview ? '' : ' *' }}
                </label>
            @endif
        </x-password-field>

        @error($model . '.password')
            <p class="text-error">{{ $message }}</p>
        @enderror
    </div>
</div>
