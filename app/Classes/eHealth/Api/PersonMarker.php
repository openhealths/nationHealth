<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Rules\InDictionary;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PersonMarker extends Request
{
    protected const string URL = '/api/persons';

    /**
     * Get the current markers of a person.
     *
     * @param  string  $personId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getMany(string $personId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMarkers(...));

        return $this->get(self::URL . "/$personId/markers");
    }

    /**
     * Update the markers of a person. The signed content carries the "markers" array, where SET items create or
     * update a marker and CANCEL items remove it; both actions may be sent in one request.
     *
     * @param  string  $personId
     * @param  array{signed_content: string}  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function update(string $personId, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMarkers(...));

        return $this->patch(self::URL . "/$personId/markers", $data);
    }

    /**
     * Validate the list of person markers, which both reading and updating the markers return.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateMarkers(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            '*.code' => ['required', new InDictionary('PERSON_MARKER_CODES')],
            '*.value' => [
                'required',
                new InDictionary(['PERSON_MARKER_AVAILABILITY_VALUES', 'PERSON_MARKER_DECEASED_STATUS_VALUES']),
            ],
            '*.reason' => [
                'nullable',
                new InDictionary(['PERSON_MARKER_AVAILABILITY_REASONS', 'PERSON_MARKER_DECEASED_STATUS_REASONS']),
            ],
            '*.updated_at' => ['required', 'date'],
            '*.updated_by' => ['required', 'uuid'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }
}
