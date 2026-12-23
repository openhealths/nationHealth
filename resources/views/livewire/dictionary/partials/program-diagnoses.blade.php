{{--
    Diagnoses allowed by the selected program, for the program details of a page with `selectedProgram` in Alpine.
    A program may allow thousands of codes, so the list is loaded on the first opening and shown in parts.
--}}
<div
    data-url="{{ route('dictionaries.medical-programs.diagnoses', [legalEntity()]) }}"
    data-icd10-label="{{ __('dictionaries.code_systems.eHealth/ICD10_AM/condition_codes') }}"
    data-icpc2-label="{{ __('dictionaries.code_systems.eHealth/ICPC2/condition_codes') }}"
    data-limit-notice="{{ __('dictionaries.program_diagnoses.limit_notice') }}"
    x-data="{
        open: false,
        loading: false,
        failed: false,
        diagnoses: null,
        search: '',
        limit: 100,

        init() {
            this.$watch('selectedProgramId', () => {
                this.open = false;
                this.loading = false;
                this.failed = false;
                this.diagnoses = null;
                this.search = '';
            });
        },

        get restricted() {
            const settings = this.selectedProgram?.medical_program_settings;

            return Boolean(settings?.conditions_icd10_am_allowed?.length || settings?.conditions_icpc2_allowed?.length);
        },

        get groups() {
            const term = this.search.trim().toLocaleLowerCase('uk');

            return ['icd10', 'icpc2']
                .filter((system) => this.diagnoses?.[system].length)
                .map((system) => ({
                    system,
                    label: this.$root.dataset[`${system}Label`],
                    items: this.diagnoses[system].filter((item) =>
                        `${item.code} ${item.name}`.toLocaleLowerCase('uk').includes(term),
                    ),
                }));
        },

        limitNotice(total) {
            return this.$root.dataset.limitNotice.replace(':shown', this.limit).replace(':total', total);
        },

        async toggle() {
            this.open = ! this.open;

            if (! this.open || this.diagnoses || this.loading) {
                return;
            }

            const programId = this.selectedProgram.id;
            this.loading = true;
            this.failed = false;

            const response = await fetch(`${this.$root.dataset.url}?program=${programId}`, {
                headers: { Accept: 'application/json' },
            }).catch(() => null);
            const diagnoses = response?.ok ? await response.json().catch(() => null) : null;

            // Another program may have been chosen while the list was loading
            if (this.selectedProgram?.id !== programId) {
                return;
            }

            this.diagnoses = diagnoses;
            this.failed = diagnoses === null;
            this.loading = false;
        },
    }"
>
    <p>
        <span class="font-semibold">{{ __('dictionaries.program_diagnoses.title') }}:</span>
        <span x-show="! restricted">{{ __('dictionaries.program_diagnoses.unrestricted') }}</span>
        <button
            type="button"
            class="cursor-pointer text-blue-600 hover:underline dark:text-blue-400"
            x-show="restricted"
            @click="toggle()"
        >
            <span x-show="! open">{{ __('dictionaries.program_diagnoses.show') }}</span>
            <span x-show="open" x-cloak>{{ __('dictionaries.program_diagnoses.hide') }}</span>
        </button>
    </p>

    <div x-show="open" x-cloak class="mt-3 space-y-4">
        <input
            type="text"
            class="peer input w-full"
            placeholder="{{ __('dictionaries.program_diagnoses.search_placeholder') }}"
            aria-label="{{ __('dictionaries.program_diagnoses.search_placeholder') }}"
            x-model.debounce.250ms="search"
        />

        <p x-show="loading">{{ __('forms.loading') }}</p>
        <p x-show="failed" class="text-error">{{ __('dictionaries.program_diagnoses.load_failed') }}</p>

        <template x-for="group in groups" :key="group.system">
            <div>
                <h3 class="font-semibold" x-text="group.label"></h3>
                <ul class="mt-2 max-h-80 space-y-1 overflow-y-auto rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-600">
                    <template x-for="item in group.items.slice(0, limit)" :key="item.code">
                        <li x-text="item.name ? `${item.code} - ${item.name}` : item.code"></li>
                    </template>
                    <li x-show="group.items.length === 0">{{ __('forms.nothing_found') }}</li>
                </ul>
                <p
                    class="mt-1 text-xs text-gray-500 dark:text-gray-400"
                    x-show="group.items.length > limit"
                    x-text="limitNotice(group.items.length)"
                ></p>
            </div>
        </template>
    </div>
</div>
