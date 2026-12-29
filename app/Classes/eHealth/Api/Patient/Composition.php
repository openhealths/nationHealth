<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionGetMany;
use App\Classes\eHealth\Api\Responses\Collections\CompositionIntegrationGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\CompositionErrorTranslator;
use App\Contracts\ApiErrorTranslator;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Medical conclusions for newborns and temporary disability.
 *
 * @see https://app.swaggerhub.com/apis/ehealthua/compositions/2.39.2
 */
class Composition extends PatientApiBase
{
    protected const string COMPOSITION_URL = self::URL . '/composition';

    /**
     * Create an unsigned composition. The document identifies the patient and encounter.
     *
     * @param  array<string, mixed>  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function create(array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->post(self::COMPOSITION_URL, $data);
    }

    /**
     * Sign a preliminary composition.
     *
     * @param  string  $compositionId
     * @param  array{data: string}  $data  Base64-encoded signature of the complete composition.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function sign(string $compositionId, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::COMPOSITION_URL . "/$compositionId/sign", $data);
    }

    /**
     * Mark a composition as entered in error.
     *
     * @param  string  $compositionId
     * @param  array{data: string}  $data  Base64-encoded signed cancellation request.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function cancel(string $compositionId, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::COMPOSITION_URL . "/$compositionId/cancel", $data);
    }

    /**
     * Retry registration of a temporary disability conclusion in ERLN.
     *
     * @param  string  $compositionId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function resendErln(string $compositionId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::COMPOSITION_URL . "/$compositionId/erln");
    }

    /**
     * Get the status of a composition job.
     *
     * @param  string  $asyncJobId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getAsyncJobStatus(string $asyncJobId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateJob(...));

        return $this->get(self::COMPOSITION_URL . '/job/' . rawurlencode($asyncJobId));
    }

    /**
     * Get a composition by ID in the context of its episode and encounter.
     *
     * @param  string  $patientId
     * @param  string  $compositionId
     * @param  string  $episodeId
     * @param  string  $encounterId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getById(
        string $patientId,
        string $compositionId,
        string $episodeId,
        string $encounterId,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator(fn(EHealthResponse $response) => $this->validateResponse(
            $response,
            $patientId,
            $compositionId,
            $episodeId,
            $encounterId,
        ));

        return $this->get($this->contextUrl($patientId, $compositionId, $episodeId, $encounterId));
    }

    /**
     * Get compositions by search params. Search by either subject or focus.
     *
     * @param  array{
     *     subject?: string,
     *     focus?: string,
     *     type?: string,
     *     status?: string,
     *     episodeOfCare?: string,
     *     encounter?: string,
     *     offset?: int,
     *     limit?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getBySearchParams(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL . '/searchComposition', $query);
    }

    /**
     * Get the integration results for a composition.
     *
     * @param  string  $patientId
     * @param  string  $compositionId
     * @param  string  $episodeId
     * @param  string  $encounterId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getIntegrationData(
        string $patientId,
        string $compositionId,
        string $episodeId,
        string $encounterId,
    ): PromiseInterface|EHealthResponse {
        $this->setValidator($this->validateIntegrationData(...));

        return $this->get($this->contextUrl($patientId, $compositionId, $episodeId, $encounterId) . '/integrationData');
    }

    /**
     * Get the print form rendered by eHealth.
     *
     * @param  string  $patientId
     * @param  string  $compositionId
     * @param  string  $episodeId
     * @param  string  $encounterId
     * @param  string|null  $templateId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getPrintForm(
        string $patientId,
        string $compositionId,
        string $episodeId,
        string $encounterId,
        ?string $templateId = null,
    ): PromiseInterface|EHealthResponse {
        $this->validator = null;

        return $this->get(
            $this->contextUrl($patientId, $compositionId, $episodeId, $encounterId) . '/printForm',
            $templateId === null ? [] : ['templateId' => $templateId],
        );
    }

    public function translateError(string $message): string
    {
        return $this->errorTranslator()->translate($message) ?? EHealthException::translate($message);
    }

    protected function errorTranslator(): ApiErrorTranslator
    {
        return new CompositionErrorTranslator();
    }

    protected function sanitizeOptionsForLog(array $options): array
    {
        if (isset($options['json']['type'])) {
            $options['json'] = '[composition_payload_redacted]';
        } elseif (isset($options['json']['data']) && is_string($options['json']['data'])) {
            $options['json']['data'] = '[base64_signed_content_redacted]';
        }

        return parent::sanitizeOptionsForLog($options);
    }

    /**
     * Composition submissions return a job ID instead of the usual medical event links.
     *
     * @param  EHealthResponse  $response
     * @return array{id: string, status: string}
     */
    protected function validateSubmittedJob(EHealthResponse $response): array
    {
        $data = $this->responseData($response);
        $data['id'] ??= $data['uuid'] ?? null;

        return Validator::make($data, [
            'id' => ['required', 'string'],
            'status' => ['required', Rule::enum(CompositionJobStatus::class)],
        ])->validate();
    }

