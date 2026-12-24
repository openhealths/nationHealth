<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\PersonErrorTranslator;
use App\Contracts\ApiErrorTranslator;
use App\Core\Arr;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\AuthenticationMethodAction;
use App\Enums\Person\ConfidantPersonRelationshipRequestAction;
use App\Enums\Person\ConfidantPersonRelationshipRequestStatus;
use App\Enums\Person\MergedPersonStatus;
use App\Enums\Person\RelationType;
use App\Enums\Person\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Person\Person as PersonModel;
use App\Models\Preperson;
use App\Rules\InDictionary;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class Person extends Request
{
    protected const string URL = '/api/persons';
    protected const string URL_V2 = '/api/v2/persons';

    /**
     * Registries a person is verified against, mapped to the extra field each of them reports.
     *
     * @var array
     */
    protected const array VERIFICATION_SOURCES = [
        'drfo' => 'result',
        'dracs_death' => 'verification_comment',
        'dracs_birth' => 'verification_comment',
        'dracs_name_change' => 'verification_comment',
        'nhs' => 'verification_comment',
        'mvs_passport' => 'status',
        'dms_passport' => 'status',
        'unzr' => 'status',
        'legal_capacity' => null,
    ];

    /**
     * Search for a person by parameters.
     *
     * Pass no_last_name to look for a person who has no last name: it sends an empty last_name, which the API
     * treats differently from omitting the parameter. It is not sent itself, being an application-level flag.
     *
     * @param  array{
     *     language: string,
     *     first_name: string,
     *     last_name: string,
     *     no_last_name?: bool,
     *     second_name?: string,
     *     birth_date: string,
     *     tax_id?: string,
     *     phone_number?: string,
     *     document_type?: string,
     *     document_number?: string
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/search-for-a-person
     */
    public function searchForPersonByParams(array $query): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSearch(...));

        $query = $this->format($query, ['birthDate']);
        $searchesPersonWithoutLastName = Arr::pull($query, 'no_last_name');

        if ($searchesPersonWithoutLastName) {
            $query['last_name'] = '';
        }

        return $this->get(self::URL_V2, $query);
    }

    /**
     * This method allows to find all persons, which were merged with this person.
     * Also, this endpoint shows all the persons who enter the whole chain of merges to this person.
     *
     * @param  string  $uuid
     * @param  array{id: string, status?: value-of<Status>, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/search-person's-merged-persons
     */
    public function searchPersonsMergedPersons(string $uuid, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMergedPersons(...));
        $this->setMapper($this->mapMergedPersons(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query);

        return $this->get(self::URL . "/$uuid/merged_persons", $mergedQuery);
    }

    /**
     * This method is used to obtain full information about person by ID. This method is applicable only if there is an active approval of type 'person'.
     *
     * @param  string  $uuid
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/get-personal-data
     */
    public function getPersonalData(string $uuid): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePersonalData(...));

        return $this->get(self::URL_V2 . '/' . $uuid . '/personal_data');
    }

    /**
     * Re-send SMS to a person who approve creating or updating data about himself.
     *
     * @param  string  $id
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/get-person-authentication-methods
     */
    public function getAuthMethods(string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateAuthMethods(...));
        $this->setMapper($this->mapAuthMethods(...));

        return $this->get(self::URL . "/$id/authentication_methods", $query);
    }

    /**
     * Get current person's verification status and another information about it.
     *
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/persons/%7Bid%7D/verification
     */
    public function getPersonVerificationDetails(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePersonVerificationDetails(...));

        return $this->get(self::URL . "/$id/verification");
    }

    /**
     * Get cumulative and per-stream verification statuses of the persons who have an active declaration
     * with the given employee.
     *
     * @param  string  $employeeId
     * @param  array  $query  status, verification_status, page, page_size
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/get-persons-verification-statuses-list
     */
    public function getPersonsVerificationStatuses(string $employeeId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePersonsVerificationStatuses(...));
        $this->setDefaultPageSize();

        $statusesQuery = array_merge($this->options['query'], $query, ['employee_id' => $employeeId]);

        return $this->get(self::URL . '/verifications', $statusesQuery);
    }

    /**
     * Update the person verification status of the DRACS death or the DRACS name change stream.
     *
     * @param  string  $id
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/PATCH/api/persons/%7Bid%7D/verification
     */
    public function updateVerificationStatus(string $id, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePersonVerificationDetails(...));

        return $this->patch(self::URL . "/$id/verification", $data);
    }

    /**
     * Get list of active confidant person relationships.
     *
     * @param  string  $id
     * @param  array{is_expired?: bool, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/get-confidant-person-relationships
     */
    public function getConfidantPersonRelationships(string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateConfidantPersonRelationships(...));

        return $this->get(self::URL . "/$id/confidant_person_relationships", $query);
    }

    /**
     * Create new Confidant Person relationship request.
     *
     * @param  string  $id
     * @param  array{confidant_person_id: string, documents_relationship: array}  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/create-new-confidant-person-relationship-request
     */
    public function createConfidantRelationship(string $id, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateCreateConfidantRelationship(...));

        $data = $this->format($data, ['activeTo', 'issuedAt']);

        return $this->post(self::URL . "/$id/confidant_person_relationship_requests", $data);
    }

    /**
     * Deactivate new Confidant Person relationship request.
     *
     * @param  string  $id  Person identifier
     * @param  string  $relationshipId  Identifier of person relationship that will be deactivated
     * @param  array  $documentsRelationship
     * @param  string|null  $authorizeWith  Identifier of person's auth method
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/deactivate-confidant-person-relationship-request
     */
    public function deactivateConfidantRelationship(
        string $id,
        string $relationshipId,
        array $documentsRelationship,
        ?string $authorizeWith = null,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateCreateConfidantRelationship(...));

        $payload = [
            'confidant_person_relationship' => [
                'id' => $relationshipId,
                'documents_relationship' => $documentsRelationship,
            ],
        ];

        if (!is_null($authorizeWith)) {
            $payload['authorize_with'] = $authorizeWith;
        }

        $payload = $this->format($payload, ['issued_at', 'active_to']);

        return $this->post(self::URL . "/$id/confidant_person_relationship_requests/deactivate", $payload);
    }

    /**
     * Create a request to replace the documents that confirm an existing Confidant Person relationship.
     *
     * @param  string  $id  Person identifier
     * @param  string  $relationshipId  Identifier of person relationship whose documents are replaced
     * @param  array  $documentsRelationship
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/update-confidant-person-relationship-request
     */
    public function updateConfidantRelationship(
        string $id,
        string $relationshipId,
        array $documentsRelationship,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateCreateConfidantRelationship(...));

        $payload = $this->format([
            'confidant_person_relationship' => [
                'id' => $relationshipId,
                'documents_relationship' => $documentsRelationship,
            ],
        ], ['issuedAt', 'activeTo']);

        return $this->post(self::URL . "/$id/confidant_person_relationship_requests/update", $payload);
    }

    /**
     * Get list of previously created Confidant Person relationship requests.
     *
     * @param  string  $id
     * @param  array{status?: value-of<ConfidantPersonRelationshipRequestStatus>, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/get-confidant-person-relationship-requests-list
     */
    public function getConfidantPersonRelationshipRequestsList(
        string $id,
        array $query = [],
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateConfidantePersonRequests(...));
        $this->setDefaultPageSize();

        return $this->get(self::URL . "/$id/confidant_person_relationship_requests", $query);
    }

    /**
     * Get details of a previously created Confidant Person relationship request.
     *
     * @param  string  $id  Person ID
     * @param  string  $confidantPersonRelationshipRequestId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getConfidantPersonRelationshipRequestById(
        string $id,
        string $confidantPersonRelationshipRequestId,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateConfidantRelationshipRequest(...));

        return $this->get(
            self::URL . "/$id/confidant_person_relationship_requests/$confidantPersonRelationshipRequestId",
        );
    }

    /**
     * Approve previously created Confidant Person relationship request (creation or deactivation).
     *
     * @param  string  $id  Person ID
     * @param  string  $confidantPersonRelationshipRequestId  Confidant Person relationship request ID
     * @param  array{verification_code?: int}  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/approve-confidant-person-relationship-request
     */
    public function approveConfidantPersonRelationshipRequest(
        string $id,
        string $confidantPersonRelationshipRequestId,
        array $data = [],
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateConfidantRelationshipRequest(...));

        return $this->patch(
            self::URL . "/$id/confidant_person_relationship_requests/$confidantPersonRelationshipRequestId/actions/approve",
            $data ?: (object) $data,
        );
    }

    /**
     * Sign previously created Confidant Person relationship request.
     *
     * @param  string  $id  Person ID
     * @param  string  $confidantPersonRelationshipRequestId  Confidant Person relationship request ID
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/sign-confidant-person-relationship-request
     */
    public function signConfidantPersonRelationshipRequest(
        string $id,
        string $confidantPersonRelationshipRequestId,
        array $data = [],
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateSignConfidantRelationship(...));

        return $this->patch(
            self::URL . "/$id/confidant_person_relationship_requests/$confidantPersonRelationshipRequestId/actions/sign",
            $data,
        );
    }

    /**
     * Re-send SMS to confidant.
     *
     * @param  string  $id  Person ID
     * @param  string  $confidantPersonRelationshipRequestId
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/resend-authorization-otp-on-confidant-person-relationship
     */
    public function resendAuthOtpOnConfidantPersonRelationship(
        string $id,
        string $confidantPersonRelationshipRequestId,
        array $data = [],
    ): PromiseInterface|EHealthResponse {
        return $this->post(
            self::URL . "/$id/confidant_person_relationship_requests/$confidantPersonRelationshipRequestId/actions/resend_otp",
            $data,
        );
    }

    /**
     * Adding an authentication method to an existing person, update authentication method and delete it.
     *
     * @param  string  $id
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/create-authentication-method-request
     */
    public function createAuthMethod(string $id, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateCreateAuthMethod(...));

        return $this->post(self::URL . "/$id/authentication_method_requests", $data);
    }

    /**
     * Deactivation an auth method.
     *
     * @param  string  $id  Person UUID
     * @param  string  $authId  Auth method UUID
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/create-authentication-method-request
     */
    public function deactivateAuthMethod(string $id, string $authId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateCreateAuthMethod(...));

        $data = [
            'action' => AuthenticationMethodAction::DEACTIVATE->value,
            'authentication_method' => ['id' => $authId],
        ];

        return $this->post(self::URL . "/$id/authentication_method_requests", $data);
    }

    /**
     * Adding an authentication method to an existing person.
     *
     * @param  string  $id  Person identifier
     * @param  AuthenticationMethod  $type
     * @param  string|null  $phoneNumber
     * @param  string|null  $value
     * @param  string|null  $alias
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/create-authentication-method-request
     */
    public function insertAuthMethod(
        string $id,
        AuthenticationMethod $type,
        ?string $phoneNumber = null,
        ?string $value = null,
        ?string $alias = null,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateCreateAuthMethod(...));

        $authenticationMethod = Arr::whereNotNull([
            'type' => $type->value,
            'phone_number' => $phoneNumber,
            'value' => $value,
            'alias' => $alias,
        ]);

        $data = [
            'action' => AuthenticationMethodAction::INSERT->value,
            'authentication_method' => $authenticationMethod,
        ];

        return $this->post(self::URL . "/$id/authentication_method_requests", $data);
    }

    /**
     * Update an auth method alias.
     *
     * @param  string  $id  Person UUID
     * @param  string  $authId  Auth method UUID
     * @param  string  $alias
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/create-authentication-method-request
     */
    public function updateAuthMethod(string $id, string $authId, string $alias): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateCreateAuthMethod(...));

        $data = [
            'action' => AuthenticationMethodAction::UPDATE->value,
            'authentication_method' => [
                'id' => $authId,
                'alias' => $alias,
            ],
        ];

        return $this->post(self::URL . "/$id/authentication_method_requests", $data);
    }

    /**
     * Approve previously created Authentication method Request.
     *
     * @param  string  $id
     * @param  string  $requestId
     * @param  array{verification_code?: int}  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/approve-authentication-method-request
     */
    public function approveAuthMethod(string $id, string $requestId, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateApproveAuthMethod(...));

        return $this->patch(
            self::URL . "/$id/authentication_method_requests/$requestId/actions/approve",
            $data ?: (object) $data,
        );
    }

    /**
     * Re-send SMS to a person or third person.
     *
     * @param  string  $id
     * @param  string  $requestId
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/resend-authorization-otp-on-authentication-method-request
     */
    public function resendAuthOtp(string $id, string $requestId, array $data = []): PromiseInterface|EHealthResponse
    {
        return $this->post(self::URL . "/$id/authentication_method_requests/$requestId/actions/resend_otp", $data);
    }

    /**
     * Get the translator of the errors the person resource returns.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new PersonErrorTranslator();
    }

    protected function validateMergedPersons(EHealthResponse $response): array
    {
        $validator = Validator::make(self::replaceEHealthPropNames($response->getData()), [
            '*.uuid' => ['required', 'uuid'],
            '*.merge_person_id' => ['required', 'uuid'],
            '*.person_id' => ['required', 'uuid'],
            '*.status' => ['required', new Enum(MergedPersonStatus::class)],
            '*.ehealth_inserted_at' => ['required', 'date'],
            '*.ehealth_updated_at' => ['required', 'date'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    /**
     * Map the validated merged persons into database rows for the merged_persons table, stamping the identified
     * patient they belong to. The response only carries the eHealth identifier of the merged person, so it is
     * kept as is and resolved to the local person or preperson it stands for whenever that record already exists.
     *
     * @param  array  $mergedPersons
     * @param  int  $personId
     * @return array
     */
    protected function mapMergedPersons(array $mergedPersons, int $personId): array
    {
        $mergedUuids = array_column($mergedPersons, 'merge_person_id');
        $localPersonIds = PersonModel::whereIn('uuid', $mergedUuids)->pluck('id', 'uuid');
        $prepersonIds = Preperson::whereIn('uuid', $mergedUuids)->pluck('id', 'uuid');

        return collect($mergedPersons)
            ->map(static function (array $mergedPerson) use ($personId, $localPersonIds, $prepersonIds): array {
                $mergedUuid = $mergedPerson['merge_person_id'];
                unset($mergedPerson['merge_person_id']);

                return [
                    ...$mergedPerson,
                    'person_id' => $personId,
                    'merged_uuid' => $mergedUuid,
                    'merged_person_id' => $localPersonIds[$mergedUuid] ?? null,
                    'merged_preperson_id' => $prepersonIds[$mergedUuid] ?? null,
                ];
            })
            ->values()
            ->toArray();
    }

    protected function validateSearch(EHealthResponse $response): array
    {
        $data = $response->getData();

        $validator = Validator::make($data, [
            '*.birth_country' => ['required', 'string', 'max:255'],
            '*.birth_date' => ['nullable', 'date'],
            '*.birth_settlement' => ['required', 'string', 'max:255'],
            '*.names' => ['required', 'array', 'min:1'],
            '*.names.*.language' => ['required', 'string', 'max:255'],
            '*.names.*.first_name' => ['required', 'string', 'max:255'],
            '*.names.*.last_name' => ['nullable', 'string', 'max:255'],
            '*.names.*.second_name' => ['nullable', 'string', 'max:255'],
            '*.documents' => ['sometimes', 'array'],
            '*.documents.*.type' => ['required', new InDictionary('DOCUMENT_TYPE')],
            '*.documents.*.number' => ['required', 'string', 'max:255'],
            '*.gender' => ['required', new InDictionary('GENDER')],
            '*.id' => ['required', 'uuid'],
            '*.phones' => ['nullable', 'array'],
            '*.phones.*.number' => ['required', 'regex:/^\+[0-9]{11,12}$/'],
            '*.phones.*.type' => ['required', new InDictionary('PHONE_TYPE')],
            '*.tax_id' => ['nullable', 'digits:10'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateAuthMethods(EHealthResponse $response): array
    {
        $data = $response->getData();
        $thirdPerson = AuthenticationMethod::THIRD_PERSON->value;
        $notAvailable = AuthenticationMethod::NA->value;

        $replaced = self::replaceEHealthPropNames($data);

        $validator = Validator::make($replaced, [
            '*.uuid' => ["required_unless:*.type,$notAvailable", 'nullable', 'uuid'],
            '*.type' => ['required', 'string', Rule::in(AuthenticationMethod::values())],
            '*.alias' => ['nullable', 'string', 'max:255'],
            '*.ehealth_ended_at' => ['nullable', 'date'],
            '*.value' => ["required_if:*.type,$thirdPerson", 'nullable', 'uuid'],
            '*.phone_number' => ['nullable', 'string', 'max:255'],
            '*.reference' => ['nullable', 'array:type,phone_number'],
            '*.reference.type' => ['nullable', Rule::in(['OTP', 'OFFLINE', 'NA'])],
            '*.reference.phone_number' => ['nullable', 'string', 'max:255'],
            '*.confidant_person' => ['nullable', 'array'],
            '*.confidant_person.documents_person.*.number' => ['nullable', 'string', 'max:255'],
            '*.confidant_person.documents_person.*.type' => ['nullable', new InDictionary('DOCUMENT_TYPE')],
            '*.confidant_person.gender' => ['nullable', new InDictionary('GENDER')],
            '*.confidant_person.name' => ['nullable', 'string', 'max:255'],
            '*.confidant_person.uuid' => ['nullable', 'uuid'],
            '*.confidant_person.no_tax_id' => ['nullable', 'boolean:strict'],
            '*.confidant_person.phones.number' => ['nullable', 'string'],
            '*.confidant_person.tax_id' => ['nullable', 'string'],
            '*.confidant_person.unzr' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    /**
     * Rules of the per-registry verification results, shared by the single person and the list endpoints.
     *
     * Only the fields the application stores are listed, so that validation strips the rest of the payload.
     *
     * @param  string  $prefix  Where the details sit in the payload, e.g. 'details' or '*.details'
     * @return array
     */
    protected function personVerificationDetailsRules(string $prefix): array
    {
        $rules = [$prefix => ['required', 'array']];

        foreach (self::VERIFICATION_SOURCES as $source => $extraField) {
            $rules["$prefix.$source"] = ['present', 'array'];
            $rules["$prefix.$source.verification_status"] = [
                'required',
                new InDictionary('PERSON_VERIFICATION_STATUSES'),
            ];
            $rules["$prefix.$source.verification_reason"] = [
                'required',
                new InDictionary('PERSON_VERIFICATION_STATUS_REASONS'),
            ];

            if ($extraField === null) {
                continue;
            }

            $rules["$prefix.$source.$extraField"] = match ($extraField) {
                'verification_comment' => ['nullable', 'string'],
                'status' => ['nullable', 'numeric', new InDictionary('EIS_MVS_STATUS')],
                'result' => ['nullable', 'numeric', new InDictionary('DRFO_RESULT')],
            };
        }

        return $rules;
    }

    protected function validatePersonVerificationDetails(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'verification_status' => ['required', new InDictionary('PERSON_VERIFICATION_STATUSES')],
            ...$this->personVerificationDetailsRules('details'),
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    /**
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validatePersonsVerificationStatuses(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            '*.person_id' => ['required', 'uuid'],
            '*.person_status' => ['required', 'string', 'max:255'],
            '*.person_updated_at' => ['nullable', 'date'],
            '*.declaration_number' => ['nullable', 'string', 'max:255'],
            '*.declaration_status' => ['nullable', 'string', 'max:255'],
            '*.verification_status' => ['required', new InDictionary('PERSON_VERIFICATION_STATUSES')],
            ...$this->personVerificationDetailsRules('*.details'),
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateCreateAuthMethod(EHealthResponse $response): array
    {
        $data = $response->getData();
        $urgent = $response->getUrgent();
        $forValidate = array_merge($data, $urgent);

        $validator = Validator::make($forValidate, [
            'id' => ['required', 'uuid'],
            'channel' => ['required', 'string', 'max:255'],
            'status' => ['required', 'string', 'max:255'],
            'documents.*.type' => ['nullable', new InDictionary('DOCUMENT_TYPE')],
            'documents.*.url' => ['nullable', 'url'],
            'authentication_method_current.type' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateApproveAuthMethod(EHealthResponse $response): array
    {
        $data = $response->getData();

        $validator = Validator::make($data, [
            'channel' => ['required', 'string', 'max:255'],
            'id' => ['required', 'uuid'],
            'status' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    /**
     * Validate the answer to creating, updating or deactivating a confidant person relationship request. Its urgent
     * part names the scanned copies to upload and the authentication method the request is approved with, which the
     * caller reads next, so it is checked too.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateCreateConfidantRelationship(EHealthResponse $response): array
    {
        $validator = Validator::make(['urgent' => $response->getUrgent()], [
            'urgent' => ['required', 'array'],
            // The block is empty when the person has no active authentication method
            'urgent.authentication_method_current' => ['present', 'nullable', 'array'],
            'urgent.authentication_method_current.type' => [
                'required_with:urgent.authentication_method_current',
                Rule::in([AuthenticationMethod::OTP->value, AuthenticationMethod::OFFLINE->value]),
            ],
            'urgent.authentication_method_current.phone_number' => ['nullable', 'string'],
            'urgent.documents' => ['present', 'array'],
            'urgent.documents.*.type' => ['required', 'string'],
            'urgent.documents.*.url' => ['required', 'url'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        $validator->validate();

        return $this->validateConfidantRelationshipData($response, false);
    }

    /**
     * Validate the answer to signing a confidant person relationship request. It carries the action the request
     * was created with, and with it the part that belongs to that action: the confidant of a relationship that
     * starts, the relationship itself of the one that ends.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateSignConfidantRelationship(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'id' => ['required', 'uuid'],
            'action' => ['required', Rule::in(ConfidantPersonRelationshipRequestAction::values())],
            'status' => ['required', Rule::in(ConfidantPersonRelationshipRequestStatus::values())],
            'channel' => ['required', 'string'],
            'confidant_person_id' => [
                'required_if:action,' . ConfidantPersonRelationshipRequestAction::INSERT->value,
                'uuid',
            ],
            'confidant_person_relationship' => [
                'required_if:action,' . ConfidantPersonRelationshipRequestAction::DEACTIVATE->value,
                'array',
            ],
            'confidant_person_relationship.id' => [
                'required_if:action,' . ConfidantPersonRelationshipRequestAction::DEACTIVATE->value,
                'uuid',
            ],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    /**
     * Validate a confidant person relationship request as approving it or getting it by ID returns it. The request is
     * what the user signs, so it is returned whole once checked: a signature over only its validated part would not
     * match the request.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateConfidantRelationshipRequest(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'id' => ['required', 'uuid'],
            'status' => ['nullable', Rule::in(ConfidantPersonRelationshipRequestStatus::values())],
            'action' => ['nullable', Rule::in(ConfidantPersonRelationshipRequestAction::values())],
            'channel' => ['required', 'string'],
            'confidant_person_id' => ['nullable', 'uuid'],
            'documents_relationship' => ['nullable', 'array'],
            'documents_relationship.*.type' => ['required', 'string'],
            'documents_relationship.*.number' => ['required', 'string'],
            'documents_relationship.*.issued_by' => ['required', 'string'],
            'documents_relationship.*.issued_at' => ['required', 'string'],
            'documents_relationship.*.active_to' => ['nullable', 'string'],
            'confidant_person_relationship' => ['nullable', 'array'],
            'confidant_person_relationship.id' => ['required_with:confidant_person_relationship', 'uuid'],
            'confidant_person_relationship.documents_relationship' => [
                'required_with:confidant_person_relationship',
                'array',
            ],
            'authorize_with' => ['nullable', 'uuid'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        $validator->validate();

        return $response->getData();
    }

    protected function validateConfidantPersonRelationships(EHealthResponse $response): array
    {
        $replaced = self::replaceEHealthPropNames($response->getData());

        $validator = Validator::make($replaced, [
            '*.uuid' => ['required', 'uuid'],
            '*.active_to' => ['nullable', 'date'],
            '*.confidant_person' => ['required', 'array'],
            '*.confidant_person.person_id' => ['required', 'uuid'],
            '*.confidant_person.gender' => ['required', new InDictionary('GENDER')],
            '*.confidant_person.name' => ['required', 'string', 'max:255'],
            '*.confidant_person.no_tax_id' => ['required', 'boolean:strict'],
            '*.confidant_person.documents_person' => ['nullable', 'array'],
            '*.confidant_person.documents_person.*.number' => ['nullable', 'string', 'max:255'],
            '*.confidant_person.documents_person.*.type' => ['nullable', new InDictionary('DOCUMENT_TYPE')],
            '*.confidant_person.phones' => ['nullable', 'array'],
            '*.confidant_person.phones.*.number' => ['nullable', 'string', 'max:255'],
            '*.confidant_person.phones.*.type' => ['nullable', new InDictionary('PHONE_TYPE')],
            '*.confidant_person.tax_id' => ['nullable', 'string', 'max:255'],
            '*.confidant_person.unzr' => ['nullable', 'string', 'max:255'],
            '*.documents_relationship' => ['nullable', 'array'],
            '*.documents_relationship.*.number' => ['nullable', 'string', 'max:255'],
            '*.documents_relationship.*.type' => ['nullable', new InDictionary('DOCUMENT_RELATIONSHIP_TYPE')],
            '*.documents_relationship.*.issued_by' => ['nullable', 'string', 'max:255'],
            '*.documents_relationship.*.issued_at' => ['nullable', 'date'],
            '*.documents_relationship.*.active_to' => ['nullable', 'date'],
            '*.documents_relationship.*.record_type' => [
                'nullable',
                new InDictionary('DOCUMENT_RELATIONSHIP_RECORD_TYPE'),
            ],
            '*.relationship_verification_details' => ['nullable', 'array'],
            '*.relationship_verification_details.verification_comment' => ['nullable', 'string'],
            '*.relationship_verification_details.verification_reason' => [
                'nullable',
                new InDictionary('PERSONS_RELATIONSHIP_VERIFICATION_REASONS'),
            ],
            '*.relationship_verification_details.verification_status' => [
                'nullable',
                new InDictionary('PERSONS_RELATIONSHIP_VERIFICATION_STATUSES'),
            ],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validatePersonalData(EHealthResponse $response): array
    {
        $replaced = self::replaceEHealthPropNames($response->getData());

        $validator = Validator::make($replaced, [
            'addresses' => ['required', 'array', 'min:1'],
            'addresses.*.apartment' => ['nullable', 'string'],
            // An address abroad is typed in by hand and comes back with only the parts that were filled
            'addresses.*.area' => ['nullable', 'required_if:addresses.*.country,UA', 'string'],
            'addresses.*.building' => ['nullable', 'string'],
            'addresses.*.country' => ['required', 'string'],
            'addresses.*.region' => ['nullable', 'string'],
            'addresses.*.settlement' => ['nullable', 'required_if:addresses.*.country,UA', 'string'],
            // Part of the address schema for Ukrainian addresses only
            'addresses.*.settlement_id' => ['nullable', 'string'],
            'addresses.*.settlement_type' => ['nullable', 'string'],
            'addresses.*.street' => ['nullable', 'string'],
            'addresses.*.street_type' => ['nullable', 'string'],
            'addresses.*.type' => ['required', 'string'],
            'addresses.*.zip' => ['nullable', 'string'],

            'birth_country' => ['required', 'string'],
            'birth_date' => ['required', 'date'],
            'birth_settlement' => ['required', 'string'],

            'confidant_person' => ['nullable', 'array'],
            'confidant_person.*.relation_type' => ['required', 'string', new Enum(RelationType::class)],
            'confidant_person.*.first_name' => ['required', 'string', 'max:255'],
            'confidant_person.*.last_name' => ['required', 'string', 'max:255'],
            'confidant_person.*.second_name' => ['nullable', 'string', 'max:255'],
            'confidant_person.*.birth_date' => ['required', 'date'],
            'confidant_person.*.birth_country' => ['required', 'string'],
            'confidant_person.*.birth_settlement' => ['required', 'string'],
            'confidant_person.*.gender' => ['required', new InDictionary('GENDER')],
            'confidant_person.*.email' => ['nullable', 'email'],
            'confidant_person.*.tax_id' => ['nullable', 'string', 'max:255'],
            'confidant_person.*.secret' => ['required', 'string', 'max:255'],
            'confidant_person.*.unzr' => ['nullable', 'string', 'max:255'],
            'confidant_person.*.preferred_way_communication' => ['nullable', 'string', 'max:255'],
            'confidant_person.*.documents_person' => ['required', 'array', 'min:1'],
            'confidant_person.*.documents_person.*.type' => [
                'required',
                'string',
                'nullable',
                new InDictionary('DOCUMENT_TYPE'),
            ],
            'confidant_person.*.documents_person.*.number' => ['required', 'string'],
            'confidant_person.*.documents_person.*.issued_by' => ['nullable', 'string'],
            'confidant_person.*.documents_person.*.issued_at' => ['nullable', 'date_format:Y-m-d'],
            'confidant_person.*.documents_person.*.expiration_date' => ['nullable', 'date_format:Y-m-d'],
            'confidant_person.*.documents_relationship' => ['required', 'array', 'min:1'],
            'confidant_person.*.documents_relationship.*.type' => [
                'required',
                'string',
                'nullable',
                new InDictionary('DOCUMENT_TYPE'),
            ],
            'confidant_person.*.documents_relationship.*.number' => ['required', 'string'],
            'confidant_person.*.documents_relationship.*.issued_by' => ['nullable', 'string'],
            'confidant_person.*.documents_relationship.*.issued_at' => ['nullable', 'date_format:Y-m-d'],
            'confidant_person.*.documents_relationship.*.active_to' => ['nullable', 'date_format:Y-m-d'],
            'confidant_person.*.phones' => ['nullable', 'array'],
            'confidant_person.*.phones.*.number' => ['required', 'string', 'max:255'],
            'confidant_person.*.phones.*.type' => ['required', 'string', new InDictionary('PHONE_TYPE')],

            'confidant_person_relationship' => ['nullable', 'array'],
            'confidant_person_relationship.*.uuid' => ['required', 'uuid'],
            'confidant_person_relationship.*.active_to' => ['nullable', 'string'],
            'confidant_person_relationship.*.documents_relationship' => ['required', 'array', 'min:1'],
            'confidant_person_relationship.*.documents_relationship.*.issued_by' => ['required', 'string'],
            'confidant_person_relationship.*.documents_relationship.*.issued_at' => ['required', 'date_format:Y-m-d'],
            'confidant_person_relationship.*.documents_relationship.*.active_to' => ['nullable', 'date_format:Y-m-d'],
            'confidant_person_relationship.*.documents_relationship.*.record_type' => ['required', 'string'],
            'confidant_person_relationship.*.documents_relationship.*.number' => ['required', 'string'],
            'confidant_person_relationship.*.documents_relationship.*.type' => [
                'required',
                'string',
                'nullable',
                new InDictionary('DOCUMENT_TYPE'),
            ],
            'confidant_person_relationship.*.relationship_verification_details.verification_status' => [
                'required',
                'string',
            ],
            'confidant_person_relationship.*.relationship_verification_details.verification_reason' => [
                'required',
                'string',
            ],
            'confidant_person_relationship.*.relationship_verification_details.verification_comment' => [
                'required',
                'string',
            ],
            'confidant_person_relationship.*.confidant_person.person_id' => ['required', 'uuid'],
            'confidant_person_relationship.*.confidant_person.name' => ['required', 'string', 'max:255'],
            'confidant_person_relationship.*.confidant_person.gender' => ['nullable', new InDictionary('GENDER')],
            'confidant_person_relationship.*.confidant_person.tax_id' => ['nullable', 'string', 'max:255'],
            'confidant_person_relationship.*.confidant_person.no_tax_id' => ['required', 'boolean:strict'],
            'confidant_person_relationship.*.confidant_person.unzr' => ['nullable', 'string', 'max:255'],
            'confidant_person_relationship.*.confidant_person.documents_person' => ['nullable', 'array', 'min:1'],
            'confidant_person_relationship.*.confidant_person.documents_person.*.type' => [
                'required',
                'string',
                'nullable',
                new InDictionary(
                    'DOCUMENT_TYPE',
                ),
            ],
            'confidant_person_relationship.*.confidant_person.documents_person.*.number' => ['required', 'string'],
            'confidant_person_relationship.*.confidant_person.phones' => ['nullable', 'array'],
            'confidant_person_relationship.*.confidant_person.phones.*.number' => ['required', 'string', 'max:255'],
            'confidant_person_relationship.*.confidant_person.phones.*.type' => [
                'required',
                'string',
                new InDictionary('PHONE_TYPE'),
            ],

            'death_date' => ['nullable', 'date'],

            'documents' => ['required', 'array', 'min:1'],
            'documents.*.expiration_date' => ['nullable', 'date_format:Y-m-d'],
            'documents.*.issued_at' => ['required', 'date_format:Y-m-d'],
            'documents.*.issued_by' => ['required', 'string'],
            'documents.*.issuing_country' => ['nullable', new InDictionary('ISSUING_COUNTRY')],
            'documents.*.number' => ['required', 'string'],
            'documents.*.type' => ['required', 'string', 'nullable', new InDictionary('DOCUMENT_TYPE')],

            'email' => ['nullable', 'email'],

            'emergency_contact.first_name' => ['required', 'string', 'max:255'],
            'emergency_contact.last_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact.second_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact.phones' => ['required', 'array'],
            'emergency_contact.phones.*.number' => ['required', 'string', 'max:255'],
            'emergency_contact.phones.*.type' => ['required', 'string', new InDictionary('PHONE_TYPE')],

            'gender' => ['required', new InDictionary('GENDER')],
            'uuid' => ['required', 'uuid'],

            'names' => ['required', 'array', 'min:1'],
            'names.*.first_name' => ['required', 'string', 'max:255'],
            'names.*.last_name' => ['required', 'string', 'max:255'],
            'names.*.second_name' => ['nullable', 'string', 'max:255'],
            'names.*.no_last_name' => ['required', 'boolean'],
            'names.*.language' => ['required', 'string', 'max:255'],

            'no_tax_id' => ['required', 'boolean:strict'],

            'phones' => ['nullable', 'array'],
            'phones.*.number' => ['required', 'string', 'max:255'],
            'phones.*.type' => ['required', 'string', new InDictionary('PHONE_TYPE')],

            'preferred_way_communication' => ['nullable', 'string', 'max:255'],
            'secret' => ['required', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:255'],
            'unzr' => ['nullable', 'string', 'max:255'],
            'verification_status' => ['required', new InDictionary('PERSON_VERIFICATION_STATUSES')],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateConfidantePersonRequests(EHealthResponse $response): array
    {
        return $this->validateConfidantRelationshipData($response, true);
    }

    /**
     * Replace eHealth property names with the ones used in the application.
     * E.g., id => uuid.
     */
    protected static function replaceEHealthPropNames(array $properties): array
    {
        $replaced = [];

        foreach ($properties as $key => $value) {
            $newKey = match ($key) {
                'id' => 'uuid',
                'ended_at' => 'ehealth_ended_at',
                'inserted_at' => 'ehealth_inserted_at',
                'updated_at' => 'ehealth_updated_at',
                default => $key,
            };

            // Recursive for changing in confidant person id to uuid
            if (is_array($value)) {
                $replaced[$newKey] = self::replaceEHealthPropNames($value);
            } else {
                $replaced[$newKey] = $value;
            }
        }

        return $replaced;
    }

    /**
     * Get printable patient memo for an active medication request.
     *
     * @see REST API Get Medication Request Printout Form [API-005-043-0008]
     */
    public function getMedicationRequestPrintoutForm(
        string $personId,
        string $medicationRequestId,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateMedicationRequestPrintout(...));

        return $this->get(self::URL . "/{$personId}/medication_requests/{$medicationRequestId}/printout_form");
    }

    protected function validateMedicationRequestPrintout(EHealthResponse $response): array
    {
        $data = $response->getData();
        Validator::make(['data' => $data], [
            'data' => ['present', 'array'],
            'data.printout_form' => ['nullable', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (!is_array($value) && !is_string($value)) {
                    $fail(__('validation.string', ['attribute' => $attribute]));
                }
            }],
        ])->validate();

        return $data;
    }

    /**
     * Map validated authentication methods to the application format.
     *
     * @param  array  $validated
     * @return array
     */
    protected function mapAuthMethods(array $validated): array
    {
        return $this->format($validated, ['ehealth_ended_at']);
    }

    private function validateConfidantRelationshipData(EHealthResponse $response, bool $isArray): array
    {
        $data = $response->getData();
        $replaced = self::replaceEHealthPropNames($data);

        $prefix = $isArray ? '*.' : '';
        $rules = [
            $prefix . 'uuid' => ['required', 'uuid'],
            // The listing leaves the action out, while the answer to creating or deactivating a request carries it
            $prefix . 'action' => [$isArray ? 'nullable' : 'required', 'string'],
            $prefix . 'status' => ['required', Rule::in(ConfidantPersonRelationshipRequestStatus::values())],
            $prefix . 'channel' => ['required', 'string'],
        ];

        $validator = Validator::make($replaced, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }
}
