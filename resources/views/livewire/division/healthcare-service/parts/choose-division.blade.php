@use('App\Enums\Status')

@php
    $activeDivisions = collect($divisions)->where('status', Status::ACTIVE->value)->map(static fn (array $division): array => [
        'id' => $division['id'],
        'label' => __('healthcare-services.for_division', ['name' => $division['name']]),
        'url' => route('healthcare-services.create', [legalEntity(), $division['id']]),
    ])->values();
@endphp

<div
    class="relative"
    x-data="{
        open: false,
        search: '',
        selected: '',
        divisions: @js($activeDivisions),

        get matches() {
            return this.divisions.filter(division => division.label.toLocaleLowerCase('uk').includes(this.search.trim().toLocaleLowerCase('uk')));
        },

        get selectedMatch() {
            return this.matches.find(division => division.url === this.selected);
        },

        close() {
            this.open = false;
            this.search = '';
            this.selected = '';
        }
    }"
    @click.outside="close()"
    @keydown.escape.prevent.stop="close(); $refs.trigger.focus()"
>
    <button
        type="button"
        x-ref="trigger"
        @click="open ? close() : (open = true, $nextTick(() => $refs.search.focus()))"
        :aria-expanded="open"
        class="button-primary gap-2"
    >
        @icon('plus', 'size-4')
        {{ __('healthcare-services.add') }}
    </button>

    <div :hidden="!open" x-cloak class="dropdown-menu left-0 w-64 max-w-[calc(100vw-2rem)] p-3">
        <input
            type="search"
            x-model="search"
            x-ref="search"
            class="default-input"
            aria-label="{{ __('forms.search') }}"
            placeholder="{{ __('forms.search') }}"
        />
        <div class="my-2 max-h-56 overflow-y-auto">
            <template x-for="division in matches" :key="division.id">
                <label class="dropdown-item">
                    <input type="radio" name="createDivision" x-model="selected" :value="division.url" />
                    <span x-text="division.label"></span>
                </label>
            </template>
            <p x-show="!matches.length" class="p-2 text-sm">
                {{ __('forms.nothing_found') }}
            </p>
        </div>
        <button type="button" class="button-primary" :disabled="!selectedMatch" @click="if (selectedMatch) window.location.assign(selectedMatch.url)">
            {{ __('healthcare-services.create_service') }}
        </button>
    </div>
</div>
