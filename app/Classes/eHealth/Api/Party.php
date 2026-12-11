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
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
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
     * @throws EHealthConnectionException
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
     * @throws EHealthConnectionException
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
     * @throws EHealthConnectionException
     */
    public function update(string $uuid, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));

        return $this->patch(self::URL . '/' . $uuid . '/verification', $data);
    }

    /**
     * Validates the verification of one party returned by get by id and update.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return PartyVerificationDetails
     * @throws EHealthValidationException
     */
    protected function validateDetails(EHealthResponse $response): PartyVerificationDetails
    {
        $validator = $this->verificationValidator($response->getData(), 'present');

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Party verification validation failed.', [
                'errors' => $validator->errors()->toArray(),
            ]);

            throw new EHealthValidationException(['errors' => $validator->errors()->toArray()]);
        }

        return new PartyVerificationDetails($validator->validated());
    }

    /**
     * Validates the list of party verifications. Each item is validated as the verification of one party
     * with its employee id, and registry blocks are optional in a list item.
     * An invalid item is logged and skipped; a non-empty page without a valid item is rejected.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return PartyVerificationGetMany
     * @throws EHealthValidationException
     */
    protected function validateMany(EHealthResponse $response): PartyVerificationGetMany
    {
        $items = $response->json('data');

        if (!is_array($items)) {
            Log::channel('e_health_errors')->error('Party verification list validation failed: data is not an array.');

            throw new EHealthValidationException(['errors' => ['data' => ['The data field must be an array.']]]);
        }

        $verifications = [];
        $itemErrors = [];

        foreach ($items as $index => $item) {
            $validator = $this->verificationValidator(is_array($item) ? $item : [], 'sometimes', true);

            if ($validator->fails()) {
                $itemErrors[$index] = $validator->errors()->toArray();

                Log::channel('e_health_errors')->warning('Party verification list item skipped: validation failed.', [
                    'index' => $index,
                    'errors' => $itemErrors[$index],
                ]);

                continue;
            }

            $verifications[] = $validator->validated();
        }

        if ($items !== [] && $verifications === []) {
            throw new EHealthValidationException(['errors' => $itemErrors]);
        }

        return new PartyVerificationGetMany($verifications);
    }

    /**
     * Builds the validator of the verification of one party.
     *
     * @param  array  $verification  Verification data of one party
     * @param  string  $presence  Presence rule of each registry block
     * @param  bool  $isListItem  Whether the employee id is required and the party id is accepted, as in a list item
     * @return ValidatorContract
     */
    protected function verificationValidator(array $verification, string $presence, bool $isListItem = false): ValidatorContract
    {
        $rules = [
            'verification_status' => ['required', Rule::enum(VerificationStatus::class)],
            'details' => [$isListItem ? 'nullable' : 'required', 'array'],
            ...$this->verificationDetailsRules('details', $presence),
        ];

        if ($isListItem) {
            $rules['employee_id'] = ['required', 'uuid'];
            $rules['party_id'] = ['nullable', 'uuid'];
        }

        return Validator::make($verification, $rules);
    }

    /**
     * Validation rules of the verification result of each registry.
     *
     * @param  string  $prefix  Path of the details object
     * @param  string  $presence  Presence rule of each registry block
     * @return array<string, array>
     */
    protected function verificationDetailsRules(string $prefix, string $presence): array
    {
        $extraFields = [
            VerificationDirection::DRFO->value => ['result' => ['nullable', 'numeric']],
            VerificationDirection::DRACS_DEATH->value => ['verification_comment' => ['nullable', 'string']],
            VerificationDirection::MVS_PASSPORT->value => ['status' => ['nullable', 'numeric']],
            VerificationDirection::DMS_PASSPORT->value => ['status' => ['nullable', 'numeric']],
            VerificationDirection::DRACS_NAME_CHANGE->value => ['verification_comment' => ['nullable', 'string']],
        ];

        $rules = [];

        foreach ($extraFields as $source => $fields) {
            $rules["$prefix.$source"] = [$presence, 'array'];
            $rules["$prefix.$source.verification_status"] = [
                "required_with:$prefix.$source",
                Rule::enum(VerificationStatus::class)
            ];
            $rules["$prefix.$source.verification_reason"] = ["required_with:$prefix.$source", 'string'];

            foreach ($fields as $field => $fieldRules) {
                $rules["$prefix.$source.$field"] = $fieldRules;
            }
        }

        return $rules;
    }
}
