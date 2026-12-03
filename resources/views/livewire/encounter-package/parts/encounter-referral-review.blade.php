<div
    x-show="stage === 'review'"
    x-cloak
    data-referral-prototype-review
    class="mt-4 w-full max-w-screen-xl"
>
    <p
        x-show="items.some((item) => item.service?.is_demo)"
        class="mb-3 text-sm text-gray-500 dark:text-gray-400"
    >
        {{ __('encounters.referral_layout.preview_referrals') }}
    </p>
    <x-tables.index
        :columns="[
            ['label' => __('referrals.service_code_name'), 'class' => 'w-[40%]'],
            ['label' => __('referrals.quantity'), 'class' => 'w-[13%]'],
            ['label' => __('referrals.category'), 'class' => 'w-[20%]'],
            ['label' => __('referrals.status'), 'class' => 'w-[20%]'],
            ['label' => __('forms.action'), 'class' => 'w-[7%] text-center'],
        ]"
        table-class="min-w-0! border-b-4 border-gray-200 dark:border-gray-600"
    >
        <template x-for="item in items" :key="item.id">
            <tr :data-preview-referral="item.id">
                <td
                    class="index-table-td-primary"
                    x-text="
                        [item.service.code, item.service.name]
                            .filter(Boolean)
                            .join(' - ')
                    "
                ></td>
                <td
                    class="whitespace-nowrap"
                    x-text="item.form.quantity + ' ' + (item.quantityUnitLabel || item.form.quantity_unit || @js(__('referrals.pcs')))"
                ></td>
                <td
                    x-text="item.categoryLabel || item.form.category"
                ></td>
                <td>
                    <span
                        class="badge-green"
                        >{{ __('referrals.ready_to_sign') }}</span
                    >
                </td>
                <td class="text-center">
                    <x-patient.record-actions>
                        <button
                            type="button"
                            @click="
                                editItem(item.id);
                                close();
                            "
                            class="dropdown-item"
                        >
                            @icon ('edit', 'w-5 h-5')
                            {{ __('forms.edit') }}
                        </button>
                        <button
                            type="button"
                            @click="
                                removeItem(item.id);
                                close();
                            "
                            class="dropdown-item dropdown-delete text-red-600! dark:text-red-400!"
                        >
                            @icon ('trash', 'w-5 h-5')
                            {{ __('forms.delete') }}
                        </button>
                    </x-patient.record-actions>
                </td>
            </tr>
        </template>
        <tr x-show="!items.length">
            <td colspan="5">
                {{ __('forms.nothing_found') }}
            </td>
        </tr>
    </x-tables.index>
    <button
        type="button"
        @click="newItem()"
        class="item-add flex! mt-4 w-fit text-left"
    >
        {{ __('referrals.add_referral') }}
    </button>
    <div class="form-group mt-10 max-w-md">
        <label
            for="referralPreviewInformMethod"
            class="mb-1 block text-xs text-gray-500 dark:text-gray-400"
        >
            {{ __('referrals.inform_patient') }}
        </label>
        <x-forms.listbox :is-clearable="true">
            <select
                id="referralPreviewInformMethod"
                x-model="informMethod"
                @change="prototypeSaved = false"
                class="input-select peer w-full"
            >
                <option value="sms">{{ __('referrals.via_sms') }}</option>
                <option value="none">
                    {{ __('encounters.referral_layout.without_notification') }}
                </option>
            </select>
        </x-forms.listbox>
    </div>
    <div class="mt-6 flex flex-wrap items-center gap-3">
        <button
            type="button"
            @click="discard()"
            class="button-primary-outline-red"
        >
            {{ __('forms.delete') }}
        </button>
        <button
            type="button"
            @click="persist(true)"
            class="button-primary-outline inline-flex items-center gap-2"
        >
            @icon ('file-text', 'h-4 w-4')
            {{ __('forms.save') }}
        </button>
        <button type="button" @click="openSignature()" class="button-primary">
            {{ __('referrals.sign_referral') }}
        </button>
        <span
            x-show="prototypeSaved"
            x-cloak
            role="status"
            class="text-sm text-gray-500 dark:text-gray-300"
            >{{ __('encounters.referral_layout.preview_saved') }}</span
        >
    </div>
</div>
