<div>
    <x-header-navigation class="breadcrumb-form">
        <x-slot name="title">{{ __('dictionaries.forbidden_group.title') }}</x-slot>

        <x-slot name="navigation">
            <form wire:submit="search" class="flex max-w-sm flex-col gap-4">
                <div class="flex items-center gap-1 font-semibold text-gray-900 dark:text-white">
                    @icon('search-outline', 'w-4.5 h-4.5')
                    <p>{{ __('dictionaries.forbidden_group.search_title') }}</p>
                </div>

                <div class="form-group group w-full">
                    <label for="forbiddenGroup" class="default-label mb-2">
                        {{ __('dictionaries.forbidden_group.group_label') }}
                    </label>

                    <select
                        id="forbiddenGroup"
                        name="forbiddenGroup"
                        class="peer input-select w-full"
                        wire:model="selectedForbiddenGroup"
                    >
                        <option value="" selected>{{ __('forms.select') }}</option>
                        @foreach ($forbiddenGroups as $forbiddenGroup)
                            <option value="{{ $forbiddenGroup['id'] }}">{{ $forbiddenGroup['name'] }}</option>
                        @endforeach
                    </select>

                    @error('selectedForbiddenGroup')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-buttons.search />
                    <button type="button" wire:click="resetFilters" class="button-primary-outline-red">
                        {{ __('forms.reset_all_filters') }}
                    </button>
                </div>
            </form>
        </x-slot>
    </x-header-navigation>

    @nonempty($forbiddenDetails)
        <section class="shift-content mt-6 max-w-7xl pl-3.5">
            <section class="fieldset p-6 sm:p-8">
                <h2 class="mb-4 flex items-center gap-2 text-xl font-semibold">
                    <x-ehealth-marker />
                    {{ $forbiddenDetails['name'] }}
                </h2>

                <div class="space-y-4 text-gray-900 dark:text-gray-100">
                    @foreach (collect($forbiddenDetails['forbidden_group_codes'])->groupBy('system')->sortKeys() as $system => $codes)
                        <div class="space-y-2">
                            <p class="font-semibold">{{ __('dictionaries.code_systems.' . $system) }}</p>
                            @foreach ($codes as $code)
                                <p class="text-base">
                                    <span class="font-semibold">{{ $code['code'] }}</span>
                                    @if (!empty($code['description']))
                                        <span> - {{ $code['description'] }}</span>
                                    @endif
                                </p>
                            @endforeach
                        </div>
                    @endforeach
                </div>

                <hr class="my-2.5 border-gray-200 dark:border-gray-700" />

                <div class="space-y-3 text-gray-900 dark:text-gray-100">
                    <p class="font-semibold">{{ __('dictionaries.forbidden_group.services_list_title') }}</p>
                    <div class="space-y-2">
                        @foreach ($forbiddenDetails['forbidden_group_services'] as $service)
                            <p class="text-base">
                                <span class="font-semibold">{{ $service['code'] }}</span>
                                <span> - {{ $service['name'] }}</span>
                            </p>
                        @endforeach
                    </div>
                </div>
            </section>
        </section>
    @endnonempty

    <livewire:components.x-message :key="time()" />
</div>
