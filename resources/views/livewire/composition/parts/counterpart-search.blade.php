@php
    $baby = $newborn && $this->needsNewborn;
    $role = $baby ? 'newborn' : ($newborn ? 'mother' : 'caregiver');
    $action = 'select' . ucfirst($role);
    $prefix = $newborn ? $labels . '.' : 'compositions.';
@endphp
<div wire:key="search-{{ $role }}" x-data="{ open: $wire.entangle('showCounterpartSearch').live }">
    <x-dialog-drawer x-model="open" onCloseClick="open = false" maxWidth="4/5" noTeleport overlayWidth="100%">
        <x-slot name="title">
            <span class="flex items-center justify-between gap-4">
                {{ __('compositions.wizard.choose_' . $role) }}
                <button type="button" class="button-minor" @click="open = false">{{ __('forms.close') }}</button>
            </span>
        </x-slot>
        @if ($showCounterpartSearch)
            @can('viewAny', $baby ? \App\Models\Preperson::class : \App\Models\Person\Person::class)
                @error('caregiver')
                    <p class="text-error mb-4" role="alert">{{ $message }}</p>
                @enderror
                @if (!$newborn && $this->representatives->isNotEmpty())
                    @include('livewire.composition.parts.representatives')
                @endif
                @unless ($baby)
                    <livewire:person.person-picker
                        :legal-entity="legalEntity()"
                        @person-selected="{{ $action }}($event.detail.id)"
                        :key="'person-picker-' . $role"
                    />
                @endunless
                <form wire:submit="searchCounterpart" class="my-10 space-y-5">
                    <h3 class="font-semibold text-gray-900 dark:text-white">
                        {{ __('compositions.wizard.quick_search') }}
                    </h3>
                    <div class="flex max-w-2xl flex-wrap items-center gap-4">
                        <div class="form-group group w-full sm:flex-1">
                            <input
                                wire:model="counterpartQuery"
                                type="text"
                                id="counterpartQuery"
                                class="peer input w-full"
                                placeholder=" "
                                required
                            />
                            <label for="counterpartQuery" class="label">{{ __($prefix . $role . '_search') }}</label>
                        </div>
                        <x-buttons.search />
                    </div>
                    @forelse ($this->counterpartMatches as $match)
                        <div
                            class="record-inner-card flex flex-wrap items-center justify-between gap-3"
                            wire:key="{{ $action }}-{{ $match->id }}"
                        >
                            <div class="record-inner-value wrap-anywhere">
                                {{ $match->fullName }} · {{ $match->uuid }}
                            </div>
                            <button
                                type="button"
                                wire:click="{{ $action }}({{ $match->id }})"
                                wire:loading.attr="disabled"
                                class="button-primary"
                            >
                                {{ __('forms.select') }}
                            </button>
                        </div>
                    @empty
                        @if ($counterpartSearchTerm !== '')
                            <x-nothing-found :description="__($prefix . 'no_' . $role)" />
                        @endif
                    @endforelse
                </form>
            @else
                <p class="text-error">{{ __('patients.policy.view_any') }}</p>
            @endcan
        @endif
    </x-dialog-drawer>
</div>
