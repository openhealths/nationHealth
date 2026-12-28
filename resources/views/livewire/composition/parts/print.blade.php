<div x-data="compositionPreview" class="contents">
    <x-dialog-modal id="conclusion-print" wire:model.live="showPrintModal" maxWidth="3xl">
        <x-slot name="title">{{ __('compositions.print.title') }}</x-slot>
        <x-slot name="content">
            @if ($showPrintModal)
                <div x-resize="fit($refs.preview)" class="flex justify-center overflow-clip">
                    <iframe
                        x-ref="preview"
                        @load="load($el)"
                        class="h-[70vh] w-full shrink-0 origin-top border-0 bg-white"
                        sandbox="allow-same-origin allow-modals"
                        title="{{ __('compositions.print.title') }}"
                        srcdoc="{{ $printFormHtml }}"
                    ></iframe>
                </div>
            @endif
        </x-slot>
        <x-slot name="footer">
            <button type="button" @click="$refs.preview.contentWindow.print()" class="button-primary">
                {{ __('compositions.print.print_action') }}
            </button>
            <button type="button" class="button-minor" wire:click="closePrintModal">{{ __('forms.close') }}</button>
        </x-slot>
    </x-dialog-modal>
</div>
