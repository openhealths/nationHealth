<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\Districts;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Regions;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\SettlementDetails;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Settlements;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Streets;
use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Address extends Request
{
    protected const string URL = '/api/uaddresses';
    protected const int PAGE_DEFAULT_NUMBER = 1;
    protected const int PAGE_REGION_SIZE = 30;

    /**
     * Get list of regions by search params.
     *
     * @param  array{name?: string, koatuu?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/regions
     */
    public function getRegions(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateRegions(...));

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            [
                'page' => self::PAGE_DEFAULT_NUMBER,
                'page_size' => self::PAGE_REGION_SIZE
            ],
            $query
        );

        return $this->get(self::URL . '/regions', $mergedQuery);
    }

    /**
     * Validate region response fields and wrap each record for DTO mapping.
     *
     * @param  EHealthResponse  $response
     * @return Regions
     * @throws EHealthValidationException
     */
    protected function validateRegions(EHealthResponse $response): Regions
    {
        $validator = Validator::make($response->getData(), [
            '*' => 'array',
            '*.id' => 'required|string',
            '*.name' => 'required_without:*.region|nullable|string',
            '*.region' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            $message = implode(', ', $validator->errors()->all());

            throw new EHealthValidationException(
                ['error' => ['message' => $message]],
                $response->errorTranslator(),
            );
        }

        return new Regions($validator->validated());
    }

    /**
     * Get list of districts by search params.
     *
     * @param  array{region_id?: string, region?: string, name?: string, koatuu?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/districts
     */
    public function getDistricts(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDistricts(...));

        $mergedQuery = \array_merge(
            $this->options['query'] ?? [],
            [
                'page' => 1,
                'page_size' => 10
            ],
            $query
        );

        return $this->get(self::URL . '/districts', $mergedQuery);
    }

    /**
     * Get districts belonging to the region identified by its eHealth UUID.
     *
     * @param  string  $regionId  The selected region's (area's) eHealth UUID.
     * @param  array{name?: string, koatuu?: string, page?: int, page_size?: int}  $query
     * @param  string|null  $region  The selected region's name, included in validated records for DTO mapping.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/regions/290f1ee-6c54-4b01-90e6-d701748f0851/districts
     */
    public function getDistrictsByRegion(string $regionId, array $query = [], ?string $region = null): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->districtsByRegionValidator($regionId, $region));

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            ['page' => 1, 'page_size' => 10],
            $query,
        );

        return $this->get(self::URL . '/regions/' . rawurlencode($regionId) . '/districts', $mergedQuery);
    }

    /**
     * Create a response validator that captures the selected region's data.
     * This validator is used to ensure that the response contains valid district data for the specified region.
     *
     * @param  string  $regionId  The region UUID used for the scoped request.
     * @param  string|null  $region  The selected region's name from the address form.
     * @return Closure(EHealthResponse): Districts
     */
    protected function districtsByRegionValidator(string $regionId, ?string $region): Closure
    {
        return fn(EHealthResponse $response): Districts => $this->validateDistricts($response, $regionId, $region);
    }

    /**
     * Validate district response fields and wrap each record for DTO mapping.
     *
     * @param  EHealthResponse  $response
     * @param  string|null  $regionId  The region UUID used for the scoped request.
     * @param  string|null  $region  The selected region's name from the address form.
     * @return Districts
     * @throws EHealthValidationException
     */
    protected function validateDistricts(EHealthResponse $response, ?string $regionId = null, ?string $region = null): Districts
    {
        $validator = Validator::make($response->getData(), [
            '*' => 'array',
            '*.id' => 'nullable|string',
            '*.name' => 'nullable|string',
            '*.district' => 'nullable|string',
            '*.region_id' => 'nullable|string',
            '*.region' => 'nullable|string',
            '*.koatuu' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            $message = implode(', ', $validator->errors()->all());

            throw new EHealthValidationException(
                ['error' => ['message' => $message]],
                $response->errorTranslator(),
            );
        }

        return new Districts($validator->validated(), $regionId, $region);
    }

    /**
     * Use this method to obtain list of cities. If you want to reduce amount of data that is going through your application.
     * Use 'name', 'region', 'district' or 'koatuu classifier' filters and show only cities you are interested in.
     *
     * @param  array{name?: string, region?: string, district?: string, koatuu?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/settlements
     */
    public function getSettlements(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSettlements(...));

        $mergedQuery = \array_merge(
            $this->options['query'] ?? [],
            [
                'page' => 1,
                'page_size' => 10
            ],
            $query
        );

        return $this->get(self::URL . '/settlements', $mergedQuery);
    }

    /**
     * Validate settlement response fields and wrap each record for DTO mapping.
     *
     * @param  EHealthResponse  $response
     * @return Settlements
     *
     * @throws EHealthValidationException
     */
    protected function validateSettlements(EHealthResponse $response): Settlements
    {
        $validator = Validator::make($response->getData(), [
            '*' => 'array',
            '*.id' => 'nullable|string',
            '*.name' => 'nullable|string',
            '*.settlement_name' => 'nullable|string',
            '*.type' => 'nullable|string',
            '*.district' => 'nullable|string',
            '*.district_id' => 'nullable|string',
            '*.region_id' => 'nullable|string',
            '*.region' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            $message = implode(', ', $validator->errors()->all());

            throw new EHealthValidationException(
                ['error' => ['message' => $message]],
                $response->errorTranslator(),
            );
        }

        return new Settlements($validator->validated());
    }

    /**
     * Search settlements belonging to the district identified by its eHealth UUID.
     *
     * @param  string  $districtId  The selected district's eHealth UUID.
     * @param  array{name?: string, koatuu?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/districts/290f1ee-6c54-4b01-90e6-d701748f0851/settlements
     */
    public function getSettlementsByDistrict(string $districtId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSettlementsByDistrict(...));

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            ['page' => 1, 'page_size' => 10],
            $query,
        );

        return $this->get(self::URL . '/districts/' . rawurlencode($districtId) . '/settlements', $mergedQuery);
    }

    /**
     * Validate the settlement IDs and names returned by the district endpoint.
     *
     * @param  EHealthResponse  $response
     * @return Settlements
     *
     * @throws EHealthValidationException
     */
    protected function validateSettlementsByDistrict(EHealthResponse $response): Settlements
    {
        $validator = Validator::make($response->getData(), [
            '*' => 'array',
            '*.id' => 'required|uuid',
            '*.settlement_name' => 'required|string',
            '*.type' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            throw new EHealthValidationException(
                ['error' => ['message' => implode(', ', $validator->errors()->all())]],
                $response->errorTranslator(),
            );
        }

        return new Settlements($validator->validated());
    }

    /**
     * Get settlement details by ID.
     *
     * @param  string  $id  The settlement's eHealth UUID
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/settlements/%7Bid%7D
     */
    public function getSettlementDetails(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator(fn(EHealthResponse $response): SettlementDetails => $this->validateSettlementDetails($response, $id));

        return $this->get(self::URL . '/settlements/' . rawurlencode($id));
    }

    /**
     * Validate the settlement details and wrap the record for DTO mapping.
     *
     * @param  EHealthResponse  $response
     * @param  string  $id  The settlement's eHealth UUID
     * @throws EHealthValidationException
     */
    protected function validateSettlementDetails(EHealthResponse $response, string $id): SettlementDetails
    {
        $validator = Validator::make($response->getData(), [
            'id' => ['required', 'uuid', Rule::in([$id])],
            'name' => 'required_without:settlement_name|nullable|string',
            'settlement_name' => 'nullable|string',
            'type' => 'nullable|string',
            'region' => 'required|string',
            'region_id' => 'nullable|string',
            'district' => 'nullable|string',
            'district_id' => 'nullable|uuid',
            'koatuu' => 'nullable|string',
            'mountain_group' => 'nullable|boolean',
            'parent_settlement' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            throw new EHealthValidationException(
                ['error' => ['message' => implode(', ', $validator->errors()->all())]],
                $response->errorTranslator(),
            );
        }

        return new SettlementDetails($validator->validated());
    }

    /**
     * Get list of streets by search params.
     *
     * @param  array{settlement_id: string, name?: string, type?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/streets
     */
    public function getStreets(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateStreets(...));

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            [
                'page' => 1,
                'page_size' => 10
            ],
            $query
        );

        return $this->get(self::URL . '/streets', $mergedQuery);
    }

    /**
     * Validate street search records and keep the response field names for DTO mapping.
     *
     * @param  EHealthResponse  $response
     * @return Streets
     *
     * @throws EHealthValidationException
     */
    protected function validateStreets(EHealthResponse $response): Streets
    {
        $validator = Validator::make($response->getData(), [
            '*' => 'array',
            '*.id' => 'required|string',
            '*.name' => 'required_without:*.street_name|nullable|string',
            '*.street_name' => 'nullable|string',
            '*.type' => 'nullable|string',
            '*.street_type' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            throw new EHealthValidationException(
                ['error' => ['message' => implode(', ', $validator->errors()->all())]],
                $response->errorTranslator(),
            );
        }

        return new Streets($validator->validated());
    }
}
