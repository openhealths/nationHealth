<?php

declare(strict_types=1);

namespace App\Livewire\Person\Forms;

use App\Classes\eHealth\EHealth;
use App\Core\BaseForm;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\VerificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Person\Person;
use App\Models\Relations\AuthenticationMethod as AuthenticationMethodModel;
use App\Rules\AlphaNumericWithSymbols;
use App\Rules\EightDigitsHyphenFiveDigits;
use App\Rules\ExcludeEmptyAddressRegion;
use App\Rules\InDictionary;
use App\Rules\NameFields;
use App\Rules\PhoneNumber;
use App\Rules\TwoLettersFourToSixDigitsOrComplex;
use App\Rules\TwoLettersSixDigits;
use App\Rules\Zip;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PersonForm extends BaseForm
{
    public const array EXPIRATION_DATE_REQUIRED_DOCUMENT_TYPES = [
        'NATIONAL_ID',
        'COMPLEMENTARY_PROTECTION_CERTIFICATE',
        'PERMANENT_RESIDENCE_PERMIT',
        'REFUGEE_CERTIFICATE',
        'TEMPORARY_CERTIFICATE',
        'TEMPORARY_PASSPORT',
    ];
    public const string EXPIRATION_DATE_ISSUED_AT_CONDITIONAL_TYPE = 'PERMANENT_RESIDENCE_PERMIT';
    public const string EXPIRATION_DATE_ISSUED_AT_REQUIRED_FROM = '2018-06-01';

    // For search
    public string $language = 'uk';
    public string $firstName = '';
    public string $lastName = '';
    public bool $noLastName = false;
    public string $birthDate = '';
    public string $secondName = '';
    public string $taxId = '';
    public string $phoneNumber = '';
    public string $documentType = '';
    public string $documentNumber = '';

    public array $person = [
        'names' => [
            [
                'language' => 'uk',
                'noLastName' => false,
                'lastName' => null,
                'firstName' => null,
                'secondName' => null,
            ],
        ],
        'documents' => [],
        'phones' => [['type' => null, 'number' => null]],
        'emergencyContact' => [
            'phones' => [['type' => null, 'number' => null]],
        ],
        'confidantPerson' => ['documentsRelationship' => []],
        'authenticationMethods' => [['type' => null]],
        // The flag has to be answered, and null is reserved for a person with a foreign document who has
        // no Ukrainian tax number to refuse in the first place
        'noTaxId' => false,
    ];

    public array $addresses = [];

    /**
     * Mark 'the patient was informed about the purpose and grounds of processing their personal data'. Starts
     * unanswered, the user ticks it on the leaflet shown before the person request is sent.
     *
     * @var bool
     */
    public bool $processDisclosureDataConsent = false;

    /**
     * Mark 'information from the leaflet was communicated to the patient'
     *
     * @var bool
     */
    public bool $patientSigned = false;

    public ?string $authorizeWith = null;

    public string $verificationCode = '';

    public array $uploadedDocuments = [];

    private int $personAge;

    public function rulesForCreate(): array
    {
        $createRules = [
            'person.confidantPerson' => ['nullable', 'array'],
            'person.confidantPerson.personId' => [
                'nullable',
                'uuid',
                'required_with:person.confidantPerson.documentsRelationship',
            ],
            'person.confidantPerson.documentsRelationship' => [
                'nullable',
                'array',
                'required_with:person.confidantPerson.personId',
            ],
            'person.confidantPerson.documentsRelationship.*.type' => [
                'required',
                'string',
                new InDictionary('DOCUMENT_RELATIONSHIP_TYPE'),
            ],
            'person.confidantPerson.documentsRelationship.*.number' => ['required', 'string', 'max:255'],
            'person.confidantPerson.documentsRelationship.*.issuedBy' => ['nullable', 'string', 'max:255'],
            'person.confidantPerson.documentsRelationship.*.issuedAt' => [
                'nullable',
                'date',
                'before_or_equal:today',
                'after_or_equal:person.birthDate',
            ],
            'person.confidantPerson.documentsRelationship.*.activeTo' => ['nullable', 'date', 'after:today'],

            'person.authenticationMethods' => ['required', 'array', 'max:1'],
            'person.authenticationMethods.*.type' => ['required', new InDictionary('AUTHENTICATION_METHOD')],
            'person.authenticationMethods.*.phoneNumber' => [
                'nullable',
                'required_if:person.authenticationMethods.*.type,OTP',
                new PhoneNumber(),
            ],
            'person.authenticationMethods.*.value' => [
                'nullable',
                'required_if:person.authenticationMethods.*.type,THIRD_PERSON',
                'string',
            ],
            'person.authenticationMethods.*.alias' => [
                'nullable',
                'required_if:person.authenticationMethods.*.type,THIRD_PERSON',
                'string',
            ],
        ];

        $birthDate = $this->pastBirthDate();

        if ($birthDate !== null) {
            $this->personAge = $birthDate->age;

            $this->validateNecessityOfConfidantPerson();
        }

        if (!empty($this->person['confidantPerson']['documentsRelationship'])) {
            $this->addNumberDocumentsRelationshipValidation($createRules);
            $this->validateBirthCertificateAge();
        }

        if (!empty($this->person['confidantPerson']['personId'])) {
            $this->validateConfidantPersonAuthenticationMethod();
        } else {
            $this->validateNonConfidantAuthenticationMethod();
        }

        return array_merge($this->basicRules(), $createRules);
    }

    /**
     * List of rules that used when updating person data.
     *
     * @param  string|null  $recordedTaxId  Tax number the patient record already has
     * @return array
     */
    public function rulesForUpdate(?string $recordedTaxId = null): array
    {
        $updateRules = [
            'person.id' => ['nullable', 'uuid'],
            'authorizeWith' => ['nullable', 'uuid'],
        ];

        $rules = array_merge($this->basicRules(), $updateRules);

        // Only a tax number the patient record does not have yet can be added, a recorded one stays as it is
        if (filled($recordedTaxId)) {
            $rules['person.taxId'] = ['required', 'string', Rule::in([$recordedTaxId])];
        }

        return $rules;
    }

    /**
     * Rules that used for create and update.
     *
     * @return array
     */
    protected function basicRules(): array
    {
        $expirationDateAfter = config('ehealth.person_documents.use_specific_expiration_date')
        && config('ehealth.person_documents.specific_expiration_date')
            ? config('ehealth.person_documents.specific_expiration_date')
            : 'today';

        $rules = [
            'person.names' => ['required', 'array', 'min:1'],
            'person.names.*.language' => ['required', 'distinct', new InDictionary('LANGUAGE')],
            'person.names.*.noLastName' => ['required', 'boolean'],
            'person.birthDate' => ['required', 'date_format:' . config('app.date_format'), 'before_or_equal:today'],
            'person.birthCountry' => ['required', 'string', 'max:255'],
            'person.birthSettlement' => ['required', 'string', 'max:255'],
            'person.gender' => ['required', 'string', new InDictionary('GENDER')],
            'person.unzr' => [
                'nullable',
                new EightDigitsHyphenFiveDigits(),
                Rule::requiredIf(function () {
                    return collect($this->person['documents'])
                        ->contains(static fn(array $document) => $document['type'] === 'NATIONAL_ID');
                }),
                Rule::prohibitedIf(function () {
                    $foreignTypes = config('ehealth.person_documents.identity_document_types_foreign');

                    return collect($this->person['documents'])
                        ->contains(
                            static fn(array $document): bool => in_array(
                                $document['type'] ?? null,
                                $foreignTypes,
                                true,
                            ),
                        );
                }),
            ],

            'person.documents' => ['required', 'array'],
            'person.documents.*.type' => ['required', 'string', 'distinct', new InDictionary('DOCUMENT_TYPE')],
            'person.documents.*.issuedBy' => ['required', 'string', 'max:255'],
            'person.documents.*.issuedAt' => [
                'required',
                'date_format:' . config('app.date_format'),
                'before_or_equal:today',
                'after_or_equal:person.birthDate',
            ],
            'person.documents.*.expirationDate' => [
                'nullable',
                'date_format:' . config('app.date_format'),
                "after:$expirationDateAfter",
            ],

            'person.noTaxId' => ['nullable', 'boolean'],
            'person.taxId' => ['nullable', 'numeric', 'digits:10'],
            'person.secret' => [
                'required',
                'string',
                'min:6',
                'max:255',
                'regex:/^(?!.*[ЫЪЭЁыъэё@%&$^#])[a-zA-ZА-ЯҐЇІЄа-яґїіє0-9№"!\^*)\]\[(._-].*$/u',
            ],
            'person.email' => ['nullable', 'email:filter', 'string'],
            'person.preferredWayCommunication' => ['nullable', Rule::in(['email', 'phone'])],

            'person.phones.*.type' => [
                'nullable',
                'string',
                'distinct',
                'required_with:person.phones.*.number',
                new InDictionary('PHONE_TYPE'),
            ],
            'person.phones.*.number' => [
                'nullable',
                'string',
                'regex:/^\+[0-9]{11,12}$/',
                'distinct',
                'required_with:person.phones.*.type',
            ],

            'person.addresses' => [
                'required',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $residenceAddresses = collect($value)->where('type', 'RESIDENCE');

                    $residenceType = dictionary()->basics()
                        ->byName('ADDRESS_TYPE')
                        ->asCodeDescription()
                        ->get('RESIDENCE');

                    if ($residenceAddresses->count() !== 1) {
                        $fail(__(
                            'validation.custom.person.single_residence_address_required',
                            ['type' => $residenceType],
                        ));

                        return;
                    }

                    if (!$this->hasForeignDocument() && !$residenceAddresses->contains('country', 'UA')) {
                        $fail(__(
                            'validation.custom.person.ua_residence_address_required',
                            ['type' => $residenceType],
                        ));
                    }
                },
            ],

            'person.emergencyContact.firstName' => ['required', 'min:1', 'max:255'],
            'person.emergencyContact.lastName' => ['nullable', 'min:1', 'max:255'],
            'person.emergencyContact.secondName' => ['nullable', 'min:1', 'max:255'],
            'person.emergencyContact.phones' => ['required', 'array', 'min:1'],
            'person.emergencyContact.phones.*.type' => ['required', 'string', 'distinct', new InDictionary('PHONE_TYPE')],
            'person.emergencyContact.phones.*.number' => ['required', 'string', 'regex:/^\+[0-9]{11,12}$/', 'distinct'],

            'processDisclosureDataConsent' => ['required', 'boolean:strict', Rule::in([true])],
            'patientSigned' => ['required', 'boolean:strict', Rule::in([false])],
        ];

        foreach ($this->person['addresses'] ?? [] as $index => $address) {
            $rules += $this->addressRules($index, ($address['country'] ?? 'UA') === 'UA');
        }

        $this->validateNoTaxIdFlag();
        $this->addNamesLastNameValidation($rules);
        $this->addNamesAlphabetValidation($rules);
        $this->addEmergencyContactNameValidation($rules);
        $this->addNamesLanguagePresenceValidation($rules);

        if (!empty($this->person['documents'])) {
            // Must run first: it is the only one that covers every document, and validated() rebuilds the
            // documents array in rule order, so a partial rule set first would emit it out of order as a JSON object
            $this->addIssuingCountryValidation($rules);
            $this->addExpirationDateRuleIfRequired($rules);
            $this->addNumberDocumentsValidation($rules);
            $this->validateForeignDocumentsExclusivity();
        }

        $birthDate = $this->pastBirthDate();

        if ($birthDate !== null) {
            $this->personAge = $birthDate->age;

            if (!empty($this->person['documents'])) {
                $this->validateDocumentsForMinorPerson();
                $this->validatePersonDocuments();
            }
        }

        return $rules;
    }

    /**
     * Rules of a single address. Its country decides both the alphabet the address is filled in and which of
     * its parts belong to the schema at all: the ones taken from the address registry are dropped from the
     * payload of an address abroad. Settlement type is a local Ukrainian-address field and is excluded from
     * the eHealth person-request payload, which does not accept it.
     *
     * @param  int  $index
     * @param  bool  $isUkraineAddress
     * @return array
     */
    protected function addressRules(int $index, bool $isUkraineAddress): array
    {
        // An address abroad is spelled in the Latin alphabet and carries no digits at all, its text fields
        // are matched against exactly this pattern on the eHealth side too
        $textPattern = $isUkraineAddress
            ? 'regex:/^(?!.*[ЫЪЭЁыъэё@%&$^#])[a-zA-ZА-ЯҐЇІЄа-яґїіє0-9№.,\'"()\/_\- ]+$/u'
            : 'regex:/^[A-Za-z\s.\-\/\']+$/u';

        $buildingPattern = $isUkraineAddress
            ? 'regex:/^[1-9]((?![ЫЪЭЁыъэё])()([А-ЯҐЇІЄа-яґїіє \/\'\-0-9])){0,20}$/u'
            : 'regex:/^[A-Za-z0-9\s\/-]+$/u';

        // An address abroad is typed in by hand, so it carries only the parts that are known
        $registryField = $isUkraineAddress ? 'required' : 'nullable';

        return [
            "person.addresses.$index.type" => ['required', new InDictionary('ADDRESS_TYPE')],
            "person.addresses.$index.country" => ['required', new InDictionary('COUNTRY')],
            "person.addresses.$index.area" => [$registryField, 'string', 'max:255', $textPattern],
            "person.addresses.$index.region" => [
                new ExcludeEmptyAddressRegion($this->person['addresses'][$index]['region'] ?? null),
                'nullable', 'string', 'max:255', $textPattern,
            ],
            "person.addresses.$index.settlement" => [$registryField, 'string', 'max:255', $textPattern],
            "person.addresses.$index.street" => ['nullable', 'string', 'max:255', $textPattern],
            "person.addresses.$index.settlementId" => $isUkraineAddress
                ? ['required', 'uuid']
                : ['exclude'],
            "person.addresses.$index.settlementType" => $isUkraineAddress
                ? ['nullable', new InDictionary('SETTLEMENT_TYPE')]
                : ['exclude'],
            "person.addresses.$index.streetType" => $isUkraineAddress
                ? ['nullable', new InDictionary('STREET_TYPE')]
                : ['exclude'],
            "person.addresses.$index.building" => ['nullable', $buildingPattern],
            "person.addresses.$index.apartment" => $isUkraineAddress
                ? ['nullable', 'string', 'max:255']
                : ['nullable', $buildingPattern],
            "person.addresses.$index.zip" => ['nullable', 'string', new Zip()],
        ];
    }

    /**
     * Rules for searching a person, where the selected language defines the alphabet allowed in the name fields.
     *
     * @return array
     */
    public function rulesForSearch(): array
    {
        $language = $this->language ?: 'uk';
        $documentNumberRules = ['nullable', 'required_with:documentType', 'string', 'max:100'];
        $documentNumberFormatRule = $this->documentNumberFormatRule($this->documentType);

        if ($documentNumberFormatRule !== null) {
            $documentNumberRules[] = $documentNumberFormatRule;
        }

        $this->validateSearchWithoutLastName();

        return [
            'language' => ['required', new InDictionary('LANGUAGE')],
            'firstName' => ['required', 'string', 'max:255', new NameFields($language)],
            'lastName' => $this->noLastName
                ? ['prohibited']
                : ['nullable', 'string', 'max:255', new NameFields($language)],
            'noLastName' => ['boolean'],
            'secondName' => ['nullable', 'string', 'max:255', new NameFields($language)],
            'birthDate' => ['required', 'date_format:' . config('app.date_format')],
            'taxId' => ['nullable', 'digits:10'],
            'phoneNumber' => ['nullable', 'string', 'min:13', 'max:13'],
            'documentType' => ['nullable', 'required_with:documentNumber', new InDictionary('DOCUMENT_TYPE')],
            'documentNumber' => $documentNumberRules,
        ];
    }

    /**
     * A search that omits the last name must be narrowed down by either a full document or the tax id.
     * Searching for a person who has no last name at all is exempt: it sends an empty last_name instead of omitting it.
     * Skipped until the mandatory fields are filled in, so that their own rules report first.
     *
     * @return void
     * @throws ValidationException
     */
    private function validateSearchWithoutLastName(): void
    {
        if (blank($this->firstName) || blank($this->birthDate)) {
            return;
        }

        if ($this->noLastName || filled($this->lastName) || filled($this->taxId)) {
            return;
        }

        if (filled($this->documentType) && filled($this->documentNumber)) {
            return;
        }

        throw ValidationException::withMessages([
            'form.lastName' => __('validation.custom.person.search_without_last_name_requires_document_or_tax_id'),
        ]);
    }

    /**
     * Rules for the SMS code that approves a request.
     *
     * @param  bool  $isCodeRequired  Whether the code must be typed in, or is left to the registry to ask for
     * @return array
     */
    public function rulesForApprove(bool $isCodeRequired = true): array
    {
        return ['verificationCode' => [$isCodeRequired ? 'required' : 'nullable', 'numeric', 'digits:4']];
    }

    /**
     * Rules for signing a person request or a preperson merge request, where the leaflet or consent form returned
     * by the approval has to be marked as signed by the patient on top of the signing credentials.
     *
     * @return array
     */
    public function rulesForSignPersonRequest(): array
    {
        return array_merge($this->signingRules(), [
            'patientSigned' => ['required', 'boolean:strict', Rule::in([true])],
        ]);
    }

    public function rulesForFiles(): array
    {
        return ['uploadedDocuments.*' => ['required', 'file', 'mimes:jpeg,jpg', 'max:10000']];
    }

    /**
     * Get validation rules for creating a confidant person relationship request.
     *
     * @param  bool  $hasLegalCapacityDocument  Whether the documents of the patient prove their own legal capacity
     * @param  array  $documentsRelationship
     * @return array
     */
    public function rulesForCreateNewConfidantPersonRelationshipRequest(
        bool $hasLegalCapacityDocument,
        array $documentsRelationship,
    ): array {
        return [
            'confidantPersonId' => [
                'required',
                'uuid',
                function (string $attribute, mixed $value, callable $fail) use ($hasLegalCapacityDocument): void {
                    if ($hasLegalCapacityDocument) {
                        $fail(__('validation.custom.person.confidant_prohibited_for_legally_capable_person'));

                        return;
                    }

                    if ($this->isRepresentedBy($value)) {
                        $fail(__('validation.custom.person.confidant_relationship_already_exists'));
                    }
                },
            ],
            ...$this->documentsRelationshipRules($documentsRelationship),
        ];
    }

    /**
     * Get validation rules for replacing the documents that confirm an existing confidant person relationship.
     *
     * @param  array  $documentsRelationship
     * @return array
     */
    public function rulesForUpdateConfidantPersonDocuments(array $documentsRelationship): array
    {
        return [
            'confidantPersonRelationUuid' => ['required', 'uuid'],
            ...$this->documentsRelationshipRules($documentsRelationship),
        ];
    }

    /**
     * Get validation messages for replacing the documents that confirm an existing confidant person relationship. A
     * stored document kept without being entered anew arrives without its number, as the registry returns it masked.
     *
     * @return array
     */
    public function messagesForUpdateConfidantPersonDocuments(): array
    {
        return [
            'documentsRelationship.*.type.distinct' => __('patients.api_errors.document_types_not_unique'),
            'documentsRelationship.*.number.required' => __('validation.custom.person.confidant_document_must_be_reentered'),
        ];
    }

    /**
     * Get validation rules for the documents that confirm a confidant person relationship, the same whether the
     * relationship is created or its documents are replaced.
     *
     * @param  array  $documentsRelationship
     * @return array
     */
    protected function documentsRelationshipRules(array $documentsRelationship): array
    {
        $rules = [
            'documentsRelationship' => ['required', 'array'],
            'documentsRelationship.*.type' => ['required', 'distinct', new InDictionary('DOCUMENT_RELATIONSHIP_TYPE')],
            'documentsRelationship.*.number' => ['required', 'string', 'max:255'],
            'documentsRelationship.*.issuedBy' => ['required', 'string', 'max:255'],
            'documentsRelationship.*.issuedAt' => ['required', 'date_format:' . config('app.date_format')],
            'documentsRelationship.*.activeTo' => ['nullable', 'date_format:' . config('app.date_format'), 'after:today'],
        ];

        foreach ($documentsRelationship as $key => $document) {
            if (($document['type'] ?? null) === 'BIRTH_CERTIFICATE') {
                $rules["documentsRelationship.$key.number"] = [
                    ...$rules['documentsRelationship.*.number'],
                    new AlphaNumericWithSymbols(),
                ];
            }
        }

        return $rules;
    }

    /**
     * Get validation rules for deactivating a confidant person relationship.
     *
     * @param  array  $documents
     * @return array
     */
    public function rulesForDeactivateConfidantPerson(array $documents): array
    {
        $rules = [
            'confidantPersonRelationUuid' => ['required', 'uuid'],
            'documents' => ['required', 'array'],
            'documents.*.type' => ['required', 'string', 'distinct', new InDictionary('DOCUMENT_RELATIONSHIP_TYPE')],
            'documents.*.number' => ['required', 'string', 'max:255'],
            'documents.*.issuedBy' => ['required', 'string', 'max:255'],
            'documents.*.issuedAt' => ['required', 'date_format:' . config('app.date_format')],
        ];

        foreach ($documents as $key => $document) {
            if (($document['type'] ?? null) === 'BIRTH_CERTIFICATE') {
                $rules["documents.$key.number"] = [...$rules['documents.*.number'], new AlphaNumericWithSymbols()];
            }
        }

        return $rules;
    }

    /**
     * Reason the found person cannot become the legal representative of the patient, or null when they can.
     * Besides the age and the relationships of the patient, the person must not be represented by someone
     * themselves and needs an active SMS authentication method.
     *
     * @param  array  $personData  The found person as the search returns it
     * @param  bool  $requiresVerification  Whether the person also has to be verified, which only the registration of a patient through them demands
     * @return string|null
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function confidantRejectionReason(array $personData, bool $requiresVerification = true): ?string
    {
        // The search leaves the birthdate out when it differs from the searched one, the request itself checks the age then
        if (!empty($personData['birthDate'])
            && CarbonImmutable::parse($personData['birthDate'])->age < config('ehealth.system_global_parameters.no_self_registration_age')) {
            return __('patients.age_insufficient_for_confidant_person');
        }

        if ($this->isRepresentedBy($personData['id'])) {
            return __('patients.confidant_person_already_represents_patient');
        }

        if ($requiresVerification) {
            $verificationStatus = EHealth::person()->getPersonVerificationDetails($personData['id'])
                ->validate()['verification_status'];

            // The overall verification status itself is never shown to the user, only that it does not suffice
            if ($verificationStatus !== VerificationStatus::VERIFIED->value) {
                return __('patients.confidant_person_not_verified');
            }
        }

        if (Person::isRepresentedByConfidant(
            EHealth::person()->getConfidantPersonRelationships($personData['id'])->validate(),
        )) {
            return __('patients.confidant_person_has_own_confidants');
        }

        if (!Person::hasActiveOtpAuthenticationMethod(EHealth::person()->getAuthMethods($personData['id'])->validate())) {
            return __('patients.confidant_person_has_no_otp_auth_method');
        }

        return null;
    }

    /**
     * Check whether the chosen confidant already represents the patient, which the registry answers with
     * "Confidant person relationship already exists" instead of a second relationship between the two.
     *
     * @param  string  $confidantPersonId
     * @return bool
     */
    public function isRepresentedBy(string $confidantPersonId): bool
    {
        return collect($this->person['confidantPersons'] ?? [])
            ->contains(static fn(array $relationship): bool => ($relationship['isActive'] ?? false)
                && ($relationship['person']['uuid'] ?? null) === $confidantPersonId);
    }

    /**
     * Check whether the patient holds a document proving their own legal capacity, which rules out
     * being represented by a confidant person.
     *
     * @return bool
     */
    public function hasLegalCapacityDocument(): bool
    {
        return !empty(array_intersect(
            array_column($this->person['documents'] ?? [], 'type'),
            config('ehealth.person_documents.person_legal_capacity_document_types'),
        ));
    }

    /**
     * Check whether the person data has to be additionally verified by the NHS employees.
     *
     * @return bool
     */
    public function needsNhsVerification(): bool
    {
        if (data_get($this->person, 'authenticationMethods.0.type') === AuthenticationMethod::OFFLINE->value) {
            return true;
        }

        $documentType = $this->personAge < config('ehealth.system_global_parameters.no_self_auth_age')
            ? 'BIRTH_CERTIFICATE_FOREIGN'
            : 'PERMANENT_RESIDENCE_PERMIT';

        foreach ($this->person['documents'] as $document) {
            if ($document['type'] === $documentType) {
                return true;
            }
        }

        return false;
    }

    /**
     * Name each document number after its own document, so an error tells the user which one is wrong, and
     * name the fields of every address, because the rules of an address are built for its position in the
     * list and no longer carry the wildcard the translations are keyed by.
     *
     * @return array
     */
    public function validationAttributes(): array
    {
        $attributes = [];

        $addressAttributes = collect(__('validation.attributes'))
            ->filter(static fn(mixed $name, string $key): bool => str_starts_with($key, 'person.addresses.*.'));

        foreach (array_keys($this->person['addresses'] ?? []) as $index) {
            foreach ($addressAttributes as $key => $name) {
                $attributes[str_replace('.*.', ".$index.", $key)] = $name;
            }
        }

        // A patient may have names in several languages, so each name field carries the language it is written in
        $languages = dictionary()->basics()->byName('LANGUAGE', false)->asCodeDescription();

        foreach ($this->person['names'] ?? [] as $index => $name) {
            $language = mb_strtolower((string) $languages->get($name['language'] ?? ''));

            foreach (['firstName', 'lastName', 'secondName'] as $field) {
                $fieldName = __("validation.attributes.person.$field");
                $attributes["person.names.$index.$field"] = $language === '' ? $fieldName : "$fieldName ($language)";
            }
        }

        $documentTypes = dictionary()->basics()->byName('DOCUMENT_TYPE', false)->asCodeDescription();

        foreach ($this->person['documents'] ?? [] as $index => $document) {
            if (blank($document['type'] ?? null)) {
                continue;
            }

            $attributes["person.documents.$index.number"] = __('validation.custom.person.document_number_of', [
                'document' => $documentTypes->get($document['type']),
            ]);
        }

        return $attributes;
    }

    public function messages(): array
    {
        $messages = [
            'person.unzr.required' => __('validation.custom.person.unzr_required_for_national_id'),
            'person.unzr.prohibited' => __('validation.custom.person.unzr_prohibited_for_foreign'),
            'person.secret.regex' => __('validation.custom.person.secret_format'),
            'person.taxId.required' => __('validation.custom.person.recorded_tax_id_unchangeable'),
            'person.taxId.in' => __('validation.custom.person.recorded_tax_id_unchangeable'),
            'person.documents.*.issuedAt.after_or_equal' => __('validation.custom.person.issued_at_before_birth_date'),
            'person.confidantPerson.documentsRelationship.*.issuedAt.after_or_equal' => __(
                'validation.custom.person.issued_at_before_birth_date',
            ),
            'person.confidantPerson.documentsRelationship.*.activeTo.after' => __(
                'validation.custom.person.expiration_date_in_future',
            ),
            'person.documents.*.type.distinct' => __('validation.custom.document_unique'),
            'person.documents.*.issuingCountry.required' => __('validation.custom.person.issuing_country_required'),
            'person.authenticationMethods.*.phoneNumber.required_if' => __(
                'validation.custom.person.otp_phone_number_required',
            ),
            'person.authenticationMethods.*.value.required_if' => __('validation.custom.person.third_person_value_required'),
            'person.authenticationMethods.*.alias.required_if' => __('validation.custom.person.third_person_alias_required'),
            'person.confidantPerson.documentsRelationship.required_with' => __(
                'validation.custom.person.confidant_documents_relationship_required',
            ),
            'person.addresses.*.settlementId.required' => __('validation.custom.person.settlement_must_be_picked'),
            'person.addresses.*.settlementId.uuid' => __('validation.custom.person.settlement_must_be_picked'),
            'person.names.min' => __('validation.custom.person.names_min'),
            'person.names.*.language.distinct' => __('validation.custom.person.names_language_distinct'),
            'person.names.*.lastName.required' => __('validation.custom.person.no_last_name_false_requires_last_name'),
            'person.names.*.lastName.prohibited' => __('validation.custom.person.no_last_name_true_requires_empty'),
        ];

        $messages['person.documents.*.expirationDate.required_if'] = $this->getExpirationDateRequiredMessage();
        $messages['person.documents.*.expirationDate.required'] = $this->getExpirationDateRequiredMessage();
        $messages['person.documents.*.expirationDate.after'] = $this->getExpirationDateFutureMessage();

        return array_merge($messages, $this->getIssuingCountryMessages());
    }

    /**
     * Build per-document issuing_country messages that name the document type.
     *
     * @return array
     */
    private function getIssuingCountryMessages(): array
    {
        $uaOnlyTypes = config('ehealth.person_documents.document_types_issuing_country_ua_only');
        $notUaTypes = config('ehealth.person_documents.document_types_issuing_country_not_ua');

        $documentTypes = dictionary()->basics()->byName('DOCUMENT_TYPE', false)->asCodeDescription();
        $messages = [];

        foreach ($this->person['documents'] ?? [] as $key => $document) {
            $type = $document['type'] ?? null;
            $documentType = $documentTypes->get($type);

            if (in_array($type, $notUaTypes, true)) {
                $messages["person.documents.$key.issuingCountry.not_in"]
                    = __('validation.custom.person.issuing_country_not_ua_for_type', ['document_type' => $documentType]);
            } elseif (in_array($type, $uaOnlyTypes, true)) {
                $messages["person.documents.$key.issuingCountry.in"]
                    = __(
                        'validation.custom.person.issuing_country_must_be_ua_for_type',
                        ['document_type' => $documentType],
                    );
            }
        }

        return $messages;
    }

    /**
     * Do expirationDate required if a specific document type was selected.
     *
     * @param  array  $rules
     * @return void
     */
    private function addExpirationDateRuleIfRequired(array &$rules): void
    {
        foreach ($this->person['documents'] as $index => $document) {
            if ($this->isExpirationDateRequiredForDocument($document)) {
                $rules["person.documents.$index.expirationDate"][] = 'required';
            }
        }
    }

    /**
     * Message for the document expiration_date future rule, using the specific date when configured.
     *
     * @return string
     */
    private function getExpirationDateFutureMessage(): string
    {
        if (
            config('ehealth.person_documents.use_specific_expiration_date')
            && config('ehealth.person_documents.specific_expiration_date')
        ) {
            return __('validation.custom.person.expiration_date_after_specific', [
                'date' => config('ehealth.person_documents.specific_expiration_date'),
            ]);
        }

        return __('validation.custom.person.expiration_date_in_future');
    }

    /**
     * Message for the document expiration_date required rule, naming the document type that triggered it.
     *
     * @return string
     */
    private function getExpirationDateRequiredMessage(): string
    {
        if (!empty($this->person['documents'])) {
            foreach ($this->person['documents'] as $document) {
                if (
                    empty($document['expirationDate'])
                    && $this->isExpirationDateRequiredForDocument($document)
                ) {
                    return __(
                        'validation.custom.person.expiration_date_required_for_type',
                        [
                            'document_type' => dictionary()->basics()
                                ->byName('DOCUMENT_TYPE', false)
                                ->asCodeDescription()
                                ->get($document['type']),
                        ],
                    );
                }
            }
        }

        return __('validation.custom.person.expiration_date_required_general');
    }

    /**
     * Determine whether a person document must have an expiration date.
     *
     * @param  array  $document
     * @return bool
     */
    private function isExpirationDateRequiredForDocument(array $document): bool
    {
        $documentType = $document['type'];

        if (!in_array($documentType, self::EXPIRATION_DATE_REQUIRED_DOCUMENT_TYPES, true)) {
            return false;
        }

        if ($documentType !== self::EXPIRATION_DATE_ISSUED_AT_CONDITIONAL_TYPE) {
            return true;
        }

        return $this->issuedAtRequiresExpirationDate($document['issuedAt'] ?? null);
    }

    /**
     * Check whether a conditional document issue date falls on or after the eHealth cutoff.
     *
     * @param  string|null  $issuedAt
     * @return bool
     */
    private function issuedAtRequiresExpirationDate(?string $issuedAt): bool
    {
        return $this->parseExactDate($issuedAt)?->greaterThanOrEqualTo(
            CarbonImmutable::parse(self::EXPIRATION_DATE_ISSUED_AT_REQUIRED_FROM)->startOfDay(),
        ) ?? false;
    }

    /**
     * Add validation for document numbers based on different document types.
     * Foreign identity documents are skipped: their number is not validated.
     *
     * @param  array  $rules
     * @return void
     */
    private function addNumberDocumentsValidation(array &$rules): void
    {
        $foreignTypes = config('ehealth.person_documents.identity_document_types_foreign');

        foreach ($this->person['documents'] as $key => $document) {
            $rules["person.documents.$key.number"] = ['required', 'string', 'max:100'];

            // Foreign identity documents keep the rules above, but have no fixed number format to check against
            if (in_array($document['type'], $foreignTypes, true)) {
                continue;
            }

            $formatRule = $this->documentNumberFormatRule($document['type']);

            if ($formatRule !== null) {
                $rules["person.documents.$key.number"][] = $formatRule;
            }
        }
    }

    /**
     * Get the number format rule that matches the given document type, or null when the type has no fixed format.
     *
     * @param  string  $documentType
     * @return mixed
     */
    private function documentNumberFormatRule(string $documentType): mixed
    {
        return match ($documentType) {
            'PASSPORT', 'REFUGEE_CERTIFICATE', 'COMPLEMENTARY_PROTECTION_CERTIFICATE' => new TwoLettersSixDigits(),
            'NATIONAL_ID' => 'digits:9',
            'BIRTH_CERTIFICATE', 'TEMPORARY_PASSPORT', 'CHILD_BIRTH_CERTIFICATE', 'MARRIAGE_CERTIFICATE',
            'DIVORCE_CERTIFICATE' => new AlphaNumericWithSymbols(),
            'TEMPORARY_CERTIFICATE' => new TwoLettersFourToSixDigitsOrComplex(),
            'BIRTH_CERTIFICATE_FOREIGN', 'PERMANENT_RESIDENCE_PERMIT' => 'string',
            default => null,
        };
    }

    /**
     * Add validation for document numbers based on different document types.
     *
     * @param  array  $rules
     * @return void
     */
    private function addNumberDocumentsRelationshipValidation(array &$rules): void
    {
        foreach ($this->person['confidantPerson']['documentsRelationship'] as $key => $document) {
            if ($document['type'] === 'BIRTH_CERTIFICATE') {
                $rules["person.confidantPerson.documentsRelationship.$key.number"] = [
                    ...$rules['person.confidantPerson.documentsRelationship.*.number'],
                    new AlphaNumericWithSymbols(),
                ];
            }
        }
    }

    /**
     * Birthdate the age of the person is counted from. An empty, malformed or future one gives no age to check
     * against, the birthdate rule reports it instead.
     *
     * @return CarbonImmutable|null
     */
    protected function pastBirthDate(): ?CarbonImmutable
    {
        $birthDate = $this->parseExactDate($this->person['birthDate'] ?? null);

        return $birthDate?->isFuture() ? null : $birthDate;
    }

    /**
     * Read a date entered in the form. A day the month does not have, like 31.02, would silently move to the next
     * month, so it is not accepted as a date.
     *
     * @param  string|null  $value
     * @return CarbonImmutable|null
     */
    protected function parseExactDate(?string $value): ?CarbonImmutable
    {
        $format = config('app.date_format');

        if (!CarbonImmutable::canBeCreatedFromFormat($value, $format)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat("!$format", $value);

        return $date->format($format) === $value ? $date : null;
    }

    /**
     * Validate birth certificate documents based on person age for relationship documents
     *
     * @return void
     */
    protected function validateBirthCertificateAge(): void
    {
        $personAge = $this->pastBirthDate()?->age;

        if ($personAge === null) {
            return;
        }

        foreach ($this->person['confidantPerson']['documentsRelationship'] as $document) {
            if ($personAge >= config('ehealth.system_global_parameters.person_full_legal_capacity_age')
                && in_array(
                    $document['type'],
                    ['BIRTH_CERTIFICATE', 'BIRTH_CERTIFICATE_FOREIGN'],
                    true,
                )
            ) {
                throw ValidationException::withMessages([
                    'form.person.confidantPerson.documentsRelationship' => __(
                        'validation.custom.person.invalid_relationship_document_for_age',
                    ),
                ]);
            }
        }
    }

    /**
     * When a confidant person is submitted, the single authentication method must be THIRD_PERSON, point at that confidant,
     * and the confidant must not already be a THIRD_PERSON in the system more than the third_person_limit global parameter allows.
     *
     * @return void
     */
    protected function validateConfidantPersonAuthenticationMethod(): void
    {
        $authenticationMethod = $this->person['authenticationMethods'][0] ?? [];
        $type = $authenticationMethod['type'] ?? null;

        // Let the required rule on person.authenticationMethods.*.type report a missing type first
        if (empty($type)) {
            return;
        }

        if ($type !== AuthenticationMethod::THIRD_PERSON->value) {
            throw ValidationException::withMessages([
                'form.person.authenticationMethods' => __(
                    'validation.custom.person.confidant_auth_method_must_be_third_person',
                ),
            ]);
        }

        if (($authenticationMethod['value'] ?? null) !== $this->person['confidantPerson']['personId']) {
            throw ValidationException::withMessages([
                'form.person.authenticationMethods' => __('validation.custom.person.confidant_must_be_third_person_value'),
            ]);
        }

        $thirdPersonLimit = config('ehealth.person_confidant_relationship.third_person_limit');

        $thirdPersonCount = AuthenticationMethodModel::query()
            ->whereType(AuthenticationMethod::THIRD_PERSON)
            ->whereValue($authenticationMethod['value'])
            ->where(static function (Builder $query): void {
                $query->whereNull('ehealth_ended_at')
                    ->orWhere('ehealth_ended_at', '>', now());
            })
            ->count();

        if ($thirdPersonCount >= $thirdPersonLimit) {
            throw ValidationException::withMessages([
                'form.person.authenticationMethods' => __(
                    'validation.custom.person.third_person_limit_exceeded',
                    ['limit' => $thirdPersonLimit],
                ),
            ]);
        }
    }

    /**
     * When no confidant person is submitted, the single authentication method must be OTP or OFFLINE.
     *
     * @return void
     */
    protected function validateNonConfidantAuthenticationMethod(): void
    {
        $authenticationMethod = $this->person['authenticationMethods'][0] ?? [];
        $type = $authenticationMethod['type'] ?? null;

        // Let the required rule on person.authenticationMethods.*.type report a missing type first
        if (empty($type)) {
            return;
        }

        if (!in_array($type, [AuthenticationMethod::OTP->value, AuthenticationMethod::OFFLINE->value], true)) {
            throw ValidationException::withMessages([
                'form.person.authenticationMethods' => __('validation.custom.person.non_confidant_auth_method_invalid'),
            ]);
        }
    }

    /**
     * Do tax_id required if no_tax_id = false and persons age is above the self-authentication age.
     *
     * @return void
     */
    protected function validateNoTaxIdFlag(): void
    {
        $noTaxId = $this->person['noTaxId'] ?? null;
        $taxIdFilled = !empty($this->person['taxId']);

        // no_tax_id = true (refused the tax_id) must not carry a tax_id
        if ($noTaxId === true && $taxIdFilled) {
            throw ValidationException::withMessages([
                'form.person.taxId' => __('validation.custom.person.no_tax_id_true_requires_empty_tax_id'),
            ]);
        }

        // a filled tax_id requires no_tax_id = false
        if ($taxIdFilled && $noTaxId !== false) {
            throw ValidationException::withMessages([
                'form.person.noTaxId' => __('validation.custom.person.tax_id_requires_no_tax_id_false'),
            ]);
        }

        // no_tax_id = false above the self-auth age requires a tax_id
        if ($noTaxId === false
            && !$taxIdFilled
            && $this->pastBirthDate()?->age > config('ehealth.system_global_parameters.no_self_auth_age')) {
            throw ValidationException::withMessages([
                'form.person.taxId' => __('validation.custom.person.no_tax_id_false_requires_tax_id'),
            ]);
        }

        $hasForeignDocument = $this->hasForeignDocument();

        // a foreign document without a tax_id has nothing to refuse, so the flag stays undefined
        if ($hasForeignDocument && !$taxIdFilled && $noTaxId !== null) {
            throw ValidationException::withMessages([
                'form.person.noTaxId' => __('validation.custom.person.no_tax_id_must_be_null_for_foreign'),
            ]);
        }

        // a non-foreign document requires a defined no_tax_id
        if (!$hasForeignDocument && $noTaxId === null) {
            throw ValidationException::withMessages([
                'form.person.noTaxId' => __('validation.custom.person.no_tax_id_cannot_be_null'),
            ]);
        }
    }

    /**
     * The issuing_country field is driven by chart parameters per document type:
     * UA-only types require UA, not-UA types require any other country from ISSUING_COUNTRY, and the remaining types leave the field empty.
     *
     * @param  array  $rules
     * @return void
     */
    protected function addIssuingCountryValidation(array &$rules): void
    {
        $uaOnlyTypes = config('ehealth.person_documents.document_types_issuing_country_ua_only');
        $notUaTypes = config('ehealth.person_documents.document_types_issuing_country_not_ua');

        foreach ($this->person['documents'] as $key => $document) {
            $type = $document['type'] ?? null;

            $rules["person.documents.$key.issuingCountry"] = match (true) {
                in_array($type, $notUaTypes, true) => ['required', new InDictionary('ISSUING_COUNTRY'), 'not_in:UA'],
                in_array($type, $uaOnlyTypes, true) => ['required', 'in:UA'],
                // Outside both configurations any country is allowed, but the field itself is still required
                default => ['required', new InDictionary('ISSUING_COUNTRY')],
            };
        }
    }

    /**
     * When a foreign identity document is present, the documents array must contain only foreign types.
     *
     * @return void
     */
    protected function validateForeignDocumentsExclusivity(): void
    {
        $foreignTypes = config('ehealth.person_documents.identity_document_types_foreign');
        $submittedTypes = array_column($this->person['documents'], 'type');

        if (empty(array_intersect($submittedTypes, $foreignTypes))) {
            return;
        }

        $invalidTypes = array_diff($submittedTypes, $foreignTypes);

        if (!empty($invalidTypes)) {
            $documentTypes = dictionary()->basics()->byName('DOCUMENT_TYPE', false)->asCodeDescription();
            $translateTypes = static fn(array $types): string => implode(', ', array_map(
                static fn(string $type): ?string => $documentTypes->get($type),
                $types,
            ));

            throw ValidationException::withMessages([
                'form.person.documents' => __('validation.custom.person.only_foreign_documents_allowed', [
                    'allowed_types' => $translateTypes($foreignTypes),
                    'invalid_types' => $translateTypes($invalidTypes),
                ]),
            ]);
        }
    }

    /**
     * Apply the alphabet rule to each name group according to its selected language.
     *
     * @param  array  $rules
     * @return void
     */
    protected function addNamesAlphabetValidation(array &$rules): void
    {
        foreach ($this->person['names'] ?? [] as $index => $name) {
            $language = $name['language'] ?? 'uk';

            if (!filter_var($name['noLastName'] ?? false, FILTER_VALIDATE_BOOL)) {
                $rules["person.names.$index.lastName"][] = new NameFields($language);
            }

            $rules["person.names.$index.firstName"] = ['required', 'min:1', 'max:255', new NameFields($language)];
            $rules["person.names.$index.secondName"] = ['nullable', 'min:1', 'max:255', new NameFields($language)];
        }
    }

    /**
     * The emergency contact name fields accept both Latin and Cyrillic letters when the person carries a foreign
     * identity document, and Cyrillic-only otherwise. In both cases a name can't end with a special character or
     * repeat one twice in a row.
     *
     * @param  array  $rules
     * @return void
     */
    protected function addEmergencyContactNameValidation(array &$rules): void
    {
        $nameRules = [
            $this->hasForeignDocument()
                ? 'regex:/^[A-Za-zА-ЩЬЮЯҐЄІЇа-щьюяґєії\s\.\-\/\']+$/u'
                : 'regex:/^[А-ЩЬЮЯҐЄІЇа-щьюяґєії\s\.\-\/\']+$/u',
            'not_regex:/[\s\-\/\']$/u',
            'not_regex:/([\s\.\-\/\'])\1/u',
        ];

        array_push($rules['person.emergencyContact.firstName'], ...$nameRules);
        array_push($rules['person.emergencyContact.lastName'], ...$nameRules);
        array_push($rules['person.emergencyContact.secondName'], ...$nameRules);
    }

    /**
     * Whether the submitted documents include an identity document type from IDENTITY_DOCUMENT_TYPES_FOREIGN.
     *
     * @return bool
     */
    protected function hasForeignDocument(): bool
    {
        $foreignTypes = config('ehealth.person_documents.identity_document_types_foreign');

        return collect($this->person['documents'] ?? [])
            ->contains(static fn(array $document): bool => in_array($document['type'] ?? null, $foreignTypes, true));
    }

    /**
     * The last_name field is required unless no_last_name is set, in which case it must be empty.
     *
     * @param  array  $rules
     * @return void
     */
    protected function addNamesLastNameValidation(array &$rules): void
    {
        foreach ($this->person['names'] ?? [] as $index => $name) {
            $rules["person.names.$index.lastName"] = filter_var($name['noLastName'] ?? false, FILTER_VALIDATE_BOOL)
                ? ['prohibited']
                : ['required', 'min:1', 'max:255'];
        }
    }

    /**
     * A names entry with language 'en' is required for foreign documents, and an entry with 'uk' for non-foreign
     * documents or when a foreign document is accompanied by a tax_id. Checked as a rule of the names list, so that
     * the errors of the name fields themselves are reported along with it.
     *
     * @param  array  $rules
     * @return void
     */
    protected function addNamesLanguagePresenceValidation(array &$rules): void
    {
        $rules['person.names'][] = function (string $attribute, mixed $value, Closure $fail): void {
            $foreignTypes = config('ehealth.person_documents.identity_document_types_foreign');
            $submittedTypes = array_column($this->person['documents'] ?? [], 'type');
            $hasForeignDocument = (bool) array_intersect($submittedTypes, $foreignTypes);

            $languages = array_column($this->person['names'] ?? [], 'language');

            if ($hasForeignDocument && !in_array('en', $languages, true)) {
                $fail(__('validation.custom.person.names_en_required_for_foreign'));

                return;
            }

            if (!$hasForeignDocument && !in_array('uk', $languages, true)) {
                $fail(__('validation.custom.person.names_uk_required'));

                return;
            }

            if ($hasForeignDocument && !empty($this->person['taxId']) && !in_array('uk', $languages, true)) {
                $fail(__('validation.custom.person.names_uk_required_with_tax_id'));
            }
        };
    }

    /**
     * Validate necessity of confidant person.
     *
     * @return void
     */
    protected function validateNecessityOfConfidantPerson(): void
    {
        // Below the self-registration age a confidant person is mandatory
        if (empty($this->person['confidantPerson']['personId'])
            && $this->personAge < config('ehealth.system_global_parameters.no_self_registration_age')) {
            throw ValidationException::withMessages([
                'form.person.confidantPerson' => __('validation.custom.person.confidant_person_required_for_children'),
            ]);
        }

        // Between the self-registration age and the full legal capacity age
        if ($this->personAge >= config('ehealth.system_global_parameters.no_self_registration_age')
            && $this->personAge < config('ehealth.system_global_parameters.person_full_legal_capacity_age')) {
            $personLegalCapacityDocumentTypes = config('ehealth.person_documents.person_legal_capacity_document_types');
            $hasLegalCapacityDocument = false;

            foreach ($this->person['documents'] as $document) {
                if (in_array($document['type'], $personLegalCapacityDocumentTypes, true)) {
                    $hasLegalCapacityDocument = true;
                    break;
                }
            }

            // if none of persons documents has type from PERSON_LEGAL_CAPACITY_DOCUMENT_TYPES config parameter - check that confidant_person is submitted
            if (!$hasLegalCapacityDocument && empty($this->person['confidantPerson']['personId'])) {
                throw ValidationException::withMessages([
                    'form.person.confidantPerson' => __('validation.custom.person.confidant_person_required_for_minor'),
                ]);
            }

            // Else if at least one of submitted person document types exist in PERSON_LEGAL_CAPACITY_DOCUMENT_TYPES config parameter - check that confidant_person is not submitted
            if ($hasLegalCapacityDocument && !empty($this->person['confidantPerson']['personId'])) {
                throw ValidationException::withMessages([
                    'form.person.confidantPerson' => __(
                        'validation.custom.person.confidant_prohibited_for_legally_capable_person',
                    ),
                ]);
            }
        }
    }

    /**
     * Check that document types BIRTH_CERTIFICATE or BIRTH_CERTIFICATE_FOREIGN are submitted if person age is below the self-authentication age.
     *
     * @return void
     */
    protected function validateDocumentsForMinorPerson(): void
    {
        if ($this->personAge < config('ehealth.system_global_parameters.no_self_auth_age')) {
            $requiredDocumentTypes = ['BIRTH_CERTIFICATE', 'BIRTH_CERTIFICATE_FOREIGN'];
            $hasRequiredDocument = false;

            foreach ($this->person['documents'] as $document) {
                if (in_array($document['type'], $requiredDocumentTypes, true)) {
                    $hasRequiredDocument = true;
                    break;
                }
            }

            if (!$hasRequiredDocument) {
                throw ValidationException::withMessages([
                    'form.person.documents' => __('validation.custom.person.birth_documents_required'),
                ]);
            }
        }
    }

    /**
     * Validate person documents.
     *
     * @return void
     */
    protected function validatePersonDocuments(): void
    {
        $personLegalCapacityDocumentTypes = config('ehealth.person_documents.person_legal_capacity_document_types');
        $personRegistrationDocumentTypes = config('ehealth.person_documents.person_registration_document_types');
        $selfAuthAgeDocumentTypes = config('ehealth.person_documents.self_auth_age_document_types');
        $noSelfAuthAgeDocumentTypes = config('ehealth.person_documents.no_self_auth_age_document_types');
        $documentTypes = dictionary()->basics()->byName('DOCUMENT_TYPE', false)->asCodeDescription();

        // Check submitted person document types exist in PERSON_REGISTRATION_DOCUMENT_TYPES config parameter
        // that contains values from DOCUMENT_TYPE dictionary
        $allAllowedTypes = array_merge($personLegalCapacityDocumentTypes, $personRegistrationDocumentTypes);

        foreach ($this->person['documents'] as $document) {
            // A type missing from the dictionary has no name to show here, the document type rule reports it
            if ($documentTypes->has($document['type']) && !in_array($document['type'], (array) $allAllowedTypes, true)) {
                throw ValidationException::withMessages([
                    'form.person.documents' => __(
                        'validation.custom.person.document_type_not_allowed',
                        ['document_type' => $documentTypes->get($document['type'])],
                    ),
                ]);
            }
        }

        // Check document types from PERSON_LEGAL_CAPACITY_DOCUMENT_TYPES config parameter (that prove persons legal capacity) are not submitted
        // if persons age is less than no_self_registration_age global parameter or greater than person_full_legal_capacity_age global parameter
        if ($this->personAge < config('ehealth.system_global_parameters.no_self_registration_age')
            || $this->personAge > config('ehealth.system_global_parameters.person_full_legal_capacity_age')) {
            foreach ($this->person['documents'] as $document) {
                if (in_array($document['type'], $personLegalCapacityDocumentTypes, true)) {
                    throw ValidationException::withMessages([
                        'form.person.documents' => __(
                            'validation.custom.person.document_type_not_allowed_for_person',
                            ['document_type' => $documentTypes->get($document['type'])],
                        ),
                    ]);
                }
            }
        }

        // If at least one document type from PERSON_LEGAL_CAPACITY_DOCUMENT_TYPES config parameter is submitted,
        // check that at least one document type from PERSON_REGISTRATION_DOCUMENT_TYPES is submitted
        $submittedLegalCapacityDocuments = array_intersect(
            array_column($this->person['documents'], 'type'),
            $personLegalCapacityDocumentTypes,
        );

        if (!empty($submittedLegalCapacityDocuments)) {
            $submittedRegistrationDocuments = array_intersect(
                array_column($this->person['documents'], 'type'),
                $personRegistrationDocumentTypes,
            );

            if (empty($submittedRegistrationDocuments)) {
                throw ValidationException::withMessages([
                    'form.person.documents' => __('validation.custom.person.registration_document_required'),
                ]);
            }

            // If at least one document type from PERSON_LEGAL_CAPACITY_DOCUMENT_TYPES config parameter is submitted,
            // check that at least one document type from PERSON_REGISTRATION_DOCUMENT_TYPES is submitted
            if (count($submittedLegalCapacityDocuments) > 1) {
                throw ValidationException::withMessages([
                    'form.person.documents' => __('validation.custom.person.only_one_legal_capacity_document'),
                ]);
            }
        }

        // Check that document types NATIONAL_ID and PASSPORT both do not exist in request
        $submittedTypes = array_column($this->person['documents'], 'type');
        $hasNationalId = in_array('NATIONAL_ID', $submittedTypes, true);
        $hasPassport = in_array('PASSPORT', $submittedTypes, true);

        if ($hasNationalId && $hasPassport) {
            throw ValidationException::withMessages([
                'form.person.documents' => __('validation.custom.person.national_id_passport_mutual_exclusion'),
            ]);
        }

        // Check if person age is below the self-authentication age every document type is in NO_SELF_AUTH_AGE_DOCUMENT_TYPES
        if ($this->personAge < config('ehealth.system_global_parameters.no_self_auth_age')) {
            $invalidTypes = array_diff($submittedTypes, $noSelfAuthAgeDocumentTypes);

            if (!empty($invalidTypes)) {
                $allowedTypesList = implode(', ', array_map(
                    static fn(string $type): ?string => $documentTypes->get($type),
                    $noSelfAuthAgeDocumentTypes,
                ));

                throw ValidationException::withMessages([
                    'form.person.documents' => __(
                        'validation.custom.person.invalid_document_types_for_minor',
                        ['years' => $this->personAge, 'allowed_types' => $allowedTypesList],
                    ),
                ]);
            }
        }

        // Check if person age is above the self-authentication age check existence SELF_AUTH_AGE_DOCUMENT_TYPES
        if ($this->personAge > config('ehealth.system_global_parameters.no_self_auth_age')) {
            $hasSelfAuthType = (bool) array_intersect($submittedTypes, $selfAuthAgeDocumentTypes);

            if (!$hasSelfAuthType) {
                $allowedTypesList = implode(', ', array_map(
                    static fn(string $type): ?string => $documentTypes->get($type),
                    $selfAuthAgeDocumentTypes,
                ));

                throw ValidationException::withMessages([
                    'form.person.documents' => __(
                        'validation.custom.person.invalid_document_types_for_age',
                        ['allowed_types' => $allowedTypesList],
                    ),
                ]);
            }
        }
    }
}
