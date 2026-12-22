<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Drug extends Request
{
    public const string URL = '/api/v3/drugs';

    /**
     * Receives a list of drugs.
     *
     * @param  array{
     *     innm_id?: string,
     *     innm_name?: string,
     *     innm_sctid?: string,
     *     innm_dosage_form?: string,
     *     innm_dosage_id?: string,
     *     innm_dosage_name?: string,
     *     medication_code_atc?: string,
     *     medical_program_id?: string,
     *     mr_blank_type?: string,
     *     dosage_form_is_dosed?: bool,
     *     medication_request_allowed?: bool,
     *     care_plan_activity_allowed?: bool,
     *     page?: int,
     *     page_size?: int
     * }  $filters
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://ehealthmisapi1.docs.apiary.io/#reference/public.-reimbursement/drugs/get-drugs-list-v3
     */
    public function getMany(array $filters = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        $mergedQuery = array_merge(
            [self::QUERY_PARAM_PAGE_SIZE => config('ehealth.api.page_size_max')],
            $filters,
        );

        return $this->get(self::URL, $mergedQuery);
    }

    /**
     * Validate the list of drugs with the parameters shown for a prescription.
     *
     * @param  EHealthResponse  $response
     * @return array
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): array
    {
        $data = $response->getData();

        Validator::make(['drugs' => $data], [
            'drugs' => ['present', 'list'],
            'drugs.*.id' => ['required', 'uuid'],
            'drugs.*.name' => ['required', 'string'],
            'drugs.*.form' => ['nullable', 'string'],
            'drugs.*.mr_blank_type' => ['nullable', 'string'],
            'drugs.*.dosage_form_is_dosed' => ['nullable', 'boolean'],
            'drugs.*.daily_dosage' => ['nullable', 'numeric'],
            'drugs.*.program_medications' => ['nullable', 'array'],
            'drugs.*.program_medications.*.max_daily_dosage' => ['nullable', 'numeric'],
            'drugs.*.packages' => ['nullable', 'array'],
            'drugs.*.packages.*.container_dosage' => ['required', 'array'],
            'drugs.*.packages.*.container_dosage.numerator_value' => ['required', 'numeric'],
            'drugs.*.packages.*.container_dosage.numerator_unit' => ['required', 'string'],
            'drugs.*.packages.*.container_dosage.denumerator_value' => ['required', 'numeric'],
            'drugs.*.packages.*.container_dosage.denumerator_unit' => ['required', 'string'],
            'drugs.*.packages.*.package_qty' => ['required', 'numeric'],
            'drugs.*.packages.*.package_min_qty' => ['required', 'numeric'],
            'drugs.*.packages.*.max_request_dosage' => ['nullable', 'numeric'],
            'drugs.*.packages.*.program_medications' => ['nullable', 'array'],
            'drugs.*.packages.*.program_medications.*.max_daily_dosage' => ['nullable', 'numeric'],
            'drugs.*.ingredients' => ['required', 'array'],
            'drugs.*.ingredients.*.name' => ['required', 'string'],
            'drugs.*.ingredients.*.is_primary' => ['required', 'boolean'],
            'drugs.*.ingredients.*.dosage' => ['required', 'array'],
            'drugs.*.ingredients.*.dosage.numerator_value' => ['required', 'numeric'],
            'drugs.*.ingredients.*.dosage.numerator_unit' => ['required', 'string'],
            'drugs.*.ingredients.*.dosage.denumerator_value' => ['required', 'numeric'],
            'drugs.*.ingredients.*.dosage.denumerator_unit' => ['required', 'string'],
        ])->validate();

        return $data;
    }
}
