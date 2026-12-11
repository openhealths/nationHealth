<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationDetails;
use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationGetMany;
use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Handles API requests related to the eHealth 'Party' and 'Party Verification' endpoints.
 */
class Party extends EHealthRequest
{
    /**
     * The base URL for the party endpoints.
     */
    protected const string URL = '/api/parties';

    /**
     * Get list of party verification statuses.
     *
     * Scope is limited by legal_entity_id from the OAuth token — do not pass legal_entity_id
     * (schema rejects it as an additional property).
     *
     * @param  array  $filters  Query filters allowed by the eHealth schema (e.g. pagination helpers only).
     * @param  int  $page
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException
     *
     * @see https://ehealthcoreapi9145v1.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/employees/get-party-verification-statuses-list
     */
    public function getMany(array $filters = [], int $page = 1): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::URL . '/verifications', $mergedQuery);
    }

    /**
     * Get party verification details by party id.
     *
     * @param  string  $uuid  The UUID of the party.
     * @param  array|null  $query  Optional query parameters.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException
     *
     * @see https://ehealthcoreapi9145v1.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/employees/get-party-verification-details
     */
    public function getDetails(string $uuid, ?array $query = null): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));

        return $this->get(self::URL . '/' . $uuid . '/verification', $query);
    }

    /**
     * Sends a request to update a party's verification status.
     *
     * @param  string  $uuid  The UUID of the party to update.
     * @param  array  $data  The data for the update request.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException
     */
    public function update(string $uuid, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));

        return $this->patch(self::URL . '/' . $uuid . '/verification', $data);
    }

    /**
     * Validates the verification of one party returned by get details and update.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return PartyVerificationDetails
     * @throws EHealthValidationException
     */
    protected function validateDetails(EHealthResponse $response): PartyVerificationDetails
    {
        return new PartyVerificationDetails($this->validateData($response->getData(), $this->validationRules()));
    }

    /**
     * Validates a page of party verifications with one validator, so an invalid item rejects the whole page.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return PartyVerificationGetMany
     * @throws EHealthValidationException
     */
    protected function validateMany(EHealthResponse $response): PartyVerificationGetMany
    {
        $validated = $this->validateData(
            ['data' => $response->json('data')],
            ['data' => ['present', 'array'], ...$this->validationRules('data.*.', true)]
        );

        return new PartyVerificationGetMany($validated['data']);
    }

    /**
     * Validates response data, logging and rejecting data that does not match the eHealth contract.
     *
     * @param  array  $data  Response data
     * @param  array<string, array>  $rules  Validation rules
     * @return array
     * @throws EHealthValidationException
     */
    protected function validateData(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Party verification validation failed.', [
                'errors' => $validator->errors()->toArray(),
            ]);

            throw new EHealthValidationException(['errors' => $validator->errors()->toArray()]);
        }

        return $validator->validated();
    }

    /**
     * List of validation rules for the verification of one party.
     * A list item requires the employee id; its party id is optional, since production responses omit it.
     *
     * @param  string  $prefix  Path of the verification in the validated data
     * @param  bool  $isListItem  Whether the rules validate a list item with its employee and party ids
     * @return array<string, array>
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/parties/verifications
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/parties/%7Bid%7D/verification
     */
    protected function validationRules(string $prefix = '', bool $isListItem = false): array
    {
        $rules = [
            "{$prefix}verification_status" => ['required', Rule::enum(VerificationStatus::class)],
            "{$prefix}details" => ['nullable', 'array'],
        ];

        if ($isListItem) {
            $rules["{$prefix}employee_id"] = ['required', 'uuid'];
            $rules["{$prefix}party_id"] = ['nullable', 'uuid'];
        }

        $directionFields = [
            VerificationDirection::DRFO->value => ['result' => ['nullable', 'numeric']],
            VerificationDirection::DRACS_DEATH->value => ['verification_comment' => ['nullable', 'string']],
            VerificationDirection::MVS_PASSPORT->value => ['status' => ['nullable', 'numeric']],
            VerificationDirection::DMS_PASSPORT->value => ['status' => ['nullable', 'numeric']],
            VerificationDirection::DRACS_NAME_CHANGE->value => ['verification_comment' => ['nullable', 'string']],
        ];

        foreach ($directionFields as $direction => $fields) {
            $path = "{$prefix}details.{$direction}";

            $rules[$path] = ['nullable', 'array'];
            $rules["$path.verification_status"] = ["required_with:$path", Rule::enum(VerificationStatus::class)];
            $rules["$path.verification_reason"] = ["required_with:$path", 'string'];

            foreach ($fields as $field => $fieldRules) {
                $rules["$path.$field"] = $fieldRules;
            }
        }

        return $rules;
    }
}
