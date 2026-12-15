@props(['settlementTypes' => []])

<div
    class="relative"
    x-id="['settlement-details']"
    x-data="{
        settlementTypes: @js($settlementTypes),
        detailsOpen: false,
        detailsLoading: false,
        details: null,
        detailsRequest: 0,
        init() {
            this.$watch('address.settlementId', () => this.closeSettlementDetails());
        },
        closeSettlementDetails() {
            this.detailsRequest++;
            this.detailsOpen = false;
            this.detailsLoading = false;
            this.details = null;
        },
        async loadSettlementDetails(id) {
            if (!id) {
                return;
            }

            const request = ++this.detailsRequest;
            this.detailsOpen = true;
            this.detailsLoading = true;
            this.details = null;

            let details = null;

            try {
                details = await $wire.call('getSettlementDetails', id);
            } catch {
                // Keep the loading failure inside the popover.
            }

            if (request !== this.detailsRequest) {
                return;
            }

            this.detailsLoading = false;
            this.details = details;
        }
    }"
    @click.outside="if (detailsOpen) closeSettlementDetails()"
    @keydown.escape.window="if (detailsOpen) closeSettlementDetails()"
>
    {{ $slot }}

    <button
        type="button"
        x-show="address.settlementId"
        x-cloak
        :aria-expanded="detailsOpen"
        :aria-controls="$id('settlement-details')"
        aria-label="{{ __('forms.settlement_details') }}"
        title="{{ __('forms.settlement_details') }}"
        @click="detailsOpen ? closeSettlementDetails() : loadSettlementDetails(address.settlementId)"
        class="absolute end-0 top-0 z-20 flex size-10 cursor-pointer items-center justify-center rounded text-gray-500 hover:text-blue-600 focus-visible:outline-2 focus-visible:outline-blue-600 dark:text-gray-400 dark:hover:text-blue-400"
    >
        @icon('info-circle', 'size-5')
    </button>

    <div
        :id="$id('settlement-details')"
        x-show="detailsOpen"
        x-cloak
        role="region"
        aria-label="{{ __('forms.settlement_details') }}"
        class="absolute end-0 top-full z-40 mt-2 w-full max-w-sm rounded-lg border border-gray-200 bg-white p-3 text-sm text-gray-700 shadow-lg dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
    >
        <p x-show="detailsLoading" role="status">{{ __('forms.loading') }}</p>
        <p x-show="!detailsLoading && !details" role="status" class="text-red-600 dark:text-red-400">
            {{ __('forms.settlement_details_error') }}
        </p>

        <template x-if="details">
            <div>
                <p class="font-semibold" x-text="details.name"></p>
                <dl class="mt-1 space-y-1 text-xs">
                    <div x-show="details.settlementType">
                        <dt class="inline font-medium">{{ __('forms.settlement_type') . ': ' }}</dt>
                        <dd class="inline" x-text="settlementTypes[details.settlementType] ?? details.settlementType"></dd>
                    </div>
                    <div>
                        <dt class="inline font-medium">{{ __('forms.area')  . ': '}}</dt>
                        <dd class="inline" x-text="details.area"></dd>
                    </div>
                    <div>
                        <dt class="inline font-medium">{{ __('forms.region') . ': ' }}</dt>
                        <dd class="inline" x-text="details.region ?? '-'"></dd>
                    </div>
                    <div x-show="details.koatuu">
                        <dt class="inline font-medium">{{ __('forms.atu_code')  . ': ' }}</dt>
                        <dd class="inline" x-text="details.koatuu"></dd>
                    </div>
                    <div x-show="details.parentSettlement">
                        <dt class="inline font-medium">{{ __('forms.parent_settlement') . ': ' }}</dt>
                        <dd class="inline" x-text="details.parentSettlement"></dd>
                    </div>
                    <div x-show="details.mountainGroup !== null">
                        <dt class="inline font-medium">{{ __('forms.mountain_settlement') . ': ' }}</dt>
                        <dd class="inline" x-text="details.mountainGroup ? @js(__('forms.yes')) : @js(__('forms.no'))"></dd>
                    </div>
                </dl>
            </div>
        </template>
    </div>
</div>