    /**
     * Validate the job result and extract the composition ID and processing errors.
     *
     * @param  EHealthResponse  $response
     * @return array{status: string, compositionUuid: ?string, errors: list<string>}
     */
    protected function validateJob(EHealthResponse $response): array
    {
        $data = $this->responseData($response);
        Validator::make($data, [
            'status' => ['required', Rule::enum(CompositionJobStatus::class)],
        ])->validate();

        $links = collect(Arr::wrap($data['links'] ?? []));
        $uuid = null;
        foreach ($links->flatten() as $href) {
            if (is_string($href) && preg_match('~(?:^|/)composition/([a-f0-9-]{36})(?:[/?#]|$)~i', $href, $match) && Str::isUuid($match[1])) {
                $uuid = $match[1];
                break;
            }
        }

        return ['status' => $data['status'], 'compositionUuid' => $uuid, 'errors' => $this->errorsFrom($data)];
    }

    /** Validate the document against the identifiers from this request before signing or storing it. */
    protected function validateResponse(
        EHealthResponse $response,
        string $patientId,
        string $compositionId,
        string $episodeId,
        string $encounterId,
    ): CompositionDetails {
        $data = $this->responseData($response);
        Validator::make($this->validationDocument($data), [
            'identifier.value' => ['required', 'uuid', Rule::in([$compositionId])],
            'subject.value' => ['required', 'uuid', Rule::in([$patientId])],
            'encounter.value' => ['required', 'uuid', Rule::in([$encounterId])],
            'author.value' => ['required', 'uuid'],
            'episodeOfCare.value' => ['sometimes', 'uuid', Rule::in([$episodeId])],
            'type.coding.0.code' => ['required', 'string'],
            'type.coding.0.system' => ['required', 'string'],
        ] + $this->compositionValidationRules())->validate();

        return new CompositionDetails($data);
    }

    /** Validate the partial documents returned by search. */
    protected function validateMany(EHealthResponse $response): CompositionGetMany
    {
        $items = $this->responseData($response);
        Validator::make(['items' => $items], [
            'items' => ['list'],
            'items.*' => ['array'],
        ])->validate();

        $rules = $this->compositionValidationRules();
        foreach ($items as $item) {
            Validator::make($this->validationDocument($item), $rules)->validate();
        }

        return new CompositionGetMany($items);
    }

    protected function validateIntegrationData(EHealthResponse $response): CompositionIntegrationGetMany
    {
        $items = $this->responseData($response);
        Validator::make(['items' => $items], [
            'items' => ['list'],
            'items.*' => ['array'],
            'items.*.component' => ['required', 'string'],
            'items.*.type' => ['required', 'string'],
            'items.*.details' => ['nullable', 'array'],
            'items.*.details.SL_NUM' => ['nullable', Rule::anyOf(['string', 'integer:strict'])],
            'items.*.updatedAt' => ['nullable', 'string', 'date'],
            'items.*.integrationStatus' => ['nullable', 'string'],
            'items.*.taskStatus' => ['nullable', 'string'],
            'items.*.statusMessage' => ['nullable', 'string'],
            'items.*.statusCode' => ['nullable', Rule::anyOf(['string', 'integer:strict'])],
        ])->validate();

        return new CompositionIntegrationGetMany($items);
    }

