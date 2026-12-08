@props ([
    'model' => 'showMergeSignatureDrawer', 'preview' => false,
    'idPrefix' => 'merge', 'onCancel' => null, 'header' => null,
    'certificateAuthorities' => null,
    'noTeleport' => false,
    'onPreviewComplete' => null, 'panelWidth' => null, 'topClass' => 'top-0',
])
@php
    $cancelAction = $onCancel ?? $model.' = false';
    $certificateAuthorities ??= signatureService()->getCertificateAuthorities();
@endphp
<x-dialog-drawer
    :noTeleport="$noTeleport"
    x-model="{{ $model }}"
    onCloseClick="{{ $model }} = false"
    maxWidth="4/5"
    :topClass="$topClass"
    :customWidth="$panelWidth ?? ($preview ? 'w-full lg:w-[calc(100%-19.5rem)]' : null)"
    :overlayWidth="$preview ? '100%' : null"
    :stopClickPropagation="$preview"
    :zIndex="$preview ? '50' : '40'"
>
    @if ($header !== null)
        <x-slot name="header">
            {{ $header }}
        </x-slot>
    @endif
    <x-slot name="title">
        {{ __('forms.electronic_signature') }}
    </x-slot>

    <div
        x-data="{
            wasOpen: false,
            fileName: '',
            provider: '',
            password: '',
            attempted: false,
            uploading: false,
            uploadFinished: false,
        }"
        x-effect="
            if ({{ $model }}) { wasOpen = true; }
            else if (wasOpen) {
                wasOpen = false; fileName = ''; provider = ''; password = ''; uploading = false; uploadFinished = false;
                attempted = false;
                if ($refs.keyFile) $refs.keyFile.value = '';
                @unless ($preview)
                    $wire.set('form.knedp', '', false);
                    $wire.set('form.password', '', false);
                    $wire.set('form.keyContainerUpload', null, false);
                @endunless
            }
        "
    >
        <div class="w-full max-w-4xl space-y-7 pt-6 sm:ml-6 sm:w-auto sm:pt-10">
            <div class="relative">
                <select
                    class="peer input-select w-full"
                    aria-required="true"
                    @if ($preview)
                        x-model="provider"
                        :aria-invalid="attempted && !provider"
                        aria-describedby="{{ $idPrefix }}KnedpError"
                    @else
                        wire:model="form.knedp"
                    @endif
                    name="{{ $idPrefix }}Knedp"
                    id="{{ $idPrefix }}Knedp"
                >
                    <option value="">– {{ __('forms.select') }} –</option>
                    @foreach ($certificateAuthorities as $certificateType)
                        <option
                            value="{{ $certificateType['id'] }}"
                            wire:key="{{ $idPrefix }}-authority-{{ $certificateType['id'] }}"
                        >
                            {{ $certificateType['name'] }}
                        </option>
                    @endforeach
                </select>
                <label for="{{ $idPrefix }}Knedp" class="label">
                    {{ __('forms.knedp') }} *
                </label>
                @if ($preview)
                    <p id="{{ $idPrefix }}KnedpError" x-show="attempted && !provider" x-cloak role="alert" class="text-error">
                        {{ __('validation.required', ['attribute' => __('forms.knedp')]) }}
                    </p>
                @endif
                @error ('form.knedp')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="{{ $idPrefix }}KeyFile" class="mb-2 block text-xs text-gray-500 dark:text-gray-400">
                    {{ __('forms.key_container_path') }} *
                </label>
                <label
                    for="{{ $idPrefix }}KeyFile"
                    @dragover.prevent
                    @if ($preview)
                        @drop.prevent="
                            fileName = $event.dataTransfer.files[0]?.name ?? ''
                        "
                    @else
                        @drop.prevent="
                            if ($event.dataTransfer.files.length) {
                                $refs.keyFile.files = $event.dataTransfer.files;
                                $refs.keyFile.dispatchEvent(
                                    new Event('change', { bubbles: true }),
                                );
                            }
                        "
                    @endif
                    class="flex h-48 w-full cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed border-gray-300 bg-gray-50 text-gray-500 hover:bg-gray-100 focus-within:ring-2 focus-within:ring-blue-500 sm:h-76 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-400 dark:hover:bg-gray-600"
                >
                    <div
                        class="flex flex-col items-center justify-center pt-5 pb-6"
                    >
                        @icon('cloud-upload', 'mb-4 size-10')
                        <p class="mb-2 px-2 text-sm text-gray-500 dark:text-gray-400 text-center">
                            <span class="font-semibold">{{ __('forms.drag_key_file_here') }}</span>
                            {{ __('forms.or_upload_from_device') }}
                        </p>
                        <p class="px-2 text-xs text-gray-500 dark:text-gray-400 text-center">
                            {{ __('forms.key_file_extension_hint') }}
                        </p>
                    </div>
                    <input
                        id="{{ $idPrefix }}KeyFile"
                        type="file"
                        class="sr-only"
                        aria-required="true"
                        accept=".dat,.pfx,.pk8,.zs2,.jks,.p7s"
                        @if ($preview)
                            :aria-invalid="attempted && !fileName"
                            aria-describedby="{{ $idPrefix }}KeyFileError"
                        @endif
                        @unless ($preview) wire:model="form.keyContainerUpload" @endunless
                        x-ref="keyFile"
                        @change="
                            fileName = $event.target.files[0]
                                ? $event.target.files[0].name
                                : '';
                            uploading = ! @js($preview) && fileName !== '';
                            uploadFinished = @js($preview);
                        "
                        @unless ($preview)
                            x-on:livewire-upload-start="
                                uploading = true;
                                uploadFinished = false;
                            "
                            x-on:livewire-upload-finish="
                                uploading = false;
                                uploadFinished = true;
                            "
                            x-on:livewire-upload-error="
                                uploading = false;
                                uploadFinished = false;
                            "
                            x-on:livewire-upload-cancel="
                                uploading = false;
                                uploadFinished = false;
                            "
                        @endunless
                    />
                </label>

                @unless ($preview)
                    <div
                        wire:loading
                        wire:target="form.keyContainerUpload"
                        class="text-sm text-gray-500 mt-2"
                    >
                        {{ __('general.loading') }}...
                    </div>
                @endunless

                <template
                    x-if="{{ $preview ? 'fileName' : 'fileName && uploadFinished' }}"
                >
                    <div
                        x-transition
                        class="text-sm text-green-700 mt-2 font-medium"
                    >
                        @if ($preview)
                            <span x-text="fileName"></span>
                        @else
                            {!! __('forms.file_uploaded_success', ['name' => '<span class="font-semibold" x-text="fileName"></span>']) !!}
                        @endif
                    </div>
                </template>

                @if ($preview)
                    <p id="{{ $idPrefix }}KeyFileError" x-show="attempted && !fileName" x-cloak role="alert" class="text-error mt-2">
                        {{ __('forms.key_container_upload') }}
                    </p>
                @endif
                @error ('form.keyContainerUpload')
                    <p class="text-error mt-2">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <x-password-field class="[&:has(input:placeholder-shown)>button]:invisible">
                    <input
                        @if ($preview)
                            x-model="password"
                            :aria-invalid="attempted && !password"
                            aria-describedby="{{ $idPrefix }}PasswordError"
                        @else
                            wire:model="form.password"
                        @endif
                        type="password"
                        class="peer input w-full"
                        placeholder=" "
                        aria-required="true"
                        id="{{ $idPrefix }}Password"
                        name="{{ $idPrefix }}Password"
                        autocomplete="{{ $preview ? 'off' : 'current-password' }}"
                    />
                    <label for="{{ $idPrefix }}Password" class="label">
                        {{ __('forms.password') }} *
                    </label>
                </x-password-field>
                @if ($preview)
                    <p id="{{ $idPrefix }}PasswordError" x-show="attempted && !password" x-cloak role="alert" class="text-error">
                        {{ __('validation.required', ['attribute' => __('forms.password')]) }}
                    </p>
                @endif
                @error ('form.password')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex flex-wrap gap-4 pt-6 sm:gap-8">
                <button
                    type="button"
                    @click="{{ $cancelAction }}"
                    class="button-minor"
                >
                    {{ __('forms.cancel') }}
                </button>

                @if ($preview)
                    <button
                        type="button"
                        @click="
                            attempted = true;
                            if (provider && fileName && password) {
                                {{ $onPreviewComplete ?? ($model . ' = false') }};
                            }
                        "
                        class="button-primary"
                    >
                        {{ __('forms.sign') }}
                    </button>
                @else
                    <button
                        type="button"
                        wire:click="sign"
                        wire:loading.attr="disabled"
                        wire:loading.class="opacity-50 cursor-not-allowed"
                        wire:target="sign,form.keyContainerUpload"
                        :disabled="uploading || !fileName || !uploadFinished"
                        class="button-primary"
                    >
                        <span
                            wire:loading.remove
                            wire:target="sign"
                            >{{ __('forms.sign') }}</span
                        >
                        <span wire:loading wire:target="sign"
                            >{{ __('forms.signature') }}...</span
                        >
                    </button>
                @endif
            </div>
        </div>
    </div>
</x-dialog-drawer>
