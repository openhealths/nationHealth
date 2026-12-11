<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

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
        $this->setMapper($this->mapMany(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::URL . '/verifications', $mergedQuery);
    }

    /**
     * Maps (transforms) the validated data.
     * It now returns [party_uuid=>{full_item_object}]
     *
     * @param  array  $validatedData  The data that has passed validation.
     * @return array
     */
    protected function mapMany(array $validatedData): array
    {
        return collect($validatedData)->mapWithKeys(function ($item) {
            if (empty($item['party_id'])) {
                return [];
            }

            return [$item['party_id'] => $item];
        })->filter()->all();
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
     * Validates the response for a single party's verification details.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array
     * @throws ValidationException
     */
    protected function validateDetails(EHealthResponse $response): array
    {
        $data = $response->getData();

        $rules = [
            'verification_status' => 'required|string',
            'details' => 'required|array',

            // DRFO block
            'details.drfo' => 'present|array',
            'details.drfo.verification_status' => 'string',
            'details.drfo.verification_reason' => 'nullable|string',
            'details.drfo.result' => 'nullable|numeric',

            // DRACS Death block
            'details.dracs_death' => 'present|array',
            'details.dracs_death.verification_status' => 'string',
            'details.dracs_death.verification_reason' => 'nullable|string',
            'details.dracs_death.verification_comment' => 'nullable|string',

            // MVS Passport block
            'details.mvs_passport' => 'present|array',
            'details.mvs_passport.verification_status' => 'string',
            'details.mvs_passport.verification_reason' => 'nullable|string',
            'details.mvs_passport.status' => 'nullable|numeric',

            // DMS Passport block
            'details.dms_passport' => 'present|array',
            'details.dms_passport.verification_status' => 'string',
            'details.dms_passport.verification_reason' => 'nullable|string',
            'details.dms_passport.status' => 'nullable|numeric',

            // DRACS Name Change block
            'details.dracs_name_change' => 'present|array',
            'details.dracs_name_change.verification_status' => 'string',
            'details.dracs_name_change.verification_reason' => 'nullable|string',
            'details.dracs_name_change.verification_comment' => 'nullable|string',
        ];

        return Validator::make($data, $rules)->validated();
    }

    /**
     * Validates the response for a list of party verification statuses.
     * Each item is validated separately; an invalid item is logged and skipped.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The valid items of the 'data' array from the response.
     * @throws EHealthValidationException
     */
    protected function validateMany(EHealthResponse $response): array
    {
        $fullResponse = $response->json();

        $validator = Validator::make(is_array($fullResponse) ? $fullResponse : [], ['data' => 'present|array']);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('eHealth party verification list validation failed.', [
                'errors' => $validator->errors()->toArray(),
                'data_received' => $fullResponse,
            ]);

            throw new EHealthValidationException(['errors' => $validator->errors()->toArray()]);
        }

        $items = $validator->validated()['data'];

        $rules = [
            'party_id' => 'required|uuid',
            'verification_status' => 'required|string',

            'details' => 'nullable|array',
            'details.drfo' => 'nullable|array',
            'details.drfo.verification_status' => 'nullable|string',
            'details.dracs_death' => 'nullable|array',
            'details.dracs_death.verification_status' => 'nullable|string',
            'details.mvs_passport' => 'nullable|array',
            'details.mvs_passport.verification_status' => 'nullable|string',
            'details.dms_passport' => 'nullable|array',
            'details.dms_passport.verification_status' => 'nullable|string',
            'details.dracs_name_change' => 'nullable|array',
            'details.dracs_name_change.verification_status' => 'nullable|string',
        ];

        $validItems = [];
        $itemErrors = [];

        foreach ($items as $index => $item) {
            $itemValidator = Validator::make(is_array($item) ? $item : [], $rules);

            if ($itemValidator->fails()) {
                $itemErrors[$index] = $itemValidator->errors()->toArray();

                Log::channel('e_health_errors')->warning('eHealth party verification list item skipped: validation failed.', [
                    'index' => $index,
                    'errors' => $itemErrors[$index],
                    'item_received' => $item,
                ]);

                continue;
            }

            $validItems[] = $itemValidator->validated();
        }

        if ($items !== [] && $validItems === []) {
            throw new EHealthValidationException(['errors' => $itemErrors]);
        }

        return $validItems;
    }
}
