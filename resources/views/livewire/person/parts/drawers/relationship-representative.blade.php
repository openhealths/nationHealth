@use(App\Enums\Person\Gender)

<fieldset
    class="fieldset min-w-0"
    x-data="{
        get representative() {
            return this.selectedRelationship?.person;
        },

        get identity() {
            return this.representative?.documents?.[0];
        }
    }"
>
    <legend class="legend">
        {{ $heading }}
        <span x-text="representative?.name"></span>
    </legend>

    <p class="mb-5 break-words text-gray-900 dark:text-white">
        {{ __('patients.relationship_request.person_id') }}:
        <span x-text="representative?.uuid || '—'"></span>
    </p>

    <div class="mb-6 flex flex-wrap items-center gap-x-8 gap-y-3 text-sm text-gray-800 dark:text-gray-200">
        <span class="inline-flex items-center gap-2">
            @icon('calendar-outline', 'size-6 shrink-0')
            {{ __('forms.birth_date_abbreviated') }}
            <span x-text="representative?.birthDate || '—'"></span>
        </span>
        <span class="inline-flex items-center gap-2">
            @icon('tabler-phone', 'size-6 shrink-0')
            <span class="sr-only">
                {{ __('forms.phone_number') }}
            </span>
            <span x-text="representative?.phones?.[0]?.number || '—'"></span>
        </span>
        <span class="inline-flex items-center gap-2">
            <span class="sr-only">
                {{ __('forms.gender') }}
            </span>
            @foreach (Gender::cases() as $gender)
                <span
                    class="inline-flex items-center gap-2"
                    data-gender="{{ $gender->value }}"
                    x-show="representative?.gender === $el.dataset.gender"
                >
                    @icon($gender->icon(), 'size-6 shrink-0')
                    {{ $gender->label() }}
                </span>
            @endforeach
            <span x-show="! representative?.gender">
                —
            </span>
        </span>
    </div>

    <x-tables.index
        :fieldset="true"
        class="rounded-lg border border-gray-200 shadow-sm dark:border-gray-700"
        tableClass="min-w-[36rem] table-auto!"
        :columns="[
            ['label' => __('patients.birth_country_and_settlement')],
            ['label' => __('forms.rnokpp')],
            ['label' => __('forms.document_type')],
            ['label' => __('forms.document_number')],
        ]"
    >
        <tr>
            <td x-text="[representative?.birthCountry, representative?.birthSettlement].filter(Boolean).join(', ') || '—'"></td>
            <td x-text="representative?.taxId || '—'"></td>
            <td x-text="documentTypes[identity?.type] || identity?.type || '—'"></td>
            <td x-text="identity?.number || '—'"></td>
        </tr>
    </x-tables.index>
</fieldset>
