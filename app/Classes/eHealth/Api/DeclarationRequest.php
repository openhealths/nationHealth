<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestGetMany;
use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestSign;
use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\DeclarationErrorTranslator;
use App\Contracts\ApiErrorTranslator;
use App\Dto\DeclarationRequest\Model as DeclarationRequestData;
use App\Enums\Declaration\Status;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\DeclarationRequest as DeclarationRequestModel;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use UnexpectedValueException;

class DeclarationRequest extends Request
{
    protected const string URL = '/api/v3/declaration_requests';

    /**
     * If true, groups the response by entities associated with the declarationRequest, e.g., DeclarationRequest itself, Persons, etc.
     */
    public bool $groupByEntities = false;

    /**
     * Create Declaration Request (as part of Declaration creation process) only for an existing person.
     *
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function create(array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        $this->setMapper($this->mapCreated(...));

        return $this->post(self::URL, $data);
    }

    /**
     * Resend sms on previously created Declaration Request V3.
     *
     * @param  string  $id  Declaration ID
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function resendAuthOtp(string $id, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResentOtp(...));

        return $this->post(self::URL . "/$id/actions/resend_otp", $data);
    }

    /**
     * Upload to the (Signed URL's). All links are generated for one one-page document.
     *
     * @param  string  $uploadUrl
     * @param  UploadedFile  $document
     * @return PromiseInterface|Response
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function uploadDocument(string $uploadUrl, UploadedFile $document): PromiseInterface|Response
    {
        $filePath = $document->getRealPath();
        $fileMime = $document->getMimeType();
        $fileContents = file_get_contents($filePath);

        return Http::withHeaders(['Content-Type' => $fileMime])
            ->withBody($fileContents, $fileMime)
            ->put(trim($uploadUrl));
    }

    /**
     * Approve previously created Declaration Request.
     *
     * @param  string  $id
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function approve(string $id, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateApproved(...));

        return $this->patch(self::URL . "/$id/actions/approve", $data ?: (object) $data);
    }

    /**
     * Sign Declaration Request.
     *
     * @param  string  $id
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function sign(string $id, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSigned(...));

        $this->setMapper($this->mapSigned(...));

        return $this->patch(self::URL . "/$id/actions/sign", $data);
    }

    /**
     * Reject previously created Declaration Request.
     *
     * @param  string  $id
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function reject(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::URL . "/$id/actions/reject");
    }

    /**
     * Obtain list of previously created Declaration Requests.
     *
     * @param  string  $url
     * @param  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getMany($query = null): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        $this->setMapper($this->mapMany(...));

        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $query ?? [],
        );

        return parent::get(self::URL, $mergedQuery);
    }

    /**
     * Obtain full information about Declaration Request by ID.
     *
     * @param  string  $uuid  Request identifier (UUID)
     * @param  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function get(string $uuid, $query = null): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateOne(...));

        $this->setMapper($this->mapDetails(...));

        return parent::get(self::URL . "/$uuid", $query);
    }

    /**
     * Get the translator of the errors the declaration request resource returns.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new DeclarationErrorTranslator();
    }

    /**
     * Validates the list of the declaration requests.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return DeclarationRequestGetMany The validated data.
     */
    protected function validateMany(EHealthResponse $response): DeclarationRequestGetMany
    {
        $validator = Validator::make($response->getData(), [
            '*.id' => ['required', 'uuid'],
            '*.start_date' => ['required', 'date'],
            '*.end_date' => ['required', 'date'],
            '*.status' => ['required', 'string'],
            '*.status_reason' => ['nullable', 'string'],
            '*.channel' => ['required', 'string'],
            '*.person_id' => ['nullable', 'uuid'],
            '*.employee_id' => ['required', 'uuid'],
            '*.division_id' => ['nullable', 'uuid'],
            '*.legal_entity_id' => ['required', 'uuid'],
            '*.authorize_with' => ['nullable', 'uuid'],
            '*.parent_declaration_id' => ['nullable', 'uuid'],
            '*.system_declaration_limit' => ['nullable', 'numeric'],
            '*.current_declaration_count' => ['nullable', 'numeric'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth Declaration Requests list validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return new DeclarationRequestGetMany($validator->validated());
    }

    /**
     * Validates the response of the approve action, which always returns the form to be signed.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return DeclarationRequestDetails The validated data.
     */
    protected function validateApproved(EHealthResponse $response): DeclarationRequestDetails
    {
        return $this->validateResponse($response, ['data_to_be_signed' => ['required', 'array']]);
    }

    /**
     * Validates the declaration returned by the sign action.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return DeclarationRequestSign The validated data.
     */
    protected function validateSigned(EHealthResponse $response): DeclarationRequestSign
    {
        $validator = Validator::make($response->getData(), [
            'id' => ['required', 'uuid'],
            'declaration_number' => ['nullable', 'string'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date'],
            'signed_at' => ['required', 'date'],
            'status' => [
                'required',
                Rule::in([Status::ACTIVE->value, Status::PENDING_VERIFICATION->value, Status::TERMINATED->value]),
            ],
            'declaration_request_id' => ['required', 'uuid'],
            'person_id' => ['required', 'uuid'],
            'legal_entity_id' => ['required', 'uuid'],
            'employee_id' => ['required', 'uuid'],
            'division_id' => ['nullable', 'uuid'],
            'inserted_at' => ['required', 'date'],
            'is_active' => ['required', 'boolean:strict'],
            'reason' => ['nullable', 'string'],
            'reason_description' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth Declaration validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return new DeclarationRequestSign($validator->validated());
    }

    /**
     * Map relationship UUIDs to local IDs for a signed declaration.
     *
     * @param  array  $validated
     * @return array
     */
    protected function mapSigned(array $validated): array
    {
        $declarationRequest = DeclarationRequestModel::whereUuid($validated['declaration_request_id'])->firstOrFail();

        $divisionId = !empty($validated['division_id']) ? Division::whereUuid($validated['division_id'])->value('id') : null;

        return [
            ...$validated,
            'declaration_request_local_id' => $declarationRequest->id,

            'employee_local_id' => Employee::withoutEagerLoads()
                ->whereUuid($validated['employee_id'])
                ->pluck('id')
                ->firstOrFail(),

            'person_local_id' => Person::whereUuid($validated['person_id'])
                ->pluck('id')
                ->firstOrFail(),

            'legal_entity_local_id' => LegalEntity::whereUuid($validated['legal_entity_id'])
                ->pluck('id')
                ->firstOrFail(),

            'division_local_id' => $divisionId ?? $declarationRequest->divisionId,
        ];
    }

    /**
     * Validates the response of the resend authorization OTP action.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated data.
     */
    protected function validateResentOtp(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'id' => ['required', 'uuid'],
            'status' => ['required', Rule::in(['NEW', 'CANCELED', 'VERIFIED', 'UNVERIFIED'])],
            'code_expired_at' => ['required', 'date'],
            'active' => ['required', 'boolean:strict'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('EHealth OTP validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validated();
    }

    /**
     * Validates the declaration request returned by the create, approve and reject actions.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @param  array  $extraRules  Rules that redefine the defaults for a particular action.
     * @return DeclarationRequestDetails The validated data.
     */
    protected function validateResponse(
        EHealthResponse $response,
        array $extraRules = [],
    ): DeclarationRequestDetails {
        $validator = Validator::make($response->getData(), array_merge([
            'id' => ['required', 'uuid'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date'],
            'person_id' => ['required', 'uuid'],
            'employee_id' => ['required', 'uuid'],
            'division_id' => ['nullable', 'uuid'],
            'declaration_number' => ['required', 'string'],
            'declaration_id' => ['required', 'uuid'],
            'parent_declaration_id' => ['nullable', 'uuid'],
            'status' => ['required', 'string'],
            'status_reason' => ['nullable', 'string'],
            'system_declaration_limit' => ['nullable', 'numeric'],
            'current_declaration_count' => ['nullable', 'numeric'],
            'channel' => ['required', 'string'],
            'authorize_with' => ['nullable', 'uuid'],
            'data_to_be_signed' => ['nullable', 'array'],
            'legal_entity_id' => ['nullable', 'uuid'],
        ], $extraRules));

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('EHealth Declaration Request validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return new DeclarationRequestDetails($validator->validated());
    }

    protected function mapCreated(
        array $validated,
        DeclarationRequestModel $declarationRequest,
        LegalEntity $legalEntity,
    ): array {
        if ($declarationRequest->legalEntityId !== $legalEntity->id || (isset($validated['legal_entity_id']) && $validated['legal_entity_id'] !== $legalEntity->uuid)) {
            throw new UnexpectedValueException('Declaration request does not belong to the legal entity');
        }

        $employeeId = $legalEntity->employees()
            ->withoutEagerLoads()
            ->whereUuid($validated['employee_id'])
            ->pluck('id')
            ->firstOrFail();

        $personId = Person::whereUuid($validated['person_id'])
            ->pluck('id')
            ->firstOrFail();

        if ($declarationRequest->personId !== null && $declarationRequest->personId !== (int) $personId) {
            throw new UnexpectedValueException('Declaration request person mismatch');
        }

        $divisionId = !empty($validated['division_id'])
            ? $legalEntity->divisions()
                ->whereUuid($validated['division_id'])
                ->value('id')
            : null;

        return [
            ...$declarationRequest->only([
                'authorize_with',
                'status_reason',
                'system_declaration_limit',
                'current_declaration_count',
                'data_to_be_signed',
            ]),
            ...$validated,

            'employee_local_id' => (int) $employeeId,
            'person_local_id' => (int) $personId,
            'division_local_id' => $divisionId ?? $declarationRequest->divisionId,
            'legal_entity_local_id' => $legalEntity->id,

            'parent_declaration_id' => ($validated['parent_declaration_id'] ?? null) ?: $declarationRequest->parentDeclarationUuid,
        ];
    }

    /**
    * Validates the response for a declaration request.
    *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return DeclarationRequestDetails The validated and transformed data.
    */
    protected function validateOne(EHealthResponse $response): DeclarationRequestDetails
    {
        $validator = Validator::make($response->getData(), [
            'authorize_with' => 'nullable|uuid',
            'channel' => 'required|string',
            'current_declaration_count' => 'nullable|numeric',
            'data_to_be_signed' => 'nullable|array',
            'declaration_id' => 'required|uuid',
            'declaration_number' => 'required|string',
            'division_id' => 'nullable|uuid',
            'employee_id' => 'nullable|uuid',
            'end_date' => 'nullable|date',
            'id' => 'required|uuid',
            'legal_entity_id' => 'nullable|uuid',
            'person_id' => 'nullable|uuid',
            'start_date' => 'nullable|date',
            'status' => 'required|string',
            'status_reason' => 'nullable|string',
            'system_declaration_limit' => 'nullable|numeric',
            'parent_declaration_id' => 'nullable|uuid',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('EHealth Declaration Request validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return new DeclarationRequestDetails($validator->validated());
    }

    /**
     * @param  array<int, DeclarationRequestDetails>  $validated
     * @return array<int, DeclarationRequestData>
     */
    protected function mapMany(
        array $validated,
        LegalEntity $legalEntity,
    ): array {
        $requests = collect($validated);

        if ($requests->isEmpty()) {
            return [];
        }

        $employeeIds = $legalEntity->employees()
            ->withoutEagerLoads()
            ->whereIn('uuid', $requests->pluck('employee_id')->unique())
            ->pluck('id', 'uuid');

        $divisionIds = $legalEntity->divisions()
            ->whereIn('uuid', $requests->pluck('division_id')->filter()->unique())
            ->pluck('id', 'uuid');

        $personIds = Person::whereIn(
            'uuid',
            $requests->pluck('person_id')->filter()->unique(),
        )->pluck('id', 'uuid');

        $existingRequests = DeclarationRequestModel::filterByLegalEntityId($legalEntity->id)
            ->whereIn('uuid', $requests->pluck('id'))
            ->get([
                'uuid',
                'division_id',
                'parent_declaration_uuid',
                'authorize_with',
                'status_reason',
                'system_declaration_limit',
                'current_declaration_count',
            ])
            ->keyBy('uuid');

        $mapped = [];

        foreach ($requests as $details) {
            if ($details['legal_entity_id'] !== $legalEntity->uuid) {
                throw new UnexpectedValueException(
                    "Declaration request {$details['id']} does not belong to the legal entity",
                );
            }

            if (empty($details['person_id'])) {
                Log::warning("Declaration request {$details['id']} is skipped: it has no patient");

                continue;
            }

            $employeeId = $employeeIds->get($details['employee_id']);

            if ($employeeId === null) {
                Log::warning("Declaration request {$details['id']} is skipped: its employee is not synced yet");

                continue;
            }

            $existing = $existingRequests->get($details['id']);

            $data = objectMapper()->map(
                new DeclarationRequestDetails([
                    ...($existing?->only([
                        'authorize_with',
                        'status_reason',
                        'system_declaration_limit',
                        'current_declaration_count',
                    ]) ?? []),
                    ...$details->all(),
                ]),
                DeclarationRequestData::class,
            );

            $personId = $personIds->get($data->personUuid);
            $divisionId = $divisionIds->get($data->divisionUuid ?? '')
                ?? $existing?->divisionId;

            $data->legalEntityId = $legalEntity->id;
            $data->employeeId = (int) $employeeId;
            $data->personId = $personId === null ? null : (int) $personId;
            $data->divisionId = $divisionId === null ? null : (int) $divisionId;
            $data->parentDeclarationUuid ??= $existing?->parentDeclarationUuid;
            $data->syncStatus = JobStatus::PARTIAL->value;

            $mapped[] = $data;
        }

        return $mapped;
    }

    protected function mapDetails(
        array $validated,
        DeclarationRequestModel $declarationRequest,
        ?LegalEntity $legalEntity,
    ): array {
        if ($validated['id'] !== $declarationRequest->uuid) {
            throw new UnexpectedValueException('Declaration request UUID mismatch');
        }

        if ($legalEntity !== null && $declarationRequest->legalEntityId !== $legalEntity->id) {
            throw new UnexpectedValueException('Declaration request does not belong to the legal entity');
        }

        if (isset($validated['legal_entity_id']) && $validated['legal_entity_id'] !== ($legalEntity?->uuid ?? LegalEntity::whereKey($declarationRequest->legalEntityId)->value('uuid'))) {
            throw new UnexpectedValueException('Declaration request legal entity mismatch');
        }

        return [
            ...$declarationRequest->only([
                'authorize_with',
                'current_declaration_count',
                'end_date',
                'start_date',
                'status_reason',
                'system_declaration_limit',
            ]),
            ...$validated,

            'employee_local_id' => $declarationRequest->employeeId,
            'division_local_id' => $declarationRequest->divisionId,
            'person_local_id' => $declarationRequest->personId,
            'legal_entity_local_id' => $declarationRequest->legalEntityId,
            'parent_declaration_id' => ($validated['parent_declaration_id'] ?? null) ?: $declarationRequest->parentDeclarationUuid,
            'data_to_be_signed' => ($validated['data_to_be_signed'] ?? null) ?: $declarationRequest->dataToBeSigned,
        ];
    }
}
