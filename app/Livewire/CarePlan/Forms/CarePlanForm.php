<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Forms;

use App\Core\Arr;
use App\Core\BaseForm;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class CarePlanForm extends BaseForm
{
    public string $patient = '';
    public string $medical_number = '';
    public string $author = '';
    public array $coAuthors = [];
    public string $category = '';
    public string $context = '';
    public string $title = '';
    public string $intent = 'order';
    public string $periodStart = '';
    public string $periodStartTime = '';
    public string $periodEnd = '';
    public string $periodEndTime = '';
    public string $encounter = '';
    public string $description = '';
    public string $note = '';
    public string $informWith = '';
    public string $termsOfService = '';
    public array $episodes = [];
    public array $medicalRecords = [];
    public ?string $based_on = null;
    public ?string $part_of = null;

    /**
     * UUID of the care plan document, generated when the form is opened.
     *
     * @var string
     */
    #[Locked]
    public string $uuid = '';

    /**
     * eHealth UUID of the employee who authors the care plan, resolved by the component before mapping.
     *
     * @var string
     */
    #[Locked]
    public string $authorUuid = '';

    /**
     * eHealth UUID of the patient, resolved by the component before mapping.
     *
     * @var string
     */
    #[Locked]
    public string $patientUuid = '';

    /**
     * eHealth UUID of the current legal entity, resolved by the component before mapping.
     *
     * @var string
     */
    #[Locked]
    public string $legalEntityUuid = '';

    /**
     * Conditions of the selected encounter the care plan addresses, as codeable concepts.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $addresses = [];

    /**
     * Display values of the medical records which may be attached, keyed by "type:uuid".
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $medicalRecordLabels = [];

    /**
     * Get the default validation rules.
     */
    public function rules(): array
    {
        return [
            'category' => 'required|string',
            'context' => 'nullable|string',
            'title' => 'required|string',
            'intent' => 'required|in:order',
            'periodStart' => 'required|date_format:'.config('app.date_format'),
            'periodEnd' => 'nullable|date_format:'.config('app.date_format').'|after_or_equal:periodStart',
            'encounter' => 'required|uuid',
            'description' => 'nullable|string',
            'note' => 'nullable|string',
            'informWith' => 'nullable|string',
            'termsOfService' => 'required|in:INPATIENT,OUTPATIENT',
            'episodes' => 'nullable|array',
            'medicalRecords' => 'nullable|array',
        ];
    }

    /**
     * Rules for a new care plan: its fields and the selections allowed for the patient, encounter and facility.
     * The fields the component fills (author, patient, facility, addresses) must be present as well.
     *
     * @param  list<string>  $coAuthorUuids  Employees who may be co-authors
     * @param  list<string>  $episodeUuids  Episodes which may be attached
     * @return array<string, mixed>
     */
    public function rulesForCreate(array $coAuthorUuids, array $episodeUuids): array
    {
        return [
            ...$this->rules(),
            'category' => ['required', 'string', Rule::in($this->categoryCodes())],
            'context' => 'nullable|string|max:255',
            'title' => 'required|string|max:255',
            'periodStartTime' => 'nullable|date_format:H:i,H:i:s',
            'periodEnd' => ['nullable', 'date_format:'.config('app.date_format'), $this->validatePeriodEnd(...)],
            'periodEndTime' => 'nullable|date_format:H:i,H:i:s',
            'coAuthors' => 'array|list',
            'coAuthors.*' => ['nullable', 'uuid', Rule::in($coAuthorUuids)],
            'episodes' => 'array|list',
            'episodes.*' => 'array',
            'episodes.*.uuid' => ['required', 'uuid', 'distinct', Rule::in($episodeUuids)],
            'medicalRecords' => ['array', 'list', $this->validateMedicalRecords(...)],
            'medicalRecords.*' => 'array',
            'authorUuid' => 'required|uuid',
            'patientUuid' => 'required|uuid',
            'legalEntityUuid' => 'required|uuid',
            'addresses' => 'required|array|min:1',
        ];
    }

    /**
     * Validation rules for signing.
     *
     * @deprecated Used only by the legacy CarePlanCreate and CarePlanUpdate; the new components validate with
     *  rulesForCreate() together with signingRules().
     *  TODO: remove together with the legacy care plan components.
     */
    public function rulesForSigning(): array
    {
        return array_merge($this->rules(), $this->signingRules());
    }

    /**
     * Categories the care plan may have for the conditions it addresses, by the official allowlists
     * of the care plan configuration: https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/19626885125
     *
     * @return list<string>
     */
    public function categoryCodes(): array
    {
        $allowlists = json_decode(file_get_contents(resource_path('care-plan-category-conditions.json')), true, 512, JSON_THROW_ON_ERROR);

        return collect($this->addresses)
            ->flatMap(static fn (array $address): array => $address['coding'] ?? [])
            ->flatMap(static fn (array $coding): array => array_keys(array_filter(
                $allowlists[$coding['system'] ?? ''] ?? [],
                static fn (array $codes): bool => in_array($coding['code'] ?? null, $codes, true)
            )))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Ensure the period does not end before it starts, comparing the dates together with the times,
     * since the end may be earlier than the start on the same day. A missing start time means the start of the day,
     * a missing end time the end of the day.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  Closure  $fail
     * @return void
     */
    protected function validatePeriodEnd(string $attribute, mixed $value, Closure $fail): void
    {
        $moment = static fn (string $date, string $time): ?CarbonImmutable => rescue(
            static fn (): CarbonImmutable => CarbonImmutable::createFromFormat(
                '!'.config('app.date_format').' H:i:s',
                $date.' '.(strlen($time) === 5 ? $time.':00' : $time)
            ),
            null,
            false
        );
        $start = $moment($this->periodStart, $this->periodStartTime ?: '00:00:00');
        $end = $moment((string) $value, $this->periodEndTime ?: '23:59:59');

        if ($start !== null && $end !== null && $end->lessThan($start)) {
            $fail(__('care-plan.period_end_before_start'));
        }
    }

    /**
     * Ensure only the medical records offered for the encounter are attached: each of them has a label,
     * stored under the same "type:uuid" key.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  Closure  $fail
     * @return void
     */
    protected function validateMedicalRecords(string $attribute, mixed $value, Closure $fail): void
    {
        $keys = collect($this->medicalRecords)->map(static function (array $record): string {
            $type = $record['type'] ?? data_get($record, 'identifier.type.coding.0.code', '');
            $uuid = $record['uuid'] ?? data_get($record, 'identifier.value', '');

            return is_string($type) && is_string($uuid) ? $type.':'.$uuid : '';
        });

        if ($keys->diff(array_keys($this->medicalRecordLabels))->isNotEmpty()) {
            $fail(__('validation.exists', ['attribute' => __('care-plan.medical_record')]));
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Model DTO maps the period of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function periodStartIsoDate(): string
    {
        return CarbonImmutable::createFromFormat('!'.config('app.date_format'), $this->periodStart)->format('Y-m-d');
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Model DTO maps the period of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function periodEndIsoDate(): ?string
    {
        return $this->periodEnd !== ''
            ? CarbonImmutable::createFromFormat('!'.config('app.date_format'), $this->periodEnd)->format('Y-m-d')
            : null;
    }

    /**
     * Localized attribute names for validation errors.
     */
    public function validationAttributes(): array
    {
        return [
            'category' => __('care-plan.category'),
            'context' => __('care-plan.context'),
            'title' => __('care-plan.name_care_plan'),
            'intent' => __('care-plan.intention'),
            'periodStart' => __('care-plan.date_and_time_start'),
            'periodEnd' => __('care-plan.date_and_time_end'),
            'encounter' => __('care-plan.encounter'),
            'periodStartTime' => __('care-plan.date_and_time_start'),
            'periodEndTime' => __('care-plan.date_and_time_end'),
            'coAuthors.*' => __('care-plan.co-author'),
            'episodes.*' => __('care-plan.episode'),
            'medicalRecords.*' => __('care-plan.medical_record'),
            'description' => __('care-plan.extended_description'),
            'note' => __('care-plan.notes'),
            'informWith' => __('care-plan.inform_with'),
            'termsOfService' => __('forms.providing_condition'),
            'knedp' => __('forms.knedp') ?? 'КНЕДП',
            'keyContainer' => __('forms.key_container') ?? 'Ключ-контейнер',
            'password' => __('forms.password'),
        ];
    }

    /**
     * Custom validation messages. The fields the component fills cannot be fixed by the user,
     * so their messages tell what is missing for the care plan.
     */
    public function messages(): array
    {
        return [
            'periodEnd.after_or_equal' => __('care-plan.period_end_before_start'),
            'authorUuid.required' => __('care-plan.referral_api_no_active_employee'),
            'addresses.required' => __('care-plan.category_diagnosis_unavailable'),
            'addresses.min' => __('care-plan.category_diagnosis_unavailable'),
        ];
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Ehealth DTO maps the payload of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public static function buildCreateContent(array $resource): array
    {
        Validator::make($resource, [
            'id' => ['required', 'uuid'], 'title' => ['required', 'string'],
            'category.coding' => ['required', 'array', 'min:1'],
            'period.start' => ['required', 'date'],
            'encounter.identifier.value' => ['required', 'uuid'],
            'author.identifier.value' => ['required', 'uuid'],
            'addresses' => ['required', 'array', 'min:1'],
            'termsOfService.coding' => ['required', 'array', 'min:1'],
        ])->validate();
        $content = array_intersect_key($resource, array_flip(['id', 'category', 'title', 'description', 'period', 'supportingInfo', 'note', 'encounter', 'addresses', 'author', 'contributor', 'termsOfService', 'informWith']));
        $content['intent'] = 'order';
        $content['status'] = 'new';

        return self::resourcePayload($content);
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Ehealth DTO maps the payload of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public static function buildCancelContent(array $snapshot, array $statusReason): array
    {
        Validator::make($snapshot, ['id' => ['required', 'uuid']])->validate();
        unset($snapshot['activities']);
        $snapshot['status_reason'] = $statusReason;

        return $snapshot;
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Ehealth DTO maps the payload of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    private static function resourcePayload(array $data): array
    {
        $result = [];
        foreach (Arr::toSnakeCase($data) as $key => $value) {
            if (is_array($value)) {
                $value = self::resourcePayload($value);
            }
            if ($value !== null && $value !== '' && $value !== []) {
                $result[$key] = $value;
            }
        }

        return array_is_list($data) ? array_values($result) : $result;
    }
}
