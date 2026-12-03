@use('Illuminate\Support\Facades\Lang')

{{-- Outgoing Referral Form Drawer Overlay --}}
<div
    x-show="showReferralDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    x-cloak
    @click="showReferralDrawer = false"
    class="fixed top-0 right-0 h-screen bg-gray-900/50 pt-20"
    style="z-index: 46; width: calc(80% - 30px)"
></div>

{{-- Outgoing Referral Form Drawer --}}
<div
    id="referral-form-drawer-right"
    x-show="showReferralDrawer"
    x-transition:enter="transition ease-out duration-300"
    x-transition:enter-start="translate-x-full"
    x-transition:enter-end="translate-x-0"
    x-transition:leave="transition ease-in duration-200"
    x-transition:leave-start="translate-x-0"
    x-transition:leave-end="translate-x-full"
    x-cloak
    class="fixed top-0 right-0 h-screen overflow-y-auto bg-white p-4 pt-20 shadow-2xl dark:bg-gray-800"
    style="z-index: 47; width: calc(80% - 60px)"
    tabindex="-1"
>
    <h3 class="modal-header">
        {{
            ($referralForm['kind'] ?? '') === 'device_request'
            ? __('care-plan.issue_device_eprescription_drawer_title')
            : __('care-plan.issue_referral_drawer_title')
        }}
    </h3>

    @if (!empty($referralForm))
        <form wire:submit.prevent="validateReferral">
            {{-- Section 1: Main Reference Data --}}
            <fieldset class="fieldset">
                <legend class="legend">Основні дані</legend>
                <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div class="form-group group">
                        <label class="label">План лікування</label>
                        <input
                            type="text"
                            class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                            value="{{ $carePlan->title }}"
                            disabled
                        />
                    </div>
                    <div class="form-group group">
                        <label class="label">Призначення (Activity)</label>
                        <input
                            type="text"
                            class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                            value="{{ $referralSelectedActivity ? ($referralSelectedActivity['description'] ?? 'Призначення') : '' }}"
                            disabled
                        />
                    </div>
                </div>

                <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div class="form-group group">
                        <label class="label">
                            {{ ($referralForm['kind'] ?? '') === 'device_request' ? 'Медичний виріб (код)' : 'Послуга / Виріб (код)' }}
                        </label>
                        <input
                            type="text"
                            class="input cursor-not-allowed bg-gray-50 font-medium text-gray-900 dark:bg-gray-700 dark:text-white"
                            value="{{ $referralForm['code_label'] ?? $referralForm['code'] }}"
                            disabled
                        />
                    </div>
                    <div class="form-group group">
                        <label class="label">Тип документа</label>
                        <input
                            type="text"
                            class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                            value="{{
                                ($referralForm['kind'] ?? '') === 'service_request'
                                ? __('care-plan.document_type_service_referral')
                                : __('care-plan.document_type_device_eprescription')
                            }}"
                            disabled
                        />
                    </div>
                </div>
            </fieldset>

            {{-- Section 2: Validity and Quantities --}}
            <fieldset class="fieldset">
                <legend class="legend">Термін дії та Кількість</legend>

                <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-3">
                    @foreach (['started_at' => 'start', 'ended_at' => 'end'] as $field => $period)
                        <div class="grid grid-cols-1 gap-6">
                            <div class="form-group">
                                <div class="datepicker-wrapper" wire:key="care-plan-referral-date-{{ $field }}">
                                    <input
                                        type="text"
                                        id="carePlanReferral-{{ $field }}"
                                        wire:model="referralForm.{{ $field }}"
                                        class="datepicker-input with-leading-icon input peer @error('referralForm.'.$field) input-error @enderror"
                                        placeholder="{{ __('referrals.period_fields.date_placeholder') }}"
                                        autocomplete="off"
                                        datepicker-autohide
                                        datepicker-format="{{ frontendDateFormat() }}"
                                        datepicker-min-date="{{ today()->format(config('app.date_format')) }}"
                                    />
                                    <label for="carePlanReferral-{{ $field }}" class="wrapped-label required">
                                        {{ $period === 'start' ? __('forms.start_date') : __('forms.end_date') }}
                                    </label>
                                </div>
                                <x-input-error for="referralForm.{{ $field }}" />
                            </div>
                            <div class="form-group">
                                <input
                                    id="carePlanReferral-{{ $period }}Time"
                                    type="text"
                                    wire:model="referralForm.{{ $period }}_time"
                                    class="timepicker-uk input peer"
                                    autocomplete="off"
                                    placeholder="{{ __('referrals.period_fields.time_placeholder') }}"
                                />
                                <label for="carePlanReferral-{{ $period }}Time" class="label required">
                                    {{ __('referrals.period_fields.'.$period.'_time') }}
                                </label>
                                <x-input-error for="referralForm.{{ $period }}_time" />
                            </div>
                        </div>
                    @endforeach
                    <div class="form-group group">
                        <label class="label">Кількість*</label>
                        <div class="flex gap-2">
                            <input
                                type="number"
                                step="any"
                                min="0.01"
                                class="input peer w-full"
                                wire:model.live="referralForm.quantity"
                            />
                            <span class="inline-flex items-center rounded-r-md border border-l-0 border-gray-300 bg-gray-50 px-3 text-sm text-gray-500 dark:border-gray-600 dark:bg-gray-700">
                                од.
                            </span>
                        </div>
                        @if (($referralForm['kind'] ?? '') === 'device_request' && ($referralDevicePackageQty ?? 0) > 0)
                            <p class="mt-1 text-xs text-gray-500">
                                {{ __('care-plan.device_quantity_packaging', ['count' => $referralDevicePackageQty]) }}
                            </p>
                        @endif
                    </div>
                </div>

                @if ($referralForm['kind'] === 'service_request')
                    <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                        <div class="form-group group">
                            <label class="label">Категорія направлення*</label>
                            @if ($referralServiceType === 'service_group')
                                <x-forms.listbox :is-clearable="true">
                                    <select class="input-select peer" wire:model="referralForm.category">
                                        <option value="">{{ __('forms.select') }}</option>
                                        @foreach ($referralCategoryOptions as $categoryCode => $categoryLabel)
                                            <option value="{{ $categoryCode }}">{{ $categoryLabel }}</option>
                                        @endforeach
                                    </select>
                                </x-forms.listbox>
                                @error('referralForm.category') <p class="text-error">{{ $message }}</p> @enderror
                            @else
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                value="{{ $referralForm['category_label'] ?? $referralForm['category'] }}"
                                disabled
                            />
                            @endif
                        </div>

                        <div class="form-group group">
                            <label class="label">{{ __('care-plan.priority') }}*</label>
                            <x-forms.listbox :is-clearable="true">
                                <select class="input-select peer w-full" wire:model="referralForm.priority">
                                    @foreach ($this->referralPriorityOptions as $code => $description)
                                        <option value="{{ $code }}">{{ $description }}</option>
                                    @endforeach
                                </select>
                            </x-forms.listbox>
                            <x-input-error for="referralForm.priority" />
                        </div>
                    </div>

                    @if (!empty($referralSelectedActivity['program'] ?? null))
                        <div class="form-group group mb-4">
                            <label class="label">Медична програма</label>
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                value="{{ $dictionaries['medical_programs'][$referralSelectedActivity['program']] ?? $referralSelectedActivity['program'] }}"
                                disabled
                            />
                        </div>
                    @endif
                @else
                    <div class="mb-4 grid grid-cols-1 gap-6">
                        <div class="form-group group">
                            <label class="label">{{ __('care-plan.priority') }}*</label>
                            <x-forms.listbox :is-clearable="true">
                                <select class="input-select peer w-full" wire:model="referralForm.priority">
                                    @foreach ($this->referralPriorityOptions as $code => $description)
                                        <option value="{{ $code }}">{{ $description }}</option>
                                    @endforeach
                                </select>
                            </x-forms.listbox>
                            <x-input-error for="referralForm.priority" />
                        </div>
                    </div>
                @endif

                {{-- Warnings --}}
                @if ($referralWarningMessage)
                    <div
                        class="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-gray-800 dark:text-red-400"
                        role="alert"
                    >
                        <div class="flex items-center gap-2">
                            @icon('alert-circle', 'w-5 h-5 text-red-500')
                            <span class="font-bold">Увага!</span>
                        </div>
                        <div class="mt-2">{!! $referralWarningMessage !!}</div>
                    </div>
                @endif

                @if ($referralShowRemainingQtyWarning)
                    <div
                        class="mb-4 rounded-lg border border-yellow-200 bg-yellow-50 p-4 text-sm text-yellow-800 dark:border-yellow-900 dark:bg-gray-800 dark:text-yellow-300"
                        role="alert"
                    >
                        <div class="flex items-center gap-2">
                            @icon('alert-circle', 'w-5 h-5 text-yellow-500')
                            <span class="font-bold">Увага! залишкова кількість</span>
                        </div>
                        <div class="mt-2">
                            Для пацієнта в плані лікування залишалось послуг/виробів в кількості {{ $referralRemainingQty }} од.
                        </div>
                    </div>
                @endif
            </fieldset>

            {{-- Section 3: Extra Info --}}
            <fieldset class="fieldset">
                <legend class="legend">Додаткова інформація</legend>

                <div class="form-group group mb-4">
                    <label class="label">Нотатка / Обґрунтування лікаря</label>
                    <textarea
                        class="block w-full rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder-gray-400 dark:focus:border-blue-500 dark:focus:ring-blue-500"
                        rows="3"
                        placeholder="Вкажіть додаткову інформацію до направлення"
                        wire:model="referralForm.note"
                    ></textarea>
                </div>

                <div class="form-group group mb-4">
                    <label class="label">{{ __('care-plan.referral_patient_instruction') }}</label>
                    <textarea
                        class="block w-full rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder-gray-400 dark:focus:border-blue-500 dark:focus:ring-blue-500"
                        rows="2"
                        placeholder="{{ __('care-plan.referral_patient_instruction_placeholder') }}"
                        wire:model="referralForm.patient_instruction"
                    ></textarea>
                </div>

                @if (!empty($referralAuthMethods))
                    <div class="form-group group mb-4">
                        <label class="label">{{ __('care-plan.referral_inform_with') }}</label>
                        <x-forms.listbox :is-clearable="true">
                            <select class="input-select peer w-full" wire:model="referralForm.inform_with">
                                <option value="">{{ __('forms.select') }}</option>
                                @foreach ($referralAuthMethods as $method)
                                    <option value="{{ $method['raw'] }}">{{ $method['label'] }}</option>
                                @endforeach
                            </select>
                        </x-forms.listbox>
                    </div>
                @endif

                @if (!empty($referralForm['reason_reference']))
                    <div class="form-group group mb-4">
                        <label class="label">{{ __('care-plan.referral_reason_reference') }}</label>
                        <div class="space-y-1 rounded-xl border border-gray-100 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-700/50">
                            @foreach ($referralForm['reason_reference'] as $info)
                                @php
                                    $reasonTypeKey = 'care-plan.reason_reference_types.' . strtolower((string) ($info['type'] ?? ''));
                                    $reasonTypeLabel = Lang::has($reasonTypeKey)
                                        ? __($reasonTypeKey)
                                        : ($info['type'] ?? '');
                                @endphp
                                <div class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-400">
                                    <span class="badge badge-minor">{{ $reasonTypeLabel }}</span>
                                    <span class="text-gray-800 dark:text-gray-200">{{ $info['name'] ?? __('care-plan.ground_name_unavailable') }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (!empty($referralForm['supporting_info']))
                    <div class="form-group group mb-4">
                        <label class="label">{{ __('care-plan.referral_supporting_info') }}</label>
                        <div class="space-y-1 rounded-xl border border-gray-100 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-700/50">
                            @foreach ($referralForm['supporting_info'] as $info)
                                @php
                                    $supportTypeKey = 'care-plan.reason_reference_types.' . strtolower((string) ($info['type'] ?? ''));
                                    $supportTypeLabel = Lang::has($supportTypeKey)
                                        ? __($supportTypeKey)
                                        : ($info['type'] ?? '');
                                @endphp
                                <div class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-400">
                                    <span class="badge badge-minor">{{ $supportTypeLabel }}</span>
                                    <span class="font-mono text-gray-800 dark:text-gray-200">{{ $info['uuid'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </fieldset>

            <div class="mt-6 flex justify-start gap-3">
                <button type="button" class="button-minor" @click="showReferralDrawer = false">
                    {{ __('forms.cancel') }}
                </button>
                @if (($referralForm['kind'] ?? '') === 'service_request')
                    <button
                        type="button"
                        class="button-primary"
                        wire:click="saveReferralDraft"
                        wire:loading.attr="disabled"
                        wire:target="saveReferralDraft,validateReferral"
                        @disabled((bool) $referralWarningMessage)
                    >
                        {{ __('forms.save') }}
                    </button>
                @endif
                <button
                    type="submit"
                    class="button-primary"
                    wire:loading.attr="disabled"
                    wire:target="saveReferralDraft,validateReferral"
                    @if ($referralWarningMessage) disabled class="button-primary cursor-not-allowed opacity-50" @endif
                >
                    {{
                        ($referralForm['kind'] ?? '') === 'device_request'
                        ? __('care-plan.submit_device_eprescription')
                        : __('forms.save_and_sign')
                    }}
                </button>
            </div>
        </form>
    @endif
</div>
