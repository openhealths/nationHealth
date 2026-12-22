{{-- Shared by the referral registry and the encounter, each passes its own action as `submitAction` --}}
<x-modal id="referral-take-into-work-modal" wire:model="showTakeIntoWorkModal" maxWidth="3xl">
    @if ($showTakeIntoWorkModal)
        <form
            wire:key="take-into-work-{{ $takeIntoWorkForm->referralUuid }}"
            wire:submit="{{ $submitAction }}"
            role="dialog"
            aria-modal="true"
            aria-labelledby="referral-take-into-work-title"
            class="bg-white p-6 text-left md:p-8 dark:bg-gray-800"
        >
            <h2 id="referral-take-into-work-title" class="mb-6 text-lg font-bold text-gray-900 dark:text-white">
                {{ __('referrals.modals.take_into_work.title') }}
            </h2>
            <p class="mb-8 text-sm leading-relaxed text-gray-600 dark:text-gray-300">
                {{ __('referrals.modals.take_into_work.description') }}
            </p>
            <div class="form-group group">
                <select
                    id="takeIntoWorkProgram"
                    wire:model="takeIntoWorkForm.programId"
                    class="input-select peer w-full"
                    required
                >
                    <option value="">{{ __('forms.select') }}</option>
                    @foreach ($takeIntoWorkForm->programOptions() as $programId => $name)
                        <option value="{{ $programId }}">{{ $name }}</option>
                    @endforeach
                </select>
                <label for="takeIntoWorkProgram" class="label">
                    {{ __('referrals.modals.take_into_work.program_label') }}
                </label>
                @error('takeIntoWorkForm.programId')
                    <p class="text-error">{{ $message }}</p>
                @enderror
            </div>
            <div class="mt-8 flex flex-wrap items-center justify-start gap-4">
                <button type="button" @click="show = false" class="button-minor">{{ __('forms.cancel') }}</button>
                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="{{ $submitAction }}"
                    class="button-primary"
                >
                    {{ __('referrals.actions.take_in_work') }}
                </button>
            </div>
        </form>
    @endif
</x-modal>