    /** Composition references are bare identifiers, and search results may omit their types. */
    protected function compositionValidationRules(): array
    {
        $rules = [
            'identifier.value' => ['required', 'uuid'],
            'status' => ['required', 'string', Rule::in([...CompositionStatus::remoteValues(), 'ENTERED-IN-ERROR'])],
            'title' => ['nullable', 'string'],
            'date' => ['nullable', 'date'],
            'event' => ['nullable', 'list'],
            'event.*' => ['array'],
            'event.*.period' => ['nullable', 'array'],
            'event.*.period.start' => ['nullable', 'date'],
            'event.*.period.end' => ['nullable', 'date'],
            'extension' => ['nullable', 'list'],
            'extension.*' => ['array'],
            'extension.*.valueCode' => ['required', 'string'],
            'extension.*.valueBoolean' => ['nullable', 'boolean'],
            'extension.*.valueString' => ['nullable', 'string'],
            'extension.*.valueUuid' => ['nullable', 'uuid'],
            'extension.*.valueDate' => ['nullable', 'date'],
            'section' => ['nullable', 'array'],
            'relatesTo' => ['nullable', 'list'],
            'relatesTo.*' => ['array'],
            'relatesTo.*.code' => ['required', 'string'],
            'relatesTo.*.targetIdentifier.value' => ['required', 'uuid'],
        ];

        $concepts = ['type', 'category', 'event.*.code'];
        $concepts[] = 'relatesTo.*.targetIdentifier.type';
        foreach (['subject', 'encounter', 'episodeOfCare', 'author', 'custodian', 'section.focus'] as $field) {
            $rules[$field] = ['nullable', 'array'];
            $rules["$field.value"] = ['nullable', 'uuid'];
            $concepts[] = "$field.type";
        }

        foreach ($concepts as $field) {
            $rules[$field] = ['nullable', 'array'];
            $rules["$field.text"] = ['nullable', 'string'];
            $rules["$field.coding"] = ['sometimes', 'list'];
            $rules["$field.coding.*.code"] = ['required', 'string'];
            $rules["$field.coding.*.system"] = ['nullable', 'string'];
        }

        return $rules;
    }

    /** Validate legacy single links as a list without changing the document used for signing. */
    protected function validationDocument(array $data): array
    {
        if (is_array($data['relatesTo'] ?? null) && !array_is_list($data['relatesTo'])) {
            $data['relatesTo'] = [$data['relatesTo']];
        }

        return $data;
    }

    /** Some eHealth gateways wrap the document or list in a data property. */
    protected function responseData(EHealthResponse $response): array
    {
        $data = $response->json('data', $response->json());

        return Validator::make(compact('data'), ['data' => ['present', 'array']])->validate()['data'];
    }

    private function errorsFrom(array $data): array
    {
        $errors = $data['error'] ?? $data['errors'] ?? data_get($data, 'response_data.error', []);
        if (is_array($errors) && !array_is_list($errors)) {
            $errors = [$errors];
        }
        $errors = array_merge(Arr::wrap($errors), collect($data['links'] ?? [])->pluck('error')->filter()->all());

        return collect($errors)->map(function (mixed $error): string {
            if (is_array($error)) {
                $message = data_get($error, 'message') ?? data_get($error, 'rules.0.description') ?? '';
                $code = data_get($error, 'code') ?? data_get($error, 'rules.0.code');
                if ($code !== null && !preg_match('/^\d{3,5}:/u', (string) $message)) {
                    $message = $code . ': ' . $message;
                }
            } else {
                $message = is_scalar($error) ? (string) $error : '';
            }

            return $this->translateError((string) $message);
        })->filter()->unique()->values()->all();
    }

    private function contextUrl(string $patientId, string $compositionId, string $episodeId, string $encounterId): string
    {
        return self::URL . "/$patientId/composition/$compositionId/episode/$episodeId/encounter/$encounterId";
    }
}
