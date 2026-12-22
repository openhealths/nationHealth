<?php

declare(strict_types=1);

namespace App\Livewire\Employee\Forms;

use App\Core\Arr;
use App\Core\BaseForm;
use App\Repositories\Repository;
use App\Enums\Status;
use App\Livewire\Employee\EmployeeCreate;
use App\Livewire\Employee\AbstractEmployeeFormManager;
use App\Livewire\Party\PartyEdit;
use App\Models\Employee\BaseEmployee;
use App\Rules\DateFormat;
use App\Rules\DocumentNumber;
use App\Rules\DocumentIssuedAfterBirthDate;
use App\Rules\HasIdentityDocumentRule;
use App\Rules\UniquePassportRule;
use Carbon\Carbon;
use Closure;
use Exception;
use Livewire\Component;
use App\Rules\Name;
use App\Rules\TaxId;
use App\Rules\BirthDate;
use App\Rules\PhoneNumber;
use App\Rules\PhoneDuplicates;
use App\Models\Relations\Party;
use App\Models\Relations\Speciality;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Models\Employee\Employee;
use App\Rules\UniqueEmailInLegalEntity;
use App\Models\Employee\EmployeeRequest;

class EmployeeForm extends BaseForm
{
    public const array ROLE_DICTIONARIES = [
        'POSITION' => 'position',
        'SPECIALITY_TYPE' => 'speciality_type',
        'SPECIALITY_LEVEL' => 'speciality_level',
        'EDUCATION_DEGREE' => 'education_degree',
        'QUALIFICATION_TYPE' => 'qualification_type',
        'SPEC_QUALIFICATION_TYPE' => 'speciality_qualification_type',
    ];

    public string $position = '';

    /** Free-text position for HR / ADMIN / RECEPTIONIST. Other types always use the dictionary. */
    public bool $positionIsCustom = false;

    public string $employeeType = '';
    public string $startDate = '';
    public ?string $endDate = null;
    public ?int $existingPartyId = null;
    public ?string $divisionId = null;

    public array $documents = [];
    public array $party = [
        'lastName' => '',
        'firstName' => '',
        'secondName' => null,
        'gender' => '',
        'birthDate' => '',
        'phones' => [['type' => '', 'number' => '']],
        'taxId' => '',
        'noTaxId' => false,
        'email' => '',
        'workingExperience' => null,
        'aboutMyself' => '',
    ];

    public array $doctor = [
        'specialities' => [],
        'scienceDegree' => [],
        'qualifications' => [],
        'educations' => [],
    ];

    public function rulesForSave(Component $component): array
    {
        if (($this->party['workingExperience'] ?? null) === '') {
            $this->party['workingExperience'] = null;
        }

        $partyRules = $this->partyRules();

        // Specific logic for EmployeeCreate
        if ($component instanceof EmployeeCreate) {
            // Creation must not trust a client-supplied party ID to bypass the TaxId check.
            $this->existingPartyId = null;
            $partyRules['party.email'][] = new UniqueEmailInLegalEntity();
        }

        //
        // If we are summoned by PartyEdit, we validate ONLY
        // personal data (party) and documents.
        if ($component instanceof PartyEdit) {
            return array_merge(
                $partyRules,
                $this->documentsRules()
            );
        }

        // Standard behavior for EmployeeCreate, EmployeeEdit, EmployeePositionAdd:
        // validate everything (position, party, documents, doctor).
        return array_merge(
            $this->rootFieldsRules(),
            $partyRules,
            $this->documentsRules(),
            $this->doctorRules()
        );
    }

    protected function rootFieldsRules(): array
    {
        $customPositionAllowed = config('ehealth.employee_type_custom_position_allowed', []);
        $isCustomPositionAllowed = in_array($this->employeeType, $customPositionAllowed, true);
        $useFreeText = $isCustomPositionAllowed && $this->positionIsCustom;

        $positionRules = ['required', 'string'];
        if (!$useFreeText) {
            $positionRules[] = Rule::in($this->allowedValuesForEmployeeType('POSITION'));
        }

        return [
            'position' => $positionRules,
            'employeeType' => ['required', 'string', Rule::in(array_keys($this->employeeTypes()))],
            'startDate' => ['required', new DateFormat()],
            'endDate' => [
                'nullable',
                Rule::when(
                    !empty($this->endDate),
                    [
                        new DateFormat(),
                        'after_or_equal:startDate',
                    ]
                ),
            ],
            'divisionId' => [
                Rule::requiredIf(function () {
                    $pharmacyTypes = config('ehealth.pharmacy_employee_types', []);

                    return in_array($this->employeeType, $pharmacyTypes, true);
                }),
                'nullable',
                'string',
                Rule::exists('divisions', 'id')
                    ->where('legal_entity_id', legalEntity()->id)
                    ->where('status', Status::ACTIVE->value),
            ],
        ];
    }

