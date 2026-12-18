@use('App\Enums\Person\AuthenticationMethod')
@use('Carbon\CarbonImmutable')

<x-dialog-drawer x-model="showMergeAuthDrawer" onCloseClick="showMergeAuthDrawer = false" maxWidth="4/5">
    <x-slot name="title">{{ __('patients.authentication_methods') }}</x-slot>

    <div class="mt-8 space-y-4">
        @forelse ($authMethods as $authMethod)
            @php
                $type = AuthenticationMethod::from($authMethod['type']);
                // A method without an end date is active
                $isActive = empty($authMethod['ehealthEndedAt'])
                    || CarbonImmutable::parse($authMethod['ehealthEndedAt'])->isFuture();
                $confidant = $authMethod['confidantPerson'] ?? [];

                // Phone numbers, tax id, UNZR and document numbers come masked from eHealth
                $details = [
                    [__('forms.phone_number'), $authMethod['phoneNumber'] ?? null],
                    [__('patients.authentication_method_name'), $authMethod['alias'] ?? null],
                    [__('patients.ended_at'), convertToAppDateFormat($authMethod['ehealthEndedAt'] ?? null)],
                    [__('patients.confidant_full_name'), $confidant['name'] ?? null],
                    [__('forms.rnokpp'), $confidant['taxId'] ?? null],
                    [__('patients.unzr'), $confidant['unzr'] ?? null],
                ];

                foreach ($confidant['documentsPerson'] ?? [] as $document) {
                    $details[] = [
                        $this->dictionaries['DOCUMENT_TYPE'][$document['type']] ?? $document['type'],
                        $document['number'] ?? null,
                    ];
                }

                $details[] = [__('forms.phone_number'), $confidant['phones']['number'] ?? null];
            @endphp

            <div
                wire:key="auth-method-{{ $authMethod['uuid'] }}"
                class="fieldset flex items-start justify-between gap-4 rounded-xl border border-gray-200 bg-gray-50/50 p-6 dark:border-gray-700 dark:bg-gray-800/50"
            >
                <div class="space-y-4">
                    <h4 class="text-lg font-bold text-gray-900 dark:text-white">
                        {{ $type === AuthenticationMethod::NA ? __('forms.patient_has_no_auth_methods') : $type->label() }}
                    </h4>

                    @foreach ($details as [$label, $value])
                        @continue(blank($value))

                        <div wire:key="auth-method-{{ $authMethod['uuid'] }}-detail-{{ $loop->index }}">
                            <p class="text-sm font-medium text-gray-400 dark:text-gray-500">{{ $label }}</p>
                            <p class="mt-1 text-base font-semibold text-gray-900 dark:text-gray-100">{{ $value }}</p>
                        </div>
                    @endforeach
                </div>

                @if ($type !== AuthenticationMethod::NA)
                    <button
                        type="button"
                        class="button-primary"
                        @disabled(!$isActive)
                        @click="$wire.create('{{ $authMethod['uuid'] }}').then(() => {
                            if (Object.keys($wire.mergeRequest).length) {
                                $wire.$parent.$refresh();
                                currentMethod = '{{ $authMethod['type'] }}';
                                showMergeAuthDrawer = false;
                                showMergeConfirmationDrawer = true;
                            }
                        })"
                    >
                        {{ __('forms.select') }}
                    </button>
                @endif
            </div>
        @empty
            <p class="font-semibold text-gray-900 dark:text-white">{{ __('forms.patient_has_no_auth_methods') }}</p>
        @endforelse
    </div>

    <div class="mt-8 flex gap-3">
        <button
            class="button-minor"
            type="button"
            @click="
                showMergeAuthDrawer = false;
                showMergePatientDrawer = true;
            "
        >
            {{ __('forms.back') }}
        </button>
    </div>
</x-dialog-drawer>
