@use('App\Models\Person\PersonRequest')
@use('App\Livewire\Person\PersonUpdate')

<div x-data="{ patientType: $wire.entangle('patientType') }">
    <x-header-navigation class="breadcrumb-form">
        <x-slot name="titleMarker">
            <x-ehealth-marker scope="mixed" />
        </x-slot>
        <x-slot name="title">
            {{ $this instanceof PersonUpdate ? __('patients.update_patient') : __('patients.add_patient') }}
        </x-slot>
    </x-header-navigation>

    @if ($viewState === 'default')
        <section wire:key="{{ $viewState }}" class="section-form shift-content">
            <form class="form" wire:key="patient-form-{{ $formKey }}" novalidate>
                @include('livewire.person.parts.patient-type')

                @if (!$this instanceof PersonUpdate)
                    <div x-show="patientType === 'preperson'" x-cloak>
                        <livewire:preperson.preperson-create :key="'preperson-create'" />
                    </div>
                @endif

                <div x-show="patientType === 'person'" x-cloak>
                    @include('livewire.person.parts.person')
                    @include('livewire.person.parts.documents')
                    @include('livewire.person.parts.identity')
                    @include('livewire.person.parts.contact-data')
                    @include('livewire.person.parts.addresses')
                    @include('livewire.person.parts.emergency-contact')
                    @include('livewire.person.parts.incapacitated')
                    @if (!$this instanceof PersonUpdate)
                        @include('livewire.person.parts.authentication-methods')
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-4">
                    @if ($this instanceof PersonUpdate)
                        <a href="{{ route('persons.index', [legalEntity()]) }}" class="button-minor">
                            {{ __('forms.back') }}
                        </a>

                        @can('create', PersonRequest::class)
                            <button type="submit" wire:click.prevent="openAuthMethodModal" class="button-primary">
                                {{ __('forms.update_data') }}
                            </button>
                        @endcan
                    @else
                        @can('create', PersonRequest::class)
                            <div x-show="patientType === 'person'" class="flex flex-wrap items-center gap-4" x-cloak>
                                <button
                                    type="submit"
                                    wire:click.prevent="createLocally"
                                    class="button-primary-outline flex items-center gap-2"
                                >
                                    @icon('archive', 'w-4 h-4')
                                    {{ __('forms.save') }}
                                </button>
                                <button
                                    type="submit"
                                    wire:click.prevent="openInformationMessageModal"
                                    class="button-primary"
                                >
                                    {{ __('forms.create') }}
                                </button>
                            </div>
                        @endcan
                    @endif
                </div>
            </form>
        </section>

    @elseif ($viewState === 'new')
        <section class="section-form shift-content">
            <form class="form">
                @include('livewire.person.parts.sign')
            </form>
        </section>
    @endif

    @if ($showInformationMessageModal)
        @include('livewire.person.parts.modals.information-message')
    @endif

    @if ($this instanceof PersonUpdate && $showAuthMethodModal)
        @include('livewire.person.parts.modals.choose-auth-method')
    @endif

    @if ($showLeafletModal)
        @include('livewire.person.parts.modals.leaflet')
    @endif

    @can('sign', PersonRequest::class)
        <x-signature-modal method="sign" />
    @endcan

    <livewire:components.x-message :key="time()" />
</div>
