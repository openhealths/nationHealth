@props(['model', 'method' => null, 'onCancel' => null])

{{-- KEP signing in a drawer, the drawer counterpart of x-signature-modal. Without a method (a layout mockup) the sign
     button does nothing. The drawer placement (width, offset, stacking) is passed through to x-dialog-drawer --}}
<x-dialog-drawer {{ $attributes }} x-model="{{ $model }}" onCloseClick="{{ $model }} = false">
    <x-slot name="title">{{ $title ?? __('forms.electronic_signature') }}</x-slot>

    <form class="w-full max-w-4xl" @if ($method) wire:submit="{{ $method }}" @else @submit.prevent @endif>
        <x-signature-fields :method="$method" :open="$model" :drawer="true" />

        <div class="mt-10 flex flex-wrap gap-4 sm:gap-8">
            <button type="button" class="button-minor" @click="{{ $onCancel ?? $model . ' = false' }}">
                {{ __('forms.cancel') }}
            </button>

            <button
                type="submit"
                class="button-primary"
                @if ($method)
                    wire:loading.attr="disabled"
                    wire:loading.class="opacity-50 cursor-not-allowed"
                    wire:target="{{ $method }}"
                @endif
            >
                @if ($method)
                    <span wire:loading.remove wire:target="{{ $method }}">{{ __('forms.sign') }}</span>
                    <span wire:loading wire:target="{{ $method }}">{{ __('forms.signature') }}...</span>
                @else
                    {{ __('forms.sign') }}
                @endif
            </button>
        </div>
    </form>
</x-dialog-drawer>
