<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Status;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use App\Models\Division;
use App\Models\LegalEntity;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Log;
use RuntimeException;
use Validator;

class EmployeeRequest extends EHealthRequest
{
    /**
     * The API endpoint for employee requests.
     */
    public const string ENDPOINT = '/api/v2/employee_requests';

    /**
     * Create Employee Request v2: submits a signed request to register a new employee or update an approved one.
     *
     * The payload is signed with the user's qualified electronic signature (TV 3.23.1.5, 3.23.1.8).
     * eHealth creates the request with status NEW and sends an invitation to the employee e-mail (TV 3.23.1.6.1).
     * The response is checked by validateCreate() when validate() is called on the returned response.
     *
     * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/17570365551/DRAFT+REST+API+Create+Employee+Request+v2+API-005-024-0001
     *
     * @param  string  $signedContent  Base64-encoded signed employee request.
     * @return EHealthResponse Response with the validateCreate() validator attached.
     * @throws EHealthConnectionException When eHealth is unreachable.
     * @throws EHealthResponseException When eHealth returns an error HTTP status.
     */
    public function create(string $signedContent): EHealthResponse
    {
        $this->setValidator($this->validateCreate(...));

        return $this->post(self::ENDPOINT, [
            'signed_content' => $signedContent,
            'signed_content_encoding' => 'base64',
        ]);
    }

    /**
     * Validates the Create Employee Request v2 response before it is used by the employee request workflow.
     *
     * Checks the request id, status, position, employee type, dates and the related legal entity and division ids.
     * A business error in a successful HTTP response is raised as a validation exception.
     *
     * @param  EHealthResponse  $response  Response of Create Employee Request v2.
     * @return array{id: string, ehealth_response: array<string, mixed>} Request id and the validated response body.
     * @throws EHealthValidationException When the response body contains an eHealth error.
     * @throws EHealthResponseException When the body is not JSON or does not match the contract.
     */
    protected function validateCreate(EHealthResponse $response): array
    {
        $body = $response->json();
        if (!is_array($body)) {
            throw new EHealthResponseException($response, $response->errorTranslator());
        }

        if (!empty($body['error'])) {
            throw new EHealthValidationException($body, $response->errorTranslator());
        }

        $validator = Validator::make($body, [
            'meta' => 'sometimes|array',
            'meta.code' => 'sometimes|integer',
            'meta.request_id' => 'sometimes|string',
            'data' => 'required|array',
            'data.id' => 'required|uuid',
            'data.legal_entity_id' => 'nullable|uuid',
            'data.division_id' => 'nullable|uuid',
            'data.position' => 'required|string',
            'data.employee_type' => 'required|string',
            'data.status' => 'required|in:NEW,REJECTED,APPROVED',
            'data.start_date' => 'nullable|date',
            'data.end_date' => 'nullable|date',
            'data.inserted_at' => 'required|date',
            'data.updated_at' => 'required|date',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Invalid Create Employee Request response', [
                'errors' => $validator->errors()->keys(),
            ]);

            throw new EHealthResponseException($response, $response->errorTranslator());
        }

        $validated = $validator->validated();

