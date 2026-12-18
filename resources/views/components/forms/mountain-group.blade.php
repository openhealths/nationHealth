<label
    class="form-group checkbox-group"
    x-data="{
        isMountainGroup: false,
        init() {
            this.$watch('address.settlementId', id => this.updateMountainGroup(id));
            this.updateMountainGroup(this.address.settlementId);
        },
        async updateMountainGroup(id) {
            this.isMountainGroup = false;
            if (!id) return;

            const details = await (this.districtLookup?.id === id
                ? this.districtLookup.promise
                : $wire.call('getSettlementDetails', id).catch(() => null));

            if (this.address.settlementId === id && details?.id === id) {
                this.isMountainGroup = details.mountainGroup === true;
            }
        },
    }"
>
    <input
        type="checkbox"
        :checked="isMountainGroup"
        class="default-checkbox text-blue-500 focus:ring-blue-300"
        disabled
    />
    <span
        class="ms-2 text-sm font-medium"
        :class="isMountainGroup ? 'text-black dark:text-gray-300' : 'text-gray-400 dark:text-gray-500'"
    >
        {{ __('forms.mountainous_status') }}
    </span>
</label>
