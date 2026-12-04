@use('App\Enums\Status')

@php
    $divisionOptions = legalEntity()->divisions
        ->filter(static fn ($division) => $division->status === Status::ACTIVE && filled($division->uuid))
        ->map(static fn ($division) => [
            'id' => $division->uuid,
            'name' => $division->name,
            'label' => __('healthcare-services.for_division', ['name' => $division->name]),
            'url' => isset($fieldId) ? null : route('healthcare-services.create', [legalEntity(), $division]),
        ])->values()->all();
@endphp

<div
    @class(['relative', 'form-group group' => isset($fieldId)])
    @isset($fieldId) :class="{ 'z-50!': open }" @endisset
    x-data="{
        open: false,
        search: '',
        divisions: @js($divisionOptions),
        @unless (isset($fieldId))
            selected: [],
        @endunless

        @isset($fieldId)
            init() {
                if (this.selected !== null) return;

                const requested = new URLSearchParams(window.location.hash.slice(1)).getAll('division');
                const available = this.divisions.map(item => item.id);
                this.selected = [...new Set(requested)].filter(id => available.includes(id));
                if (!this.selected.length && available.includes(@js($form->divisionId))) {
                    this.selected = [@js($form->divisionId)];
                }
            },
        @else
            openForm() {
                const first = this.divisions.find(item => item.id === this.selected[0]);
                if (!first?.url) return;

                const url = new URL(first.url);
                if (this.selected.length > 1) {
                    url.hash = new URLSearchParams(this.selected.map(id => ['division', id])).toString();
                }
                window.location.assign(url);
            },
        @endisset

        get hasMatches() {
            return this.divisions.some(item => this.matchesSearch(item.label));
        },

        matchesSearch(label) {
            return label.toLocaleLowerCase('uk').includes(this.search.trim().toLocaleLowerCase('uk'));
        },

        get selectionLabel() {
            return this.divisions.filter(item => this.selected.includes(item.id)).map(item => item.name).join(', ');
        },

        close() {
            this.open = false;
            this.search = '';
        }
    }"
    x-id="['division-picker']"
    @click.outside="close()"
    @keydown.escape.prevent.stop="close(); $refs.trigger.focus()"
>
    @isset($fieldId)
        <div class="relative">
            <button
                type="button"
                id="{{ $fieldId }}"
                x-ref="trigger"
                @click="open ? close() : (open = true, $nextTick(() => $refs.search.focus()))"
                :aria-expanded="open"
                :aria-controls="$id('division-picker')"
                aria-labelledby="{{ $fieldId }}Label {{ $fieldId }}Value"
                @if ($errors->has('form.divisionId')) aria-describedby="{{ $fieldId }}Error" @endif
                @class([
                    'input cursor-pointer pe-8 text-start',
                    'input-error' => $errors->has('form.divisionId'),
                ])
            >
                <span id="{{ $fieldId }}Value" x-text="selectionLabel || @js(__('forms.select'))">
                    {{ $divisionName ?? __('forms.select') }}
                </span>
                <span aria-hidden="true" class="absolute end-3 top-1/2 size-2 -translate-y-1/2 rotate-45 border-e-2 border-b-2 border-gray-500 dark:border-gray-400"></span>
            </button>
            <label id="{{ $fieldId }}Label" for="{{ $fieldId }}" class="label">
                {{ __('forms.division_name') }}<span aria-hidden="true"> *</span>
            </label>
        </div>
    @else
        <button
            type="button"
            x-ref="trigger"
            @click="open ? close() : (open = true, $nextTick(() => $refs.search.focus()))"
            :aria-expanded="open"
            :aria-controls="$id('division-picker')"
            class="button-primary gap-2"
        >
            @icon('plus', 'size-4')
            {{ __('healthcare-services.add') }}
        </button>
    @endisset

    <template x-if="open">
        <div
            :id="$id('division-picker')"
            @if (isset($fieldId))
                x-anchor.bottom-end.offset.4="$refs.trigger"
            @else
                x-anchor.bottom-start.offset.4="$refs.trigger"
            @endif
            class="dropdown-menu mt-0! w-80 max-w-[calc(100vw-2rem)]"
        >
            <div class="p-4">
                <div class="relative">
                    @icon('search', 'pointer-events-none absolute start-3 top-1/2 size-5 -translate-y-1/2 text-blue-600 dark:text-blue-400')
                    <input
                        type="search"
                        x-model="search"
                        x-ref="search"
                        class="h-9 w-full rounded-lg border border-blue-400 bg-white ps-10 pe-3 text-sm text-gray-900 focus:border-blue-600 focus:ring-blue-600 dark:bg-gray-700 dark:text-white"
                        aria-label="{{ __('forms.division_search') }}"
                        placeholder="{{ __('healthcare-services.service_search') }}"
                    />
                </div>

                <div
                    role="group"
                    aria-label="{{ __('forms.division_name') }}"
                    class="custom-scrollbar my-2 max-h-40 overflow-y-auto overscroll-contain"
                >
                    @foreach ($divisionOptions as $option)
                        <label
                            x-show="matchesSearch($el.textContent.trim())"
                            class="relative flex h-10 cursor-pointer items-center gap-2 rounded-md pe-1 text-sm text-gray-900 hover:bg-gray-50 dark:text-white dark:hover:bg-gray-600"
                        >
                            <input
                                type="checkbox"
                                x-model="selected"
                                value="{{ $option['id'] }}"
                                class="peer sr-only"
                            />
                            <span
                                aria-hidden="true"
                                class="flex size-5 shrink-0 items-center justify-center rounded-md border border-blue-300 text-transparent peer-checked:border-blue-700 peer-checked:bg-blue-700 peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-blue-400 dark:border-blue-400"
                            >
                                @icon('check', 'size-4')
                            </span>
                            <span class="line-clamp-2 leading-5" title="{{ $option['label'] }}">
                                {{ $option['label'] }}
                            </span>
                        </label>
                    @endforeach
                </div>
                <p x-show="!hasMatches" class="mb-2 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('forms.nothing_found') }}
                </p>

                @unless (isset($fieldId))
                    <button
                        type="button"
                        class="button-primary"
                        :disabled="selected.length === 0"
                        @click="openForm()"
                    >
                        {{ __('healthcare-services.create_service') }}
                    </button>
                @endunless
            </div>
        </div>
    </template>
    @isset($fieldId)
        <template x-for="id in selected" :key="id">
            <input type="hidden" name="division_ids[]" :value="id" />
        </template>
        @error('form.divisionId')
            <p id="{{ $fieldId }}Error" class="text-error">
                {{ $message }}
            </p>
        @enderror
    @endisset
</div>
