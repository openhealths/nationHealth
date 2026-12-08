@props(['modelPath', 'dictionaryName', 'options' => null, 'isClearable' => false])

<div
    @class(['select2-clearable relative grid' => $isClearable])
    x-data="selectComponent('{{ $dictionaryName }}', '{{ $modelPath }}', {{ $options ? '() => ('.$options.')' : 'null' }}, @js($isClearable))"
    x-modelable="selected"
    x-model="{{ $modelPath }}"
    @click.away.capture="hideOptions"
    @keydown.escape="
        if (optionsVisible && ! $event.isComposing && $event.keyCode !== 229) {
            $event.preventDefault();
            $event.stopPropagation();
            hideOptions();
        }
    "
    x-cloak
>
    <input
        class="{{ $attributes->get('class', 'input-modal') }}"
        {{ $attributes->except(['class', 'id']) }}
        type="search"
        placeholder="{{ __('forms.type_to_search') }}"
        @if ($isClearable) x-ref="searchInput" @endif
        x-model="search"
        @click="showOptions"
        @keydown.arrow-down.prevent="showOptions"
        @input.debounce.150ms="{{ $isClearable ? 'if (search.trim() && $el === document.activeElement) showOptions()' : 'showOptions' }}"
        @input="if (! $event.target.value.trim()) selected = '';"
        id="{{ $attributes['id'] ?? '' }}"
        autocomplete="off"
        role="combobox"
    />

    @if ($isClearable)
        <span
            x-cloak
            x-show="selected && ! optionsVisible"
            x-text="search"
            aria-hidden="true"
            class="input-modal pointer-events-none relative col-start-1 row-start-1 wrap-break-word"
        ></span>
        <button
            type="button"
            x-cloak
            x-show="selected || search"
            @click="selected = ''; search = ''; hideOptions(); $refs.searchInput.focus()"
            aria-label="{{ __('forms.clear_selection') }}"
            class="dropdown-clear"
        >
            @icon('close', 'size-4')
        </button>
        <span aria-hidden="true" class="dropdown-chevron"></span>
    @endif

    <div class="relative w-full">
        <div
            x-show="optionsVisible"
            x-transition:enter="transition ease-out duration-100"
            x-transition:enter-start="opacity-0 scale-95"
            x-transition:enter-end="opacity-100 scale-100"
            x-transition:leave="transition ease-in duration-75"
            x-transition:leave-start="opacity-100 scale-100"
            x-transition:leave-end="opacity-0 scale-95"
            @class([
                'w-full overflow-y-auto',
                'dropdown-panel max-h-80 py-1' => $isClearable,
                'absolute z-50 grid max-h-60 rounded-md border bg-white p-2 shadow-lg dark:bg-gray-800 dark:text-white' => !$isClearable,
            ])
        >
            <template x-for="(option, index) in paginatedOptions" :key="`${option.value}-${index}`">
                <a
                    @click="selectOption(option)"
                    x-html="highlightedText(option)"
                    @class([
                        'cursor-pointer hover:bg-gray-100',
                        'block px-3 py-2 text-sm dark:hover:bg-gray-600' => $isClearable,
                        'rounded px-2 py-1 dark:hover:bg-gray-700' => !$isClearable,
                    ])
                ></a>
            </template>

            <div
                x-show="filteredOptions.length === 0 && search.length >= 3 && ! isLoading"
                class="px-2 py-1 text-gray-500"
            >
                {{ __('forms.nothing_found') }}
            </div>

            <div x-show="isLoading" class="px-2 py-1 text-gray-500">{{ __('general.loading') }}...</div>

            {{-- Show the 'Show more' button if there are more options --}}
            <div x-show="canLoadMore()" class="px-2 py-1 text-center">
                <button type="button" @click.prevent="loadMore" class="text-sm text-blue-500 hover:text-blue-700">
                    {{ __('general.show_more') }} (<span x-text="remainingCount()"></span> {{ __('general.remain') }})
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    function selectComponent(dictionaryKey, modelPath, optionsSource = null, isClearable = false) {
        return {
            search: '',
            selected: '',
            optionsVisible: false,
            options: [],
            optionsMap: new Map(),
            filteredOptions: [],
            paginatedOptions: [],
            isLoading: false,
            initialized: false,
            currentPage: 0,
            pageSize: 50,
            maxResults: 200,

            highlightCache: new Map(),
            lastSearchTerm: '',

            getDisplayText(option) {
                if (dictionaryKey === 'SPECIALITY_TYPE') {
                    return option.label;
                }
                return `[${option.code ?? option.value}] – ${option.label}`;
            },

            init() {
                this.watchSelected();
                this.$watch(
                    'search',
                    Alpine.debounce(() => this.filterOptions(), 150),
                );
                // Defer heavy processing to avoid blocking the initial render
                setTimeout(() => this.initializeOptions(), 0);

                // Prevent dropdown clipping
                this.$watch('optionsVisible', (visible) => {
                    const option = isClearable && this.optionsMap.get(this.selected);
                    if (option) {
                        const label = this.getDisplayText(option);
                        if (visible && this.search === label) {
                            this.search = '';
                            this.filterOptions();
                        } else if (! visible) {
                            this.search = label;
                        }
                    }

                    const formGroup = this.$el.closest('.form-group');
                    if (formGroup) {
                        if (visible) {
                            formGroup.classList.add('!z-30');
                        } else {
                            formGroup.classList.remove('!z-30');
                        }
                    }
                });
            },

            initializeOptions() {
                if (this.initialized) return;

                this.isLoading = true;

                try {
                    const rawData = this.$wire.dictionaries?.[dictionaryKey] ?? this.$store[dictionaryKey] ?? {};

                    if (optionsSource) {
                        this.setExplicitOptions(optionsSource());

                        this.$watch(optionsSource, (options) => this.setExplicitOptions(options));
                    } else if (dictionaryKey === 'eHealth/LOINC/observation_codes') {
                        const allowedCodes = this.$wire.observationLoincCodeMap?.laboratory;
                        if (allowedCodes !== undefined) {
                            const allowedSet = new Set(allowedCodes);
                            this.options = Object.entries(rawData)
                                .filter(([value]) => allowedSet.has(value))
                                .map(([value, label]) => this.makeOption(value, label));
                        } else {
                            this.options = Object.entries(rawData).map(([value, label]) =>
                                this.makeOption(value, label),
                            );
                        }
                    } else if (dictionaryKey === 'eHealth/ICPC2/condition_codes') {
                        const allowedCodes =
                            this.$wire.allowedConditionCodesBySystem?.['eHealth/ICPC2/condition_codes'];
                        if (allowedCodes !== undefined) {
                            const allowedSet = new Set(allowedCodes);
                            this.options = Object.entries(rawData)
                                .filter(([value]) => allowedSet.has(value))
                                .map(([value, label]) => this.makeOption(value, label));
                        } else {
                            this.options = Object.entries(rawData).map(([value, label]) =>
                                this.makeOption(value, label),
                            );
                        }
                    } else if (dictionaryKey === 'eHealth/ICF/classifiers') {
                        this.updateIcfOptions(rawData);
                        this.$watch('modalObservation.categoryCode', () => {
                            this.updateIcfOptions(rawData);
                        });
                    } else if (dictionaryKey === 'custom/services') {
                        const rootPath = modelPath.split('.')[0];
                        const isModalProcedure = rootPath === 'modalProcedure';
                        const isModalDiagnosticReport = rootPath === 'modalDiagnosticReport';
                        const categoryPath =
                            isModalProcedure || isModalDiagnosticReport
                                ? `${rootPath}.categoryCode`
                                : `${rootPath}.category[0].coding[0].code`;

                        const setServiceOptions = (categoryCode) => {
                            const selectedCategory = categoryCode ?? '';

                            this.options = Object.values(rawData)
                                .filter((service) => {
                                    if (!selectedCategory) {
                                        return false;
                                    }

                                    return (service.category ?? '') === selectedCategory;
                                })
                                .map((service) => ({
                                    value: service.id,
                                    code: service.code,
                                    label: service.name,
                                    searchText: `${service.name ?? ''} ${service.code ?? ''}`.toLowerCase(),
                                }));

                            this.buildOptionsMap();

                            const selectedOption = this.optionsMap.get(this.selected);

                            if (selectedOption) {
                                this.search = this.getDisplayText(selectedOption);
                            } else if (this.selected) {
                                this.selected = '';
                                this.search = '';
                            }

                            this.filterOptions();
                        };

                        const currentCategoryCode =
                            isModalProcedure || isModalDiagnosticReport
                                ? this[rootPath]?.categoryCode
                                : this[rootPath]?.category?.[0]?.coding?.[0]?.code;

                        setServiceOptions(currentCategoryCode);

                        this.$watch(categoryPath, (newCode, oldCode) => {
                            setServiceOptions(newCode);

                            if (oldCode !== undefined && newCode !== oldCode && !this.optionsMap.has(this.selected)) {
                                this.selected = '';
                                this.search = '';
                            }
                        });
                    } else {
                        this.options = Object.entries(rawData).map(([value, label]) => this.makeOption(value, label));
                    }

                    this.buildOptionsMap();

                    // Restore display text if selected was set before optionsMap was built
                    if (this.selected && !this.search) {
                        const opt = this.optionsMap.get(this.selected);
                        if (opt) {
                            this.search = this.getDisplayText(opt);
                        }
                    }

                    this.initialized = true;

                    // Initialize filtered options
                    this.filterOptions();
                } finally {
                    this.isLoading = false;
                }
            },

            makeOption(value, label) {
                return {
                    value,
                    label,
                    searchText: `${label} ${value}`.toLowerCase(),
                };
            },

            setExplicitOptions(rawData) {
                this.options = Object.entries(rawData ?? {}).map(([value, label]) => this.makeOption(value, label));
                this.buildOptionsMap();
                if (this.selected) {
                    const label =
                        rawData?.[this.selected] ??
                        this.$wire.dictionaries?.[dictionaryKey]?.[this.selected] ??
                        this.selected;
                    this.search = this.getDisplayText(this.makeOption(this.selected, label));
                }
                this.filterOptions();
            },

            buildOptionsMap() {
                this.optionsMap = new Map(this.options.map((opt) => [opt.value, opt]));
            },

            updateIcfOptions(rawData) {
                const categoryCode = this.modalObservation?.categoryCode;
                const prefixMap = {
                    functions: 'b',
                    structures: 's',
                    activities: 'd',
                    environmental: 'e',
                };
                const prefix = prefixMap[categoryCode] ?? null;

                this.options = Object.entries(rawData)
                    .filter(([key]) => !prefix || key.startsWith(prefix))
                    .map(([value, label]) => this.makeOption(value, label));

                this.buildOptionsMap();
                this.filterOptions();
            },

            filterOptions() {
                const searchTerm = this.search.toLowerCase().trim();
                this.currentPage = 0;
                this.clearHighlightCache();

                if (!searchTerm || searchTerm.length < 3) {
                    this.filteredOptions = this.options;
                    this.updatePaginatedOptions();
                    return;
                }

                const results = [];
                const opts = this.options;

                for (let i = 0, len = opts.length; i < len; i++) {
                    if (opts[i].searchText.includes(searchTerm)) {
                        results.push(opts[i]);
                        if (results.length >= this.maxResults) break;
                    }
                }

                this.filteredOptions = results;
                this.updatePaginatedOptions();
            },

            updatePaginatedOptions() {
                const endIndex = (this.currentPage + 1) * this.pageSize;
                this.paginatedOptions = this.filteredOptions.slice(0, endIndex);
            },

            loadMore() {
                this.currentPage++;
                this.updatePaginatedOptions();
            },

            canLoadMore() {
                return this.paginatedOptions.length < this.filteredOptions.length;
            },

            remainingCount() {
                return this.filteredOptions.length - this.paginatedOptions.length;
            },

            showOptions() {
                this.optionsVisible = true;
            },

            hideOptions() {
                this.optionsVisible = false;
                this.currentPage = 0;
            },

            selectOption(option) {
                this.selected = option.value;
                this.search = this.getDisplayText(option);
                this.hideOptions();
            },

            highlightedText(option) {
                const text = this.getDisplayText(option);
                const searchTerm = this.search.toLowerCase().trim();

                if (!searchTerm) return text;

                const cacheKey = `${text}-${searchTerm}`;

                if (this.highlightCache.has(cacheKey)) {
                    return this.highlightCache.get(cacheKey);
                }

                const escaped = searchTerm.replace(/[-/\\^$*+?.()|[\]{}]/g, '\\$&');
                const re = new RegExp(escaped, 'gi');
                const highlighted = text.replace(
                    re,
                    (match) => `<span class='bg-purple-300 dark:bg-purple-600'>${match}</span>`,
                );

                // Limiting cache size
                if (this.highlightCache.size > 200) {
                    this.highlightCache.clear();
                }

                this.highlightCache.set(cacheKey, highlighted);
                return highlighted;
            },

            clearHighlightCache() {
                if (this.lastSearchTerm !== this.search) {
                    this.highlightCache.clear();
                    this.lastSearchTerm = this.search;
                }
            },

            watchSelected() {
                this.$watch('selected', (value) => {
                    if (!value) {
                        this.search = '';
                        return;
                    }

                    const opt = this.optionsMap.get(value);

                    if (opt) {
                        this.search = this.getDisplayText(opt);
                    }
                });
            },
        };
    }
</script>
