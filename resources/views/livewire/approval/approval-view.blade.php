<section class="section-form">
    <livewire:components.x-message :key="time()" />
    <div class="flex flex-wrap items-center justify-between gap-4">
        <x-header-navigation
            class="breadcrumb-form min-w-0 flex-1"
            :breadcrumbs="[
                ['label' => __('forms.home'), 'url' => route('dashboard', [legalEntity()])],
                ['label' => __('patients.data_access'), 'url' => route('data-access.index', [legalEntity()])],
                ['label' => __('forms.view_details')]
            ]"
        >
            <x-slot name="titleMarker">
                <x-ehealth-marker />
            </x-slot>
            <x-slot name="title">{{ __('approval.access_details') }}</x-slot>

            <div class="mt-3 ml-0 flex flex-col gap-2 self-start sm:flex-row sm:flex-wrap">
                <x-buttons.sync wire:click="sync" wire:loading.attr="disabled" wire:target="sync" />
            </div>
        </x-header-navigation>
    </div>

    <div class="shift-content mt-8 pl-3.5">
        @foreach ($this->resourceGroups as $group)
            <fieldset class="fieldset mb-8">
                <legend class="legend">{{ $group['title'] }}</legend>

                @forelse ($group['rows'] as $resource)
                    <div @class(['form-row-2', 'mt-4' => !$loop->first])>
                        <div class="form-group group flex flex-col">
                            <span class="label">{{ __('approval.data') }}</span>
                            <div class="input h-auto min-h-10.5 flex-1 py-2.5 text-sm wrap-break-word whitespace-normal">
                                {{ $resource['name'] }}

                                @if ($resource['date'] !== '')
                                    , {{ $resource['date'] }}
                                @endif
                            </div>
                        </div>

                        <div class="form-group group flex flex-col">
                            <span class="label">{{ __('approval.data_id') }}</span>
                            <div class="input h-auto min-h-10.5 flex-1 py-2.5 text-sm wrap-break-word whitespace-normal">
                                {{ $resource['uuid'] }}
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="text-sm text-gray-600 dark:text-gray-300">{{ __('approval.all_records_of_type') }}</div>
                @endforelse
            </fieldset>
        @endforeach

        <fieldset class="fieldset">
            <legend class="legend">{{ __('approval.additional_information') }}</legend>

            <div class="form-row-2">
                <div class="form-group group">
                    <span class="label">{{ __('approval.access_level') }}</span>
                    <div class="input h-auto min-h-10.5 py-2.5 text-sm wrap-break-word whitespace-normal">
                        {{ __('patients.'.$approval->accessLevel) }}
                    </div>
                </div>
                <div class="form-group group">
                    <span class="label">{{ __('approval.is_verified') }}</span>
                    <div class="input h-auto min-h-10.5 py-2.5 text-sm wrap-break-word whitespace-normal">
                        {{ $approval->getAttribute('is_verified') ? __('forms.yes') : __('forms.no') }}
                    </div>
                </div>
            </div>

            <div class="form-row-2 mt-4">
                <div class="form-group group">
                    <span class="label">{{ __('approval.granted_to') }}</span>
                    <div class="input h-auto min-h-10.5 py-2.5 text-sm wrap-break-word whitespace-normal">
                        {{ $approval->grantedTo?->displayValue ?? '-' }}
                    </div>
                </div>
                <div class="form-group group">
                    <span class="label">{{ __('approval.access_author') }}</span>
                    <div class="input h-auto min-h-10.5 py-2.5 text-sm wrap-break-word whitespace-normal">
                        {{ $approval->createdBy?->displayValue ?? '-' }}
                    </div>
                </div>
            </div>

            <div class="form-row-2 mt-4">
                <div class="form-group group">
                    <span class="label">{{ __('approval.access_expires') }}</span>
                    <div class="input flex h-auto min-h-10.5 items-center gap-2 py-2.5 text-sm wrap-break-word whitespace-normal">
                        @if ($approval->expiresAt !== null && !$approval->expiresAt->isFuture())
                            <span class="badge-red rounded-lg"> {{ __('approval.expired_short') }} </span>
                        @else
                            @icon('calendar', 'w-4 h-4 text-gray-400')
                            {{ $approval->expiresAt?->format('d.m.Y') ?? '-' }}
                        @endif
                    </div>
                </div>
                <div class="form-group group">
                    <span class="label">{{ __('forms.patient') }}</span>
                    <div class="input h-auto min-h-10.5 py-2.5 text-sm wrap-break-word whitespace-normal">
                        {{ $this->patient->fullName }}
                        @if ($this->patient->birthDate)
                            {{ $this->patient->birthDate }} р.н.
                        @endif
                    </div>
                </div>
            </div>

            <div class="form-row-2 mt-4">
                <div class="form-group group">
                    <span class="label">{{ __('approval.reason') }}</span>
                    <div class="input h-auto min-h-10.5 py-2.5 text-sm wrap-break-word whitespace-normal">
                        {{ $approval->reason?->value ?? '-' }}
                    </div>
                </div>
            </div>
        </fieldset>

        <div class="mt-8">
            <a href="{{ route('data-access.index', [legalEntity()]) }}" class="button-minor inline-block">
                {{ __('forms.back') }}
            </a>
        </div>
    </div>
</section>