    /**
     * Field names for validation errors, keyed by the unprefixed rule keys the form object validates. The education,
     * science degree and qualification fields have the same labels, so they also name their section.
     *
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        $attributes = [
            'position' => __('forms.position'),
            'employeeType' => __('forms.employee_type'),
            'startDate' => __('forms.start_date_work'),
            'endDate' => __('forms.end_date'),
            'divisionId' => __('forms.division'),
            'party.lastName' => __('forms.last_name'),
            'party.firstName' => __('forms.first_name'),
            'party.secondName' => __('forms.second_name'),
            'party.gender' => __('forms.party.gender'),
            'party.birthDate' => __('forms.birth_date'),
            'party.taxId' => __('forms.tax_id'),
            'party.noTaxId' => __('forms.no_tax_id'),
            'party.email' => __('forms.party.email'),
            'party.workingExperience' => __('forms.working_experience'),
            'party.aboutMyself' => __('forms.about_myself'),
            'party.phones.*.number' => __('forms.phone_number'),
            'party.phones.*.type' => __('forms.phone_type'),
            'documents.*.number' => __('forms.document_number'),
            'documents.*.type' => __('forms.document_type'),
            'documents.*.issuedAt' => __('forms.document_issued_at'),
            'documents.*.issuedBy' => __('forms.document_issued_by'),
            'doctor.specialities' => __('forms.specialities'),
            'doctor.specialities.*.speciality' => __('forms.speciality'),
            'doctor.specialities.*.specialityOfficio' => __('forms.speciality_officio'),
            'doctor.specialities.*.level' => __('forms.speciality_level'),
            'doctor.specialities.*.qualificationType' => __('forms.qualificationType'),
            'doctor.specialities.*.attestationName' => __('forms.attestationName'),
            'doctor.specialities.*.attestationDate' => __('forms.attestation_date'),
            'doctor.specialities.*.validToDate' => __('forms.valid_until'),
            'doctor.specialities.*.certificateNumber' => __('forms.certificate_number'),
            'doctor.scienceDegree' => __('forms.science_degree'),
        ];

        $sections = [
            'doctor.educations.*' => __('forms.education'),
            'doctor.scienceDegree' => __('forms.science_degree'),
            'doctor.qualifications.*' => __('forms.qualifications'),
        ];
        $fields = [
            'country' => __('forms.country'),
            'city' => __('forms.city'),
            'institutionName' => __('forms.institutionName'),
            'issuedDate' => __('forms.issuedDate'),
            'diplomaNumber' => __('forms.diplomaNumber'),
            'degree' => __('forms.degree'),
            'speciality' => __('forms.speciality'),
            'type' => __('forms.qualificationType'),
            'certificateNumber' => __('forms.certificate_number'),
            'validTo' => __('forms.valid_until'),
            'additionalInfo' => __('forms.additional_info'),
        ];

        foreach ($sections as $section => $sectionLabel) {
            foreach ($fields as $field => $label) {
                $attributes["{$section}.{$field}"] = "{$label} ({$sectionLabel})";
            }
        }

        return $attributes;
    }

    /**
     * Custom validation messages. A missing document issuer in locked personal data names the place where it is entered.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'party.workingExperience.integer' => __('validation.custom.party.working_experience_integer'),
            'party.email.ascii' => __('validation.custom.party.email_must_be_latin'),
            'party.workingExperience.min' => __('validation.custom.party.working_experience_min'),
            'documents.*.type.in' => __('validation.custom.employee.document_type_not_allowed'),
            'documents.*.issuedBy' => ($this->component->isPersonalDataLocked ?? false)
                ? __('employees.document_issuer_locked')
                : __('validation.custom.employee.document_issuer_required'),
            'documents.min' => __('validation.custom.identity_document_required'),
        ];
    }

    protected function partyRules(): array
    {
        return [
            'party.lastName' => ['required', new Name()],
            'party.firstName' => ['required', new Name()],
            'party.secondName' => ['nullable', 'present', new Name()],
            'party.gender' => ['required', 'string', Rule::in(array_keys($this->component->dictionaries['GENDER'] ?? []))],
            'party.birthDate' => ['required', new DateFormat(), new BirthDate()],
            'party.phones' => ['required', 'array', 'min:1', new PhoneDuplicates()],
            'party.phones.*.number' => ['required', new PhoneNumber()],
            'party.phones.*.type' => ['required', 'string', Rule::in(array_keys($this->component->dictionaries['PHONE_TYPE'] ?? []))],
            'party.taxId' => ['required', 'string', new TaxId()],
            'party.noTaxId' => ['boolean'],
            'party.email' => ['required', 'present', 'email', 'ascii', new UniqueEmailInLegalEntity($this->existingPartyId)],
            'party.workingExperience' => ['nullable', 'integer', 'min:0'],
            'party.aboutMyself' => ['nullable', 'present', 'string'],
        ];
    }

    /**
     * Document rules (TV 3.23.1.2.3). The issue date may stay empty only in locked personal data, where it cannot be
     * entered.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function documentsRules(): array
    {
        $allowedDocumentTypes = config('ehealth.employee_identity_document_types', []);

        return [
            'documents' => [
                'required',
                'array',
                'min:1',
                new UniquePassportRule(),
                new HasIdentityDocumentRule($allowedDocumentTypes),
            ],

            'documents.*.type' => ['required', 'string', Rule::in($allowedDocumentTypes)],
            'documents.*.number' => [
                'required',
                'string',
                function ($attribute, $value, $fail) {
                    $index = explode('.', $attribute)[1];
                    $documentType = $this->documents[$index]['type'] ?? null;
                    if ($documentType) {
                        $validator = validator(
                            ['number' => $value],
                            ['number' => [new DocumentNumber($documentType)]]
                        );
                        if ($validator->fails()) {
                            foreach ($validator->errors()->all() as $error) {
                                $fail($error);
                            }
                        }
                    }
                }
            ],
            'documents.*.issuedBy' => ['bail', 'required', 'string', 'regex:/\S/u'],
            'documents.*.issuedAt' => [
                ($this->component->isPersonalDataLocked ?? false) ? 'nullable' : 'required',
                new DateFormat(),
                'before_or_equal:today',
                new DocumentIssuedAfterBirthDate($this->party['birthDate'] ?? null),
            ],
        ];
    }

    /**
     * Defines validation rules for doctor-related data.
     *
     * @return array
     */
    protected function doctorRules(): array
    {
        $medTypes = config('ehealth.medical_employees');
        $isMedicalType = in_array($this->employeeType, $medTypes, true);

        $educationRules = $specialitiesRules = ['nullable', 'array'];

        if ($isMedicalType) {
            $educationRules[] = $specialitiesRules[] = 'required';
            $educationRules[] = $specialitiesRules[] = 'min:1';
        }

        return [
            'doctor.educations' => $educationRules,
            'doctor.educations.*.country' => ['required', 'string', 'max:255'],
            'doctor.educations.*.city' => ['required', 'string', 'max:255'],
            'doctor.educations.*.institutionName' => ['required', 'string', 'max:255'],
            'doctor.educations.*.issuedDate' => ['nullable', 'date'],
            'doctor.educations.*.diplomaNumber' => ['required', 'string', 'max:255'],
            'doctor.educations.*.degree' => ['required', 'string', 'max:255', Rule::in($this->allowedValuesForEmployeeType('EDUCATION_DEGREE'))],
            'doctor.educations.*.speciality' => ['required', 'string', 'max:255'],

            'doctor.specialities' => array_merge($specialitiesRules, [
                function (string $attribute, mixed $value, Closure $fail) use ($isMedicalType): void {
                    if (!is_array($value)) {
                        return;
                    }

                    $primaryCount = collect($value)
                        ->filter(function ($speciality) {
                            $flag = $speciality['specialityOfficio'] ?? $speciality['speciality_officio'] ?? false;

                            return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
                        })
                        ->count();

                    if ($primaryCount > 1) {
                        $fail(__('errors.ehealth.messages.multiple_primary_specialities'));
                    } elseif ($isMedicalType && $primaryCount !== 1) {
                        $fail(__('errors.ehealth.messages.missing_primary_speciality'));
                    }
                },
            ]),
            'doctor.specialities.*' => ['required', 'array'],
            'doctor.specialities.*.speciality' => ['bail', 'required', 'string', 'max:255', $this->specialityDictionaryRule('SPECIALITY_TYPE')],
            'doctor.specialities.*.specialityOfficio' => ['required', 'boolean'],
            'doctor.specialities.*.level' => ['bail', 'required', 'string', 'max:255', $this->specialityDictionaryRule('SPECIALITY_LEVEL')],
            'doctor.specialities.*.qualificationType' => ['bail', 'required', 'string', $this->specialityDictionaryRule('SPEC_QUALIFICATION_TYPE')],
            'doctor.specialities.*.attestationName' => ['required', 'string', 'max:255'],
            'doctor.specialities.*.attestationDate' => ['required', 'date'],
            'doctor.specialities.*.validToDate' => ['nullable', 'date'],
            'doctor.specialities.*.certificateNumber' => ['required', 'string', 'max:255'],

            'doctor.scienceDegree' => ['nullable', 'array'],
            'doctor.scienceDegree.country' => [Rule::requiredIf(fn () => !empty($this->doctor['scienceDegree'])), 'string', 'max:255'],
            'doctor.scienceDegree.city' => [Rule::requiredIf(fn () => !empty($this->doctor['scienceDegree'])), 'string', 'max:255'],
            'doctor.scienceDegree.degree' => [Rule::requiredIf(fn () => !empty($this->doctor['scienceDegree'])), 'string', 'max:255', Rule::in($this->dictionaryKeys('SCIENCE_DEGREE'))],
            'doctor.scienceDegree.institutionName' => [Rule::requiredIf(fn () => !empty($this->doctor['scienceDegree'])), 'string', 'max:255'],
            'doctor.scienceDegree.diplomaNumber' => [Rule::requiredIf(fn () => !empty($this->doctor['scienceDegree'])), 'string', 'max:255'],
            'doctor.scienceDegree.speciality' => [Rule::requiredIf(fn () => !empty($this->doctor['scienceDegree'])), 'string', 'max:255'],
            'doctor.scienceDegree.issuedDate' => ['nullable', 'date'],

            'doctor.qualifications' => ['nullable', 'array'],
            'doctor.qualifications.*.type' => ['required', 'string', 'max:255', Rule::in($this->allowedValuesForEmployeeType('QUALIFICATION_TYPE'))],
            'doctor.qualifications.*.institutionName' => ['required', 'string', 'max:255'],
            'doctor.qualifications.*.speciality' => ['required', 'string', 'max:255'],
            'doctor.qualifications.*.issuedDate' => ['required', 'date'],
            'doctor.qualifications.*.certificateNumber' => ['required', 'string', 'max:255'],
            'doctor.qualifications.*.validTo' => ['nullable', 'date', 'after_or_equal:doctor.qualifications.*.issuedDate'],
            'doctor.qualifications.*.additionalInfo' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * The single "smart" method to populate the form from any data source.
     */
    public function hydrate(BaseEmployee|Party|null $source = null): void
    {
        $this->reset();

        if ($source === null) {
            return;
        }

        match (get_class($source)) {
            Employee::class => $this->hydrateFromEmployee($source),
            EmployeeRequest::class => $this->hydrateFromEmployeeRequest($source),
            Party::class => $this->hydrateFromParty($source),
        };
    }

    /**
     * Resets only the fields related to a specific position/employment.
     * This is called in the 'Add Position' component.
     */
    public function resetPositionFields(): void
    {
        $this->position = '';
        $this->positionIsCustom = false;
        $this->employeeType = '';
        $this->startDate = '';
        $this->endDate = null;
        $this->divisionId = null;
    }

    public function activeOptions(string $dictionaryName): array
    {
        $dictionaries = dictionary()->basics();

        return $dictionaries->contains('name', $dictionaryName)
            ? $dictionaries->byName($dictionaryName)->asCodeDescription()->all()
            : [];
    }

    public function employeeTypes(): array
    {
        $allowed = config('ehealth.legal_entity_employee_types.'.(legalEntity()?->type?->name ?? ''), []);

        return array_intersect_key($this->activeOptions('EMPLOYEE_TYPE'), array_flip($allowed));
    }

    public function optionsForEmployeeType(string $employeeType, string $dictionaryName): array
    {
        $options = $this->activeOptions($dictionaryName);
        $configKey = self::ROLE_DICTIONARIES[$dictionaryName] ?? null;

        if ($configKey === null) {
            return $options;
        }

        $allowed = config('ehealth.employee_type.'.$employeeType.'.'.$configKey, []);

        return array_intersect_key($options, array_flip($allowed));
    }

    public function optionsByEmployeeType(string $dictionaryName): array
    {
        $options = [];

        foreach (array_keys($this->employeeTypes()) as $employeeType) {
            $options[$employeeType] = $this->optionsForEmployeeType($employeeType, $dictionaryName);
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    protected function dictionaryKeys(string $dictionaryName): array
    {
        return array_keys($this->activeOptions($dictionaryName));
    }

    /**
     * @return list<string>
     */
    protected function allowedValuesForEmployeeType(string $dictionaryName): array
    {
        return array_keys($this->optionsForEmployeeType($this->employeeType, $dictionaryName));
    }

    protected function specialityDictionaryRule(string $dictionaryName): Closure
    {
        $roleAllowed = $this->allowedValuesForEmployeeType($dictionaryName);
        $activeAllowed = $this->dictionaryKeys($dictionaryName);

        return function (
            string $attribute,
            mixed $value,
            Closure $fail,
            ?Validator $validator = null
        ) use ($roleAllowed, $activeAllowed): void {
            $allowed = $this->isPrimarySpecialityAttribute($attribute, $validator?->getData() ?? [])
                ? $roleAllowed
                : $activeAllowed;

            if (in_array($value, $allowed, true) || $this->retainsOriginalSpeciality($attribute)) {
                return;
            }

            $fail(__('employees.speciality_not_available'));
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isPrimarySpecialityAttribute(string $attribute, array $data = []): bool
    {
        if (!preg_match('/specialities\.(\d+)\./', $attribute, $matches)) {
            return true;
        }

        $index = (int) $matches[1];
        $submitted = data_get($data, "doctor.specialities.{$index}")
            ?? data_get($data, "form.doctor.specialities.{$index}")
            ?? ($this->doctor['specialities'][$index] ?? null);

        if (!is_array($submitted)) {
            return true;
        }

        $flag = $submitted['specialityOfficio'] ?? $submitted['speciality_officio'] ?? false;

        return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
    }

    private function retainsOriginalSpeciality(string $attribute): bool
    {
        if (!$this->component instanceof AbstractEmployeeFormManager
            || !preg_match('/specialities\.(\d+)\./', $attribute, $matches)) {
            return false;
        }

        $specialities = $this->doctor['specialities'] ?? [];
        $submitted = $specialities[(int) $matches[1]] ?? null;

        if (!is_array($submitted)) {
            return false;
        }

        $document = $this->specialityDocument($submitted);

        if ($document === null) {
            return false;
        }

        $originalCount = collect($this->component->originalEmployeeSpecialities())
            ->filter(fn (array $original): bool => $this->specialityDocument($original) === $document)
            ->count();
        $submittedCount = collect($specialities)
            ->filter(fn (mixed $item): bool => is_array($item) && $this->specialityDocument($item) === $document)
            ->count();

        return $originalCount > 0 && $submittedCount <= $originalCount;
    }

    /** @return array<string, string|bool|null>|null */
    private function specialityDocument(array $speciality): ?array
    {
        foreach (['speciality', 'specialityOfficio', 'level', 'qualificationType', 'attestationName', 'attestationDate', 'validToDate', 'certificateNumber'] as $key) {
            $value = $speciality[$key] ?? null;
            if ($value !== null && !is_scalar($value)) {
                return null;
            }
        }

        return [
            'speciality' => (string) ($speciality['speciality'] ?? ''),
            'specialityOfficio' => filter_var($speciality['specialityOfficio'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'level' => (string) ($speciality['level'] ?? ''),
            'qualificationType' => (string) ($speciality['qualificationType'] ?? ''),
            'attestationName' => (string) ($speciality['attestationName'] ?? ''),
            'attestationDate' => toIsoDate($speciality['attestationDate'] ?? null),
            'validToDate' => toIsoDate($speciality['validToDate'] ?? null),
            'certificateNumber' => (string) ($speciality['certificateNumber'] ?? ''),
        ];
    }

    /**
     * HR / ADMIN / RECEPTIONIST may keep a value that is not a POSITION code.
     * Anything else stays on the dictionary select.
     */
    private function syncPositionEntryMode(): void
    {
        $customPositionAllowed = config('ehealth.employee_type_custom_position_allowed', []);

        if (!in_array($this->employeeType, $customPositionAllowed, true)) {
            $this->positionIsCustom = false;

            return;
        }

        $dictionaryPositions = config('ehealth.employee_type.'.$this->employeeType.'.position', []);
        $this->positionIsCustom = $this->position !== ''
            && !in_array($this->position, $dictionaryPositions, true);
    }

    /**
     * Restores stored personal data, keeping the form e-mail when the party has no stored e-mail.
     *
     * @param  Party  $party
     * @return void
     */
    public function restorePersonalData(Party $party): void
    {
        $email = $this->party['email'] ?? null;

        $this->reset('party', 'documents');
        $this->populatePartyData($party);
        $this->party['email'] = filled($this->party['email'] ?? null) ? $this->party['email'] : $email;
    }

    /**
     * Restores the values that an update of an existing position may not change (TV 3.23.1.7.1): position, employee
     * type, start date, tax ID, birth date and primary speciality. An empty stored value keeps the submitted one.
     *
     * @param  Employee  $employee
     * @return void
     */
    public function restoreImmutableData(Employee $employee): void
    {
        $this->position = $employee->position;
        $this->employeeType = $employee->employeeType;
        $this->startDate = convertToAppDateFormat($employee->startDate) ?: $this->startDate;
        $this->syncPositionEntryMode();

        $party = $employee->party;

        if ($party) {
            $this->party['birthDate'] = convertToAppDateFormat($party->birthDate) ?: $this->party['birthDate'];
        }

        if ($party && ($party->taxId || $party->noTaxId)) {
            $this->party['taxId'] = $party->taxId ?: $this->party['taxId'];
            $this->party['noTaxId'] = (bool) $party->noTaxId;
        }

        $this->restorePrimarySpeciality($employee);
    }

    /**
     * Keeps the submitted primary speciality only when it has the stored speciality code, otherwise replaces it with
     * the stored one. Its category, certificate and dates may be updated.
     *
     * @param  Employee  $employee
     * @return void
     */
    protected function restorePrimarySpeciality(Employee $employee): void
    {
        $stored = $employee->primarySpeciality();

        if ($stored === null) {
            return;
        }

        [$primary, $additional] = collect($this->doctor['specialities'] ?? [])
            ->filter(fn (mixed $speciality): bool => is_array($speciality))
            ->partition(fn (array $speciality): bool => filter_var(
                $speciality['specialityOfficio'] ?? ($speciality['speciality_officio'] ?? false),
                FILTER_VALIDATE_BOOLEAN
            ));

        $this->doctor['specialities'] = $additional
            ->prepend($primary->firstWhere('speciality', $stored->speciality) ?? $this->specialityData($stored))
            ->values()
            ->all();
    }

    /**
     * Stored speciality in the form format.
     *
     * @param  Speciality  $speciality
     * @return array<string, mixed>
     */
    protected function specialityData(Speciality $speciality): array
    {
        $data = Arr::toCamelCase($speciality->toArray());
        $data['attestationDate'] = convertToAppDateFormat($speciality->attestationDate) ?: null;
        $data['validToDate'] = convertToAppDateFormat($speciality->validToDate) ?: null;

        return $data;
    }

    /**
     * This eliminates all code duplication.
     */
    private function populatePartyData(Party $party): void
    {
        $party->loadMissing(['phones', 'documents']);
        $this->existingPartyId = $party->id;

        $this->party['lastName'] = $party->lastName;
        $this->party['firstName'] = $party->firstName;
        $this->party['secondName'] = $party->secondName;
        $this->party['gender'] = $party->gender;
        $this->party['birthDate'] = convertToAppDateFormat($party->birthDate);
        $this->party['taxId'] = $party->taxId;
        $this->party['noTaxId'] = (bool)$party->noTaxId;
        $this->party['email'] = $this->resolvePartyEmailForCurrentLegalEntity($party);
        $this->party['workingExperience'] = $party->workingExperience;
        $this->party['aboutMyself'] = $party->aboutMyself;

        $phones = $party->phones;
        // Only overwrite phones if the form is empty
        if ($phones->isNotEmpty() && empty($this->party['phones'][0]['number'])) {
            $this->party['phones'] = $phones->map(fn ($p) => ['type' => $p->type, 'number' => $p->number])->toArray();
        }

        $documents = $party->documents;
        // Only overwrite documents if the form is empty
        if ($documents->isNotEmpty() && empty($this->documents)) {
            $this->documents = $documents->map(function ($doc) {
                return [
                    'type' => $doc->type,
                    'number' => $doc->number,
                    'issuedBy' => $doc->issuedBy,
                    'issuedAt' => $doc->issuedAt
                ];
            })->toArray();
        }
    }

    /**
     * Prefer a user linked to this party in the current legal entity over users from other LEs.
     */
    private function resolvePartyEmailForCurrentLegalEntity(Party $party): ?string
    {
        $legalEntityId = legalEntity()?->id;

        if ($legalEntityId) {
            $user = User::query()
                ->where('party_id', $party->id)
                ->where(function ($query) use ($legalEntityId, $party) {
                    $query->whereHas(
                        'employees',
                        fn ($employees) => $employees
                            ->where('legal_entity_id', $legalEntityId)
                            ->where('party_id', $party->id)
                    )->orWhereIn(
                        'id',
                        Employee::query()
                            ->where('legal_entity_id', $legalEntityId)
                            ->where('party_id', $party->id)
                            ->whereNotNull('user_id')
                            ->select('user_id')
                    );
                })
                ->oldest('id')
                ->first();

            if ($user) {
                return $user->email;
            }
        }

        $party->loadMissing('users');

        return $party->users->sortBy('id')->first()?->email;
    }

    /**
     * Fills the form from the position. An empty party e-mail is taken from the latest request of the position.
     */
    private function hydrateFromEmployee(Employee $employee): void
    {
        $employee->loadMissing(['party.phones', 'party.documents', 'educations', 'specialities', 'qualifications', 'scienceDegree']);
        if ($employee->party) {
            $this->populatePartyData($employee->party);
            $this->party['email'] = $this->party['email']
                ?: EmployeeRequest::whereEmployeeId($employee->id)->whereNotNull('email')->latest('id')->value('email');
        }
        $this->position = $employee->position;
        $this->employeeType = $employee->employeeType;
        $this->startDate = convertToAppDateFormat($employee->startDate);
        $this->endDate = convertToAppDateFormat($employee->endDate);
        $this->divisionId = $employee->divisionId !== null ? (string) $employee->divisionId : null;
        $this->syncPositionEntryMode();

        $this->doctor['educations'] = $employee->educations->map(function ($edu) {
            $data = Arr::toCamelCase($edu->toArray());
            $data['issuedDate'] = convertToAppDateFormat($edu->issuedDate) ?: null;

            return $data;
        })->toArray();

        $this->doctor['specialities'] = $employee->specialities
            ->map(fn (Speciality $speciality): array => $this->specialityData($speciality))
            ->toArray();

        $this->doctor['qualifications'] = $employee->qualifications->map(function ($qual) {
            $data = Arr::toCamelCase($qual->toArray());
            $data['issuedDate'] = convertToAppDateFormat($qual->issuedDate) ?: null;
            $data['validTo'] = convertToAppDateFormat($qual->validTo) ?: null;

            return $data;
        })->toArray();

        $scienceDegreeData = $employee->scienceDegree?->toArray() ?? [];
        if (!empty($scienceDegreeData)) {
            $this->doctor['scienceDegree'] = Arr::toCamelCase($scienceDegreeData);
            if (isset($employee->scienceDegree->issuedDate)) {
                $this->doctor['scienceDegree']['issuedDate'] = convertToAppDateFormat($employee->scienceDegree->issuedDate);
            }
        }
    }

    /**
     * Hydrates the form from an EmployeeRequest model.
     * Merges original Employee data first, then applies Revision overrides.
     * The professional block is read from the doctor, med_admin or pharmacist key of the revision.
     */
    private function hydrateFromEmployeeRequest(EmployeeRequest $request): void
    {
        $request->loadMissing(['party', 'revision', 'employee']); // Load original employee too
        $revisionData = $request->revision->data ?? [];

        // 1. BASE: Hydrate from original Employee if exists
        if ($employee = Repository::employee()->employeeForRequest($request)) {
            $this->hydrateFromEmployee($employee);
        } elseif ($request->party) {
            $this->populatePartyData($request->party);
        }

        // 2. OVERRIDE: Apply Revision data (Draft changes)

        // --- position data ---
        if (!empty($revisionData['employee_request_data'])) {
            $reqData = $revisionData['employee_request_data'];

            if (isset($reqData['position'])) {
                $this->position = $reqData['position'];
            }

            if (isset($reqData['employee_type'])) {
                $this->employeeType = $reqData['employee_type'];
            }

            if (isset($reqData['start_date'])) {
                $this->startDate = convertToAppDateFormat($reqData['start_date']);
            }

            if (isset($reqData['end_date'])) {
                $this->endDate = convertToAppDateFormat($reqData['end_date']);
            }

            if (array_key_exists('division_id', $reqData)) {
                $this->divisionId = $reqData['division_id'] !== null
                    ? (string) $reqData['division_id']
                    : null;
            }
        }

        // --- documents ---
        if (!empty($revisionData['documents'])) {
            $docs = Arr::toCamelCase($revisionData['documents']);

            foreach ($docs as &$doc) {
                if (isset($doc['issuedAt'])) {
                    $doc['issuedAt'] = convertToAppDateFormat($doc['issuedAt']);
                }
            }
            $this->documents = $docs;
        }

        // --- doctor(specialist) data ---
        $professionalRevision = $revisionData['doctor'] ?? ($revisionData['med_admin'] ?? ($revisionData['pharmacist'] ?? []));

        if (!empty($professionalRevision)) {
            $doctorDataFromRevision = Arr::toCamelCase($professionalRevision);

            // Educations
            if (!empty($doctorDataFromRevision['educations'])) {
                foreach ($doctorDataFromRevision['educations'] as &$val) {
                    if (isset($val['issuedDate'])) {
                        $val['issuedDate'] = convertToAppDateFormat($val['issuedDate']);
                    }
                }
            }
            // Specialities
            if (!empty($doctorDataFromRevision['specialities'])) {
                foreach ($doctorDataFromRevision['specialities'] as &$val) {
                    if (isset($val['attestationDate'])) {
                        $val['attestationDate'] = convertToAppDateFormat($val['attestationDate']);
                    }
                    if (isset($val['validToDate'])) {
                        $val['validToDate'] = convertToAppDateFormat($val['validToDate']);
                    }
                }
            }
            // Qualifications
            if (!empty($doctorDataFromRevision['qualifications'])) {
                foreach ($doctorDataFromRevision['qualifications'] as &$val) {
                    if (isset($val['issuedDate'])) {
                        $val['issuedDate'] = convertToAppDateFormat($val['issuedDate']);
                    }
                    if (isset($val['validTo'])) {
                        $val['validTo'] = convertToAppDateFormat($val['validTo']);
                    }
                }
            }
            // Science Degree
            if (!empty($doctorDataFromRevision['scienceDegree'])) {
                if (isset($doctorDataFromRevision['scienceDegree']['issuedDate'])) {
                    $doctorDataFromRevision['scienceDegree']['issuedDate'] = convertToAppDateFormat($doctorDataFromRevision['scienceDegree']['issuedDate']);
                }
            }

            // Professional lists are complete document snapshots, not index-based patches.
            $this->doctor = array_replace($this->doctor, $doctorDataFromRevision);
        }

        // --- Personal data (Party) ---
        if (!empty($revisionData['party'])) {
            $partyDataFromRevision = Arr::toCamelCase($revisionData['party']);

            if (isset($partyDataFromRevision['birthDate'])) {
                $partyDataFromRevision['birthDate'] = convertToAppDateFormat($partyDataFromRevision['birthDate']);
            }

            $this->party = array_merge($this->party, $partyDataFromRevision);
        }

        $this->syncPositionEntryMode();

        // --- Phones ---
        if (!empty($revisionData['phones'])) {
            $this->party['phones'] = Arr::toCamelCase($revisionData['phones']);
        }
    }

    /**
     * Hydrates the form from a Party model (for "Add Position").
     */
    private function hydrateFromParty(Party $party): void
    {
        $this->populatePartyData($party);

        $needsRevisionCheck = empty($this->documents);
        if ($needsRevisionCheck) {
            $latestRequest = $party->employeeRequests()->with('revision')->latest()->first();
            if ($latestRequest && $latestRequest->revision) {
                $revisionData = $latestRequest->revision->data;

                if (empty($this->documents) && !empty($revisionData['documents'])) {
                    $docs = Arr::toCamelCase($revisionData['documents']);

                    foreach ($docs as &$doc) {
                        if (isset($doc['issuedAt'])) {
                            $doc['issuedAt'] = convertToAppDateFormat($doc['issuedAt']);
                        }
                    }
                    $this->documents = $docs;
                }

                if (empty($this->party['phones'][0]['number']) && !empty($revisionData['phones'])) {
                    $this->party['phones'] = Arr::toCamelCase($revisionData['phones']);
                }
            }
        }
    }

    /**
     * Prepares and returns a FLAT array of all form data for the repository.
     */
    public function getPreparedData(): array
    {
        $formData = $this->all();

        // 1. Create a local formatter that does not touch the global helper
        // It converts the date to the format 'YYYY-MM-DD' (without time T00:00:00Z)
        $toApiDate = static function ($value) {
            if (empty($value)) {
                return null;
            }
            try {
                return Carbon::parse($value)->format('Y-m-d');
            } catch (Exception $e) {
                return null;
            }
        };

        // --- 1. Root fields ---
        $formData['startDate'] = $toApiDate($formData['startDate'] ?? null);
        $formData['endDate'] = $toApiDate($formData['endDate'] ?? null);
        if (($formData['divisionId'] ?? null) === '') {
            $formData['divisionId'] = null;
        }

        // --- 2. Identity (Party) ---
        if (isset($formData['party']['birthDate'])) {
            $formData['party']['birthDate'] = $toApiDate($formData['party']['birthDate']);
        }

        // --- 3. Documents ---
        if (!empty($formData['documents'])) {
            foreach ($formData['documents'] as $key => $doc) {
                if (isset($doc['issuedAt'])) {
                    $formData['documents'][$key]['issuedAt'] = $toApiDate($doc['issuedAt']);
                }
            }
        }

        // --- 4. Doctor Data ---

        // Educations
        if (!empty($formData['doctor']['educations'])) {
            foreach ($formData['doctor']['educations'] as $key => $edu) {
                $formData['doctor']['educations'][$key]['issuedDate'] = $toApiDate($edu['issuedDate'] ?? null);
            }
        }

        // Qualifications
        if (!empty($formData['doctor']['qualifications'])) {
            foreach ($formData['doctor']['qualifications'] as $key => $qual) {
                $formData['doctor']['qualifications'][$key]['issuedDate'] = $toApiDate($qual['issuedDate'] ?? null);
                $formData['doctor']['qualifications'][$key]['validTo'] = $toApiDate($qual['validTo'] ?? null);
            }
        }

        // Science Degree
        if (!empty($formData['doctor']['scienceDegree']['issuedDate'])) {
            $formData['doctor']['scienceDegree']['issuedDate'] = $toApiDate($formData['doctor']['scienceDegree']['issuedDate']);
        }

        // Specialities
        if (!empty($formData['doctor']['specialities'])) {
            foreach ($formData['doctor']['specialities'] as $key => $spec) {
                $formData['doctor']['specialities'][$key]['attestationDate'] = $toApiDate($spec['attestationDate'] ?? null);
                $formData['doctor']['specialities'][$key]['validToDate'] = $toApiDate($spec['validToDate'] ?? null);
            }
        }

        // --- 5. Formatting & Cleanup ---
        $partyData = $formData['party'] ?? [];
        unset($formData['party']);
        $formData = array_merge($formData, $partyData);

        unset(
            $formData['existingPartyId'],
            $formData['positionIsCustom'],
            $formData['knedp'],
            $formData['keyContainer'],
            $formData['password']
        );

        return Arr::toSnakeCase($formData);
    }

    /**
     * Resets the form to its default state.
     */
    public function reset(...$properties): void
    {
        parent::reset(...$properties);
    }
}