        return [
            'id' => $validated['data']['id'],
            'ehealth_response' => $validated,
        ];
    }

    /**
     * Transforms a source data array into a structured, partitioned array.
     *
     * This method takes a source array, typically from a Revision's data,
     * and reshapes it into a consistent structure with keys like 'employee',
     * 'party', 'documents', etc., making it ready for repository processing.
     *
     * @param  array  $sourceData  The source data array containing all necessary information.
     * @return array A structured array partitioned into logical keys.
     */
    public function mapCreate(array $sourceData): array
    {
        $partyData = $sourceData['party'] ?? [];

        // 1. Determining where professional data lies (Strategy Pattern)
        // The EHR can return data in one of these keys depending on the type of
        $professionalData = $sourceData['doctor']
            ?? $sourceData['med_admin']
            ?? $sourceData['pharmacist']
            ?? $sourceData['specialist'] // Just in case, although it is usually a doctor
            ?? $sourceData['assistant']
            ?? $sourceData['laborant']
            ?? [];

        // 2.  sometimes the API returns education (singular) instead of educations (plural)
        $educations = $professionalData['educations']
            ?? $professionalData['education'] // fallback for old/crooked entries
            ?? [];

        return [
            'employee' => Arr::get($sourceData, 'employee_request_data', []),
            'party' => Arr::except($partyData, ['documents', 'phones', 'email']),
            'documents' => $sourceData['documents'] ?? [],
            'phones' => $sourceData['phones'] ?? [],

            // We use the found universal data
            'educations' => $educations,
            'specialities' => $professionalData['specialities'] ?? [],
            'qualifications' => $professionalData['qualifications'] ?? [],
            'science_degree' => $professionalData['science_degree'] ?? null,
        ];
    }

    /**
     * Maps Get Employee Request by ID data to employee_requests columns.
     * inserted_at and created_at are stored in the application timezone.
     *
     * @param  array<string, mixed>  $ehealthData  Validated Get Employee Request by ID data.
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @param  int|null  $userId  Local user with the request email.
     * @param  int|null  $partyId  Local party of the request.
     * @return array<string, mixed>
     */
    public function mapRequestCreate(array $ehealthData, LegalEntity $legalEntity, ?int $userId = null, ?int $partyId = null): array
    {
        $mappedData['legal_entity_id'] = $legalEntity->id;
        $mappedData['user_id'] = $userId;
        $mappedData['party_id'] = $partyId;
        $mappedData['division_id'] = null;

        foreach ($ehealthData as $key => $value) {
            switch ($key) {
                case 'uuid':
                    $mappedData['uuid'] = $value;
                    break;
                case 'division_uuid':
                    $mappedData['division_uuid'] = $value;

                    $mappedData['division_id'] = Division::where('uuid', $value)->first()?->id;

                    break;
                case 'legal_entity_uuid':
                    $mappedData['legal_entity_uuid'] = $value;
                    break;
                case 'position':
                    $mappedData['position'] = $value;
                    break;
                case 'start_date':
                    $mappedData['start_date'] = $value;
                    break;
                case 'end_date':
                    $mappedData['end_date'] = $value;
                    break;
                case 'employee_type':
                    $mappedData['employee_type'] = $value;
                    break;
                case 'email':
                    $mappedData['email'] = $value;
                    break;
                case 'inserted_at':
                    $insertedAt = Carbon::parse($value)->setTimezone(config('app.timezone'));
                    $mappedData['inserted_at'] = $insertedAt->format('Y-m-d H:i:s');
                    $mappedData['created_at'] = $insertedAt;
                    break;
                case 'status':
                    $mappedData['status'] = $value;
                    break;
                case 'applied_at':
                    $mappedData['applied_at'] = $value;
                    break;
                default:
                    // Ignore other keys
                    break;
            }
        }

        return $mappedData;
    }

    /**
     * Gets employee requests from E-Health.
     * Handles both paginated listing and lookup by a single ID.
     *
     * @param  array  $filters  An associative array of query parameters to filter the results.
     * @param  int|null  $page  The page number to fetch. Pass null when filtering by a single 'id'.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getMany(array $filters, ?int $page = 1): PromiseInterface|EHealthResponse
    {
        $getEndpoint = '/api/employee_requests';

        $this->setValidator($this->validateMany(...));

        if (!isset($filters['id'])) {
            $this->setDefaultPageSize();
            if ($page !== null) {
                $filters['page'] = $page;
            }
        }

        $query = array_merge(
            $this->options['query'] ?? [],
            $filters
        );

        return $this->get($getEndpoint, $query);
    }

    /**
     * Retrieves full details of a specific Employee Request by UUID.
     * Essential for obtaining the 'employee_id' field after approval.
     *
     * @param  string  $uuid
     * @return Response|PromiseInterface
     * @throws EHealthConnectionException
     */
    public function getDetails(string $uuid): PromiseInterface|Response
    {
        $this->setValidator($this->validate(...));

        $this->setMapper($this->mapRequestCreate(...));

        $getEndpoint = '/api/employee_requests';
        $url = $getEndpoint . '/' . $uuid;

        return $this->get($url);
    }

    /**
     * Get Employee ID by Employee Request ID with the MIS token: employee_id of the position created by the approval.
     *
     * Uses the MIS token and MIS API key instead of the user token (scope event:read).
     * The MIS token may be missing or expired, so callers must handle its errors and use their fallback matching.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/GET/api/mis/employee_requests/{id}
     *
     * @param  string  $uuid  Employee request id in eHealth.
     * @return PromiseInterface|EHealthResponse Response with the validateEmployeeId() validator attached.
     * @throws RuntimeException When the MIS token or MIS API key is not configured.
     * @throws EHealthConnectionException When eHealth is unreachable.
     * @throws EHealthResponseException When eHealth rejects the MIS token or returns an error status.
     */
    public function getEmployeeIdWithMisToken(string $uuid): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateEmployeeId(...));

        return $this->asMis()->get('/api/mis/employee_requests/' . $uuid);
    }

    /**
     * Validates the Get Employee ID by Employee Request ID response.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated data.
     */
    protected function validateEmployeeId(EHealthResponse $response): array
    {
        $validator = Validator::make(self::replaceEHealthPropNames($response->getData()), [
            'uuid' => 'required|uuid',
            'employee_id' => 'nullable|uuid',
            'status' => 'required|string|in:NEW,REJECTED,APPROVED,EXPIRED',
            'updated_at' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth EmployeeRequest employee id validation failed: ' . implode(', ', $validator->errors()->all())
            );
            $validator->validate();
        }

        return $validator->validated();
    }

    /**
     * Validates the response for a list of employee requests.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated data.
     */
    protected function validateMany(EHealthResponse $response): array
    {
        Log::info('[EHealth API] Received EmployeeRequest list structure:', [
            'count' => count($response->getData()),
            'raw_payload' => $response->json()
        ]);

        $transformedData = [];
        foreach ($response->getData() as $item) {
            $transformedData[] = self::replaceEHealthPropNames($item);
        }

        $validator = Validator::make($transformedData, [
            '*' => 'required|array',
            '*.uuid' => 'required|uuid',
            '*.status' => 'required|string|in:NEW,REJECTED,APPROVED,EXPIRED',
            '*.inserted_at' => 'required|date',
            '*.edrpou' => 'required|string',
            '*.legal_entity_name' => 'required|string',
            '*.no_tax_id' => 'sometimes|boolean',
            '*.first_name' => 'required|string',
            '*.last_name' => 'required|string',
            '*.second_name' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth EmployeeRequest validation failed: ' . implode(', ', $validator->errors()->all())
            );
            $validator->validate();
        }

        return $validator->validated();
    }

    protected function validate(EHealthResponse $response): array
    {
        $transformedData = self::replaceEHealthPropNames($response->getData());

        $validator = Validator::make($transformedData, [
            'employee_type' => 'required|string',
            'division_uuid' => 'nullable|uuid',
            'uuid' => 'required|uuid',
            'employee_id' => 'nullable|uuid',
            'inserted_at' => 'required|date',
            'created_at' => 'required|date', // The same as 'inserted_at' date
            'legal_entity_uuid' => 'required|uuid',
            'party' => 'required|array',
            'email' => 'required|string',
            'position' => 'required|string',
            'start_date' => 'nullable|date',
            'status' => ['required', Rule::enum(Status::class)],
            'updated_at' => 'required|date',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth EmployeeRequest validation failed: ' . implode(', ', $validator->errors()->all())
            );
            $validator->validate();
        }

        return $validator->validated();
    }

    /**
     * Replaces eHealth property names with the ones used in the application (e.g., id -> uuid).
     *
     * @param  array  $properties  Raw properties from a single API item.
     * @return array Properties with application-friendly names.
     */
    protected static function replaceEHealthPropNames(array $properties): array
    {
        $replaced = [];

        foreach ($properties as $name => $value) {
            switch ($name) {
                case 'id':
                    $replaced['uuid'] = $value;
                    break;
                case 'legal_entity_id':
                    $replaced['legal_entity_uuid'] = $value;
                    break;
                case 'division_id':
                    $replaced['division_uuid'] = $value;
                    break;
                case 'inserted_at':
                    $replaced['inserted_at'] = $value;
                    $replaced['created_at'] = $value;
                    break;
                case 'party':
                    $replaced['party'] = $value;
                    $replaced['email'] = $value['email'];
                    break;
                default:
                    $replaced[$name] = $value;
            }
        }

        return $replaced;
    }

    /**
     * Builds the eHealth-compliant payload from the application's internal data structure.
     *
     * @param  array  $nestedData  Data from the Revision model.
     * @return array The structured payload ready for signing and sending to eHealth.
     */
    public function schemaCreate(array $nestedData): array
    {
        $localDivisionId = Arr::get($nestedData, 'employee_request_data.division_id');
        $divisionUuid = $localDivisionId ? Division::find($localDivisionId)?->uuid : null;

        $partyPayload = Arr::only($nestedData['party'] ?? [], [
            'first_name', 'last_name', 'second_name', 'birth_date', 'gender',
            'tax_id', 'email', 'about_myself'
        ]);

        $partyPayload['no_tax_id'] = (bool) Arr::get($nestedData, 'party.no_tax_id');

        $workingExperience = Arr::get($nestedData, 'party.working_experience');
        if ($workingExperience !== null && $workingExperience !== '') {
            $partyPayload['working_experience'] = (int) $workingExperience;
        }

        $partyPayload['documents'] = $nestedData['documents'] ?? [];
        $partyPayload['phones'] = $nestedData['phones'] ?? [];

        $payload = [
            'position' => Arr::get($nestedData, 'employee_request_data.position'),
            'start_date' => Arr::get($nestedData, 'employee_request_data.start_date'),
            'end_date' => Arr::get($nestedData, 'employee_request_data.end_date'),
            'employee_type' => Arr::get($nestedData, 'employee_request_data.employee_type'),
            'division_id' => $divisionUuid,
            'legal_entity_id' => legalEntity()->uuid,
            'status' => 'NEW',
            'party' => $partyPayload,
        ];

        $medTypes = config('ehealth.medical_employees', []);
        $employeeType = Arr::get($nestedData, 'employee_request_data.employee_type');

        if (in_array($employeeType, $medTypes, true)) {
            // 1. We determine the correct key that eHealth expects
            $targetKey = match ($employeeType) {
                'MED_COORDINATOR' => 'med_coordinator',
                'MED_ADMIN' => 'med_admin',
                'PHARMACIST' => 'pharmacist',
                'SPECIALIST' => 'specialist',
                'ASSISTANT' => 'assistant',
                'LABORANT' => 'laborant',
                default => 'doctor',
            };

            // 2.We get the data. They can be keyed 'doctor' (if so saved in the database)
            $doctorData = Arr::get($nestedData, $targetKey) ?? Arr::get($nestedData, 'doctor');

            // 3.Add to payload only if there is data
            if (!empty($doctorData)) {
                $payload[$targetKey] = $doctorData;
            }
        }

        if ($employeeUuid = Arr::get($nestedData, 'employee_uuid')) {
            $payload['employee_id'] = $employeeUuid;
        }

        return ['employee_request' => $this->removeEmptyValuesRecursively($payload)];
    }

    /**
     * Recursively removes empty values from an array.
     */
    private function removeEmptyValuesRecursively(array $array): array
    {
        foreach ($array as $key => &$value) {
            if (is_array($value)) {
                $value = $this->removeEmptyValuesRecursively($value);
            }
        }

        return array_filter($array, static function ($value) {
            return !is_null($value) && $value !== '' && $value !== [];
        });
    }

    public function schemaRequest(): array
    {
        $phoneDefinition = [
            'type' => 'object',
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'enum' => ['MOBILE', 'LANDLINE'],
                ],
                'number' => [
                    'type' => 'string',
                    'pattern' => '^\+38[0-9]{10}$',
                ],
            ],
            'required' => ['type', 'number'],
            'additionalProperties' => false,
        ];

        $documentDefinition = [
            'type' => 'object',
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'enum' => [
                        'PASSPORT',
                        'NATIONAL_ID',
                        'COMPLEMENTARY_PROTECTION_CERTIFICATE',
                        'PERMANENT_RESIDENCE_PERMIT',
                        'REFUGEE_CERTIFICATE',
                        'TEMPORARY_CERTIFICATE',
                        'TEMPORARY_PASSPORT',
                    ],
                ],
                'number' => ['type' => 'string'],
            ],
            'required' => ['type', 'number'],
            'additionalProperties' => false,
        ];

        $educationDefinition = [
            'type' => 'object',
            'properties' => [
                'country' => ['type' => 'string', 'enum' => ['UA']],
                'city' => ['type' => 'string'],
                'institution_name' => ['type' => 'string'],
                'issued_date' => ['type' => 'string'],
                'diploma_number' => ['type' => 'string'],
                'degree' => ['type' => 'string', 'enum' => ['Молодший спеціаліст', 'Бакалавр', 'Спеціаліст', 'Магістр']],
                'speciality' => ['type' => 'string'],
            ],
            'required' => ['country', 'city', 'institution_name', 'diploma_number', 'degree', 'speciality'],
            'additionalProperties' => false,
        ];

        $qualificationDefinition = [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'enum' => ['Інтернатура', 'Спеціалізація', 'Передатестаційний цикл', 'Тематичне вдосконалення', 'Курси інформації', 'Стажування']],
                'institution_name' => ['type' => 'string'],
                'speciality' => ['type' => 'string'],
                'issued_date' => ['type' => 'string', 'format' => 'date'],
                'certificate_number' => ['type' => 'string'],
                'valid_to' => ['type' => 'string', 'format' => 'date'],
                'additional_info' => ['type' => 'string'],
            ],
            'required' => ['type', 'institution_name', 'speciality'],
            'additionalProperties' => false,
        ];

        $specialityDefinition = [
            'type' => 'object',
            'properties' => [
                'speciality' => ['type' => 'string', 'enum' => ['Терапевт', 'Педіатр', 'Сімейний лікар']],
                'speciality_officio' => ['type' => 'boolean'],
                'level' => ['type' => 'string', 'enum' => ['Друга категорія', 'Перша категорія', 'Вища категорія']],
                'qualification_type' => ['type' => 'string', 'enum' => ['Присвоєння', 'Підтвердження']],
                'attestation_name' => ['type' => 'string'],
                'attestation_date' => ['type' => 'string', 'format' => 'date'],
                'valid_to_date' => ['type' => 'string', 'format' => 'date'],
                'certificate_number' => ['type' => 'string'],
            ],
            'required' => ['speciality', 'speciality_officio', 'level', 'qualification_type', 'attestation_name', 'certificate_number'],
            'additionalProperties' => false,
        ];

        $scienceDegreeDefinition = [
            'type' => 'object',
            'properties' => [
                'country' => ['type' => 'string', 'enum' => ['UA']],
                'city' => ['type' => 'string'],
                'degree' => ['type' => 'string', 'enum' => ['Доктор філософії', 'Кандидат наук', 'Доктор наук']],
                'institution_name' => ['type' => 'string'],
                'diploma_number' => ['type' => 'string'],
                'speciality' => ['type' => 'string', 'enum' => ['Терапевт', 'Педіатр', 'Сімейний лікар']],
                'issued_date' => ['type' => 'string', 'format' => 'date'],
            ],
            'required' => ['country', 'city', 'degree', 'institution_name', 'diploma_number', 'speciality'],
            'additionalProperties' => false,
        ];

        $partyDefinition = [
            'type' => 'object',
            'properties' => [
                'first_name' => ['type' => 'string'],
                'last_name' => ['type' => 'string'],
                'second_name' => ['type' => 'string'],
                'birth_date' => ['type' => 'string', 'format' => 'date'],
                'gender' => ['type' => 'string', 'enum' => ['MALE', 'FEMALE']],
                'no_tax_id' => ['type' => 'boolean'],
                'tax_id' => ['type' => 'string', 'pattern' => '^[1-9]([0-9]{7}|[0-9]{9})$'],
                'email' => ['type' => 'string', 'format' => 'email'],
                'working_experience' => ['type' => 'integer'],
                'about_myself' => ['type' => 'string'],
                'documents' => [
                    'type' => 'array',
                    'items' => $documentDefinition,
                ],
                'phones' => [
                    'type' => 'array',
                    'items' => $phoneDefinition,
                ],
            ],
            'required' => ['first_name', 'last_name', 'birth_date', 'gender', 'tax_id', 'email', 'documents', 'phones'],
            'additionalProperties' => false,
        ];

        return [
            '$schema' => 'http://json-schema.org/draft-04/schema#',
            'definitions' => [
                'phone' => $phoneDefinition,
                'document' => $documentDefinition,
                'education' => $educationDefinition,
                'qualification' => $qualificationDefinition,
                'speciality' => $specialityDefinition,
                'science_degree' => $scienceDegreeDefinition,
                'party' => $partyDefinition,
            ],
            'type' => 'object',
            'properties' => [
                'employee_request' => [
                    'type' => 'object',
                    'properties' => [
                        'legal_entity_id' => ['type' => 'string', 'pattern' => '^[0-9a-f]{8}(-?)[0-9a-f]{4}(-?)[0-9a-f]{4}(-?)[0-9a-f]{4}(-?)[0-9a-f]{12}$'],
                        'division_id' => ['type' => 'string', 'pattern' => '^[0-9a-f]{8}(-?)[0-9a-f]{4}(-?)[0-9a-f]{4}(-?)[0-9a-f]{4}(-?)[0-9a-f]{12}$'],
                        'employee_id' => [
                            'type' => 'string',
                            'pattern' => '^[0-9a-f]{8}(-?)[0-9a-f]{4}(-?)[0-9a-f]{4}(-?)[0-9a-f]{4}(-?)[0-9a-f]{12}$',
                        ],
                        'position' => [
                            'type' => 'string',
                        ],
                        'start_date' => [
                            'type' => 'string',
                            'format' => 'date',
                        ],
                        'end_date' => [
                            'type' => 'string',
                            'format' => 'date',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => [
                                'NEW',
                            ],
                        ],
                        'employee_type' => [
                            'type' => 'string',
                            'enum' => [
                                'DOCTOR',
                                'HR',
                                'ADMIN',
                                'OWNER',
                            ],
                        ],

                        'party' => $partyDefinition,
                        'doctor' => [
                            'type' => 'object',
                            'properties' => [
                                'educations' => [
                                    'type' => 'array',
                                    'items' => $educationDefinition,
                                ],
                                'qualifications' => [
                                    'type' => 'array',
                                    'items' => $qualificationDefinition,
                                ],
                                'specialities' => [
                                    'type' => 'array',
                                    'items' => $specialityDefinition,
                                ],
                                'science_degree' => $scienceDegreeDefinition,
                            ],
                            'required' => [
                                'educations',
                                'specialities',
                            ],
                        ],
                    ],
                    'required' => [
                        'legal_entity_id',
                        'position',
                        'start_date',
                        'status',
                        'employee_type',
                        'party',
                    ],
                ],
            ],
            'required' => [
                'employee_request',
            ],
        ];
    }

    public function mapRevisionData(EHealthResponse $response): array
    {
        foreach ($response->getData() as $key => $value) {

            switch ($key) {
                case 'position':
                    $mappedData['employee_request_data'][$key] = $value;
                    break;
                case 'employee_type':
                    $mappedData['employee_request_data'][$key] = $value;
                    break;
                case 'start_date':
                    $mappedData['employee_request_data'][$key] = $value;
                    break;
                case 'end_date':
                    $mappedData['employee_request_data'][$key] = $value;
                    break;
                case 'division_id':
                    $mappedData['employee_request_data'][$key] = Division::where('uuid', $value)->first()?->id;
                    break;
                case 'party':
                    $mappedData['party']['last_name'] = $value['last_name'];
                    $mappedData['party']['first_name'] = $value['first_name'];
                    $mappedData['party']['second_name'] = $value['second_name'] ?? null;
                    $mappedData['party']['gender'] = $value['gender'];
                    $mappedData['party']['birth_date'] = $value['birth_date'];
                    $mappedData['party']['tax_id'] = $value['tax_id'];
                    $mappedData['party']['no_tax_id'] = $value['no_tax_id'] ?? null;
                    $mappedData['party']['email'] = $value['email'];
                    $mappedData['party']['working_experience'] = $value['working_experience'] ?? null;
                    $mappedData['party']['about_myself'] = $value['about_myself'] ?? null;

                    $mappedData['documents'] = $value['documents'];

                    $mappedData['phones'] = $value['phones'];

                    break;
                case 'doctor':
                case 'assistant':
                case 'specialist':
                case 'med_admin':
                case 'pharmacist':
                case 'laborant':
                    $mappedData[$key] = $value;

                    break;
                default:
                    break;
            }
        }

        return $mappedData;
    }
}
