<?php

declare(strict_types=1);

namespace App\Livewire\Division\Forms;

use App\Enums\Division\Status;
use App\Enums\License\Type;
use App\Models\Division;
use App\Models\HealthcareService;
use App\Rules\InDictionary;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Livewire\Form;

class HealthcareServiceForm extends Form
{
    /**
     * Uuids of the divisions the service is created in: a service belongs to one division, so each of them gets its own.
     *
     * @var array
     */
    public array $divisionIds = [];

    public string $categoryCode = '';

    public ?string $specialityType = null;

    public ?string $providingCondition = null;

    public ?string $typeCode = null;

    public ?string $licenseId = null;

    public ?string $comment;

    public ?array $availableTime = [];
    public ?array $notAvailable = [];

    /**
     * Rules based on: https://e-health-ua.atlassian.net/wiki/spaces/EH/pages/17089101853/Create+healthcare+service#Request-data-validation
     *
     * @return array
     */
    public function rules(): array
    {
        $providingConditionConfigKey = 'legal_entity_' . strtolower(legalEntity()->type->name) . '_providing_conditions';

        $categoryCode = $this->categoryCode;

        $licenseType = $categoryCode
            ? config("ehealth.healthcare_service.license_type.$categoryCode")
            : null;
        $isLicenseRequiredForType = !empty($licenseType);

        $isSpecialityRequiredForCategory = in_array(
            $categoryCode,
            config('ehealth.healthcare_service.speciality_type_field_required_for_categories', []),
            true,
        );

        $isProvidingConditionRequiredForCategory = in_array(
            $categoryCode,
            config('ehealth.healthcare_service.providing_condition_field_required_for_categories', []),
            true,
        );

        $isTypeRequiredForCategory = in_array(
            $categoryCode,
            config('ehealth.healthcare_service.type_field_required_for_categories', []),
            true,
        );

        $typeDictionary = "HEALTHCARE_SERVICE_{$categoryCode}_TYPES";

        return array_merge([
            'divisionIds' => ['required', 'array'],
            'divisionIds.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('divisions', 'uuid')
                    ->where('legal_entity_id', legalEntity()->id)
                    ->where('status', Status::ACTIVE),
            ],
            'categoryCode' => [
                'required',
                'string',
                new InDictionary('HEALTHCARE_SERVICE_CATEGORIES'),
                Rule::in(config('ehealth.healthcare_service.categories.' . legalEntity()->type->name, [])),
            ],
            'specialityType' => [
                'nullable',
                'string',
                new InDictionary('SPECIALITY_TYPE'),
                $isSpecialityRequiredForCategory ? 'required' : 'prohibited',
            ],
            'providingCondition' => [
                'nullable',
                'string',
                new InDictionary('PROVIDING_CONDITION'),
                Rule::in(config("ehealth.$providingConditionConfigKey", [])),
                $isProvidingConditionRequiredForCategory ? 'required' : 'prohibited',
            ],
            'typeCode' => [
                // A category without types has no dictionary to check the prohibited value against
                'bail',
                'nullable',
                'string',
                $isTypeRequiredForCategory ? 'required' : 'prohibited',
                new InDictionary($typeDictionary),
            ],
            'licenseId' => [
                'nullable',
                'uuid',
                $isLicenseRequiredForType ? 'required' : 'prohibited',
                Rule::exists('licenses', 'uuid')
                    ->where('legal_entity_id', legalEntity()->id)
                    ->where('is_active', true)
                    ->where(function (QueryBuilder $query) {
                        $query->where('expiry_date', '>=', now()->toDateString())->orWhereNull('expiry_date');
                    })->when($isLicenseRequiredForType, fn(Exists $rule) => $rule->where('type', $licenseType)),
            ],
        ], $this->rulesForUpdating());
    }

    /**
     * List of rules for update(times and comment).
     *
     * @return array[]
     */
    public function rulesForUpdating(): array
    {
        return [
            'comment' => ['nullable', 'string'],
            'availableTime' => ['array', 'nullable'],
            'availableTime.*.daysOfWeek' => ['required', 'array', 'min:1', 'max:7'],
            'availableTime.*.allDay' => ['nullable', 'boolean'],
            'availableTime.*.availableStartTime' => [
                'nullable',
                'required_unless:availableTime.*.allDay,true',
                'prohibited_if:availableTime.*.allDay,true',
                'date_format:H:i:s',
            ],
            'availableTime.*.availableEndTime' => [
                'nullable',
                'required_unless:availableTime.*.allDay,true',
                'prohibited_if:availableTime.*.allDay,true',
                'date_format:H:i:s',
                'after:availableTime.*.availableStartTime',
            ],
            'notAvailable' => ['array', 'nullable'],
            'notAvailable.*.during.startDate' => ['required', 'date_format:' . config('app.date_format')],
            'notAvailable.*.during.startTime' => ['required', 'date_format:H:i'],
            'notAvailable.*.during.endDate' => [
                'required',
                'date_format:' . config('app.date_format'),
                'after_or_equal:notAvailable.*.during.startDate',
            ],
            'notAvailable.*.during.endTime' => ['required', 'date_format:H:i'],
            'notAvailable.*.description' => ['required', 'string'],
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array
     */
    protected function validationAttributes(): array
    {
        return [
            'divisionIds' => __('forms.division_name'),
            'divisionIds.*' => __('forms.division_name'),
            'categoryCode' => mb_lcfirst(__('healthcare-services.category')),
            'typeCode' => mb_lcfirst(__('healthcare-services.type')),
            'availableTime.*.daysOfWeek' => __('healthcare-services.available_time_attributes.days_of_week'),
            'availableTime.*.allDay' => mb_lcfirst(__('healthcare-services.all_day')),
            'availableTime.*.availableStartTime' => __('healthcare-services.available_time_attributes.start_time'),
            'availableTime.*.availableEndTime' => __('healthcare-services.available_time_attributes.end_time'),
            'notAvailable.*.during.startDate' => __('healthcare-services.not_available_attributes.start_date'),
            'notAvailable.*.during.startTime' => __('healthcare-services.not_available_attributes.start_time'),
            'notAvailable.*.during.endDate' => __('healthcare-services.not_available_attributes.end_date'),
            'notAvailable.*.during.endTime' => __('healthcare-services.not_available_attributes.end_time'),
            'notAvailable.*.description' => __('healthcare-services.not_available_attributes.description'),
        ];
    }

    /**
     * Custom validation messages for nested values translations.
     *
     * @return array
     */
    protected function messages(): array
    {
        return [
            'specialityType.required' => __('healthcare-services.validation.speciality_type.required_if'),
            'specialityType.prohibited' => __('healthcare-services.validation.speciality_type.prohibited_unless'),
            'providingCondition.required' => __('healthcare-services.validation.providing_condition.required_if'),
            'providingCondition.prohibited' => __('healthcare-services.validation.providing_condition.prohibited_unless'),
            'typeCode.required' => __('healthcare-services.validation.type_coding.required_if'),
            'typeCode.prohibited' => __('healthcare-services.validation.type_coding.prohibited_unless'),
            'licenseId.required' => __('healthcare-services.validation.license_id.required_if'),
            'licenseId.prohibited' => __('healthcare-services.validation.license_id.prohibited_if'),
            'availableTime.*.availableStartTime.required_unless' => __('healthcare-services.validation.available_time.time_required'),
            'availableTime.*.availableEndTime.required_unless' => __('healthcare-services.validation.available_time.time_required'),
            'availableTime.*.availableEndTime.after' => __('healthcare-services.validation.available_time.end_after_start'),
            'availableTime.*.availableStartTime.prohibited_if' => __('healthcare-services.api_errors.time_not_allowed_for_all_day'),
            'availableTime.*.availableEndTime.prohibited_if' => __('healthcare-services.api_errors.time_not_allowed_for_all_day'),
            'availableTime.*.availableStartTime.date_format' => __('healthcare-services.validation.time_format'),
            'availableTime.*.availableEndTime.date_format' => __('healthcare-services.validation.time_format'),
            'notAvailable.*.during.endDate.after_or_equal' => __('healthcare-services.validation.not_available.end_date_after_start_date'),
        ];
    }

    /**
     * The first error for the notification, which names the day of the weekly schedule or the number of the not
     * available period it concerns. The error under the field itself has neither, since the field already sits
     * under the day's or the period's heading. The error key looks like form.availableTime.0.availableEndTime.
     *
     * @param  MessageBag  $errors
     * @return string
     */
    public function notificationMessage(MessageBag $errors): string
    {
        $message = $errors->first();

        [, $field, $index] = array_pad(explode('.', (string) array_key_first($errors->messages())), 3, null);

        return match ($field) {
            'availableTime' => __('healthcare-services.available_time_error', [
                'day' => __('healthcare-services.available_time_days')[$this->availableTime[$index]['daysOfWeek'][0] ?? ''] ?? '',
                'message' => mb_lcfirst($message),
            ]),
            'notAvailable' => __('healthcare-services.not_available_error', [
                'position' => (int) $index + 1,
                'message' => mb_lcfirst($message),
            ]),
            default => $message,
        };
    }

    /**
     * Do form's validation (correctness of filling the form fields)
     *
     * @return void
     * @throws ValidationException
     */
    public function doValidation(): void
    {
        $this->withValidator(
            fn(Validator $validator): Validator => $validator->after($this->validateNotAvailablePeriods(...)),
        )->validate();

        $this->validateConstraint();
    }

    /**
     * Do validation for the update flow (mutable fields only).
     *
     * @return void
     * @throws ValidationException
     */
    public function doUpdateValidation(): void
    {
        $this->withValidator(
            fn(Validator $validator): Validator => $validator->after($this->validateNotAvailablePeriods(...)),
        )->validate($this->rulesForUpdating());
    }

    /**
     * Ensure each not available period ends strictly after it starts. Runs together with the rules, so its error
     * comes along with the others; a period with an error of its own already is left out.
     *
     * @param  Validator  $validator
     * @return void
     */
    protected function validateNotAvailablePeriods(Validator $validator): void
    {
        $format = config('app.date_format') . ' H:i';

        foreach ($this->notAvailable ?? [] as $index => $period) {
            if ($validator->errors()->has("notAvailable.$index.*")) {
                continue;
            }

            $during = $period['during'];

            $start = CarbonImmutable::createFromFormat('!' . $format, "{$during['startDate']} {$during['startTime']}");
            $end = CarbonImmutable::createFromFormat('!' . $format, "{$during['endDate']} {$during['endTime']}");

            if ($end->lessThanOrEqualTo($start)) {
                $validator->errors()->add(
                    "notAvailable.$index.during.endTime",
                    __('healthcare-services.validation.not_available.end_after_start'),
                );
            }
        }
    }

    /**
     * Validate constraint based on: https://e-health-ua.atlassian.net/wiki/spaces/EH/pages/17089101853/Create+healthcare+service#Validate-constraint
     *
     * @return void
     */
    protected function validateConstraint(): void
    {
        $categoryCode = $this->categoryCode;
        $typeCode = $this->typeCode;
        $component = $this->getComponent();

        // The service is created in each chosen division, so the combination must be free in each of them
        foreach (Division::whereIn('uuid', $this->divisionIds)->get(['id', 'name']) as $division) {
            if (!empty($this->specialityType) && !empty($this->providingCondition)) {
                $firstCheck = HealthcareService::whereDivisionId($division->id)
                    ->whereSpecialityType($this->specialityType)
                    ->whereProvidingCondition($this->providingCondition)
                    ->whereNotNull('uuid')
                    ->exists();

                if ($firstCheck) {
                    throw ValidationException::withMessages([
                        'unique_combination' => __('validation.attributes.healthcareService.constraint.typeAndCondition', [
                            'division' => $division->name,
                            'speciality' => $component->dictionaries['SPECIALITY_TYPE'][$this->specialityType],
                            'condition' => $component->dictionaries['PROVIDING_CONDITION'][$this->providingCondition],
                        ]),
                    ]);
                }
            }

            if (!empty($categoryCode) && !empty($typeCode)) {
                $secondCheck = HealthcareService::whereDivisionId($division->id)
                    ->whereHas('category.coding', fn(EloquentBuilder $query) => $query->where('code', $categoryCode))
                    ->whereHas('type.coding', fn(EloquentBuilder $query) => $query->where('code', $typeCode))
                    ->whereNotNull('uuid')
                    ->exists();

                if ($secondCheck) {
                    throw ValidationException::withMessages([
                        'unique_combination' => __('validation.attributes.healthcareService.constraint.categoryAndType', [
                            'division' => $division->name,
                            'category' => $component->dictionaries['HEALTHCARE_SERVICE_CATEGORIES'][$categoryCode],
                            'type' => $component->dictionaries["HEALTHCARE_SERVICE_{$categoryCode}_TYPES"][$typeCode],
                        ]),
                    ]);
                }
            }

            if ($categoryCode === Type::PHARMACY->value) {
                $thirdCheck = HealthcareService::whereDivisionId($division->id)
                    ->whereHas('category.coding', fn(EloquentBuilder $query) => $query->where('code', Type::PHARMACY->value))
                    ->whereNotNull('uuid')
                    ->exists();

                if ($thirdCheck) {
                    throw ValidationException::withMessages([
                        'unique_combination' => __('validation.attributes.healthcareService.constraint.categoryPharmacy', [
                            'division' => $division->name,
                            'category' => $component->dictionaries['HEALTHCARE_SERVICE_CATEGORIES'][$categoryCode],
                        ]),
                    ]);
                }
            }
        }
    }
}
