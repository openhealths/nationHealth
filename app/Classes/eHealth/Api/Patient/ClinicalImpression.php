<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Enums\ClinicalImpression\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ClinicalImpression extends PatientApiBase
{
    /**
     * Get clinical impression by ID.
     *
     * @param  string  $patientId
     * @param  string  $clinicalImpressionId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/clinical_impressions/%7Bclinical_impression_id%7D
     */
    public function getById(string $patientId, string $clinicalImpressionId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateClinicalImpression(...));

        return $this->get(self::URL . "/$patientId/clinical_impressions/$clinicalImpressionId");
    }

    /**
     * Get a list of summary info about clinical impressions.
     *
     * @param  string  $patientId
     * @param  array{encounter_id?: string, episode_id?: string, code?: string, status?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/summary/clinical_impressions
     */
    public function getSummary(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateClinicalImpressions(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query ?? []);

        return $this->get(self::URL . "/$patientId/summary/clinical_impressions", $mergedQuery);
    }

    /**
     * Get a list of clinical impressions.
     *
     * @param  string  $patientId
     * @param  array{
     *     code?: string,
     *     status?: value-of<Status>,
     *     encounter_id?: string,
     *     episode_id?: string,
     *     effective_date_from?: string,
     *     effective_date_to?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/clinical_impressions
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateClinicalImpressions(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $this->format($query, ['effective_date_from', 'effective_date_to']));

        return $this->get(self::URL . "/$patientId/clinical_impressions", $mergedQuery);
    }

    /**
     * Validate a single clinical impression from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateClinicalImpression(EHealthResponse $response): array
    {
        $replaced = [$this->replaceEHealthPropNames($response->getData())];

        return $this->runClinicalImpressionValidation($replaced)[0];
    }

    /**
     * Validate a list of clinical impressions from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateClinicalImpressions(EHealthResponse $response): array
    {
        $replaced = [];
        foreach ($response->getData() as $data) {
            $replaced[] = $this->replaceEHealthPropNames($data);
        }

        return $this->runClinicalImpressionValidation($replaced);
    }

    /**
     * Apply clinical impression validation rules to a pre-processed list of clinical impression data.
     *
     * @param  array  $replacedItems
     * @return array
     */
    private function runClinicalImpressionValidation(array $replacedItems): array
    {
        $rules = collect($this->clinicalImpressionValidationRules())
            ->mapWithKeys(static fn($rule, $key) => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($replacedItems, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Clinical impression validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for clinical impressions from eHealth.
     *
     * @return array
     */
    protected function clinicalImpressionValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            // Basic fields
            [
                'uuid' => ['required', 'uuid'],
                'status' => ['required', Rule::in(Status::values())],
                'description' => ['nullable', 'string'],
                'note' => ['nullable', 'string'],
                'summary' => ['nullable', 'string'],
                'explanatory_letter' => ['nullable', 'string', 'max:255'],
                'ehealth_inserted_at' => ['required', 'date'],
                'ehealth_updated_at' => ['required', 'date'],
                'effective_date_time' => ['nullable', 'date'],
            ],

            // Identifier relationships
            ValidationRuleBuilder::identifierRules('assessor', true),
            ValidationRuleBuilder::identifierRules('encounter', true),
            ValidationRuleBuilder::identifierRules('previous'),

            // Codeable concept relationships
            ValidationRuleBuilder::codeableConceptRules('code', true),

            // Effective period
            ValidationRuleBuilder::periodRules(),

            // Findings
            [
                'findings' => ['nullable', 'array'],
                'findings.*.item_reference' => ['required_with:findings', 'array'],
                'findings.*.item_reference.identifier' => ['required_with:findings.*.item_reference', 'array'],
                'findings.*.item_reference.identifier.type' => [
                    'required_with:findings.*.item_reference.identifier',
                    'array',
                ],
                'findings.*.item_reference.identifier.type.coding' => [
                    'required_with:findings.*.item_reference.identifier.type',
                    'array',
                ],
                'findings.*.item_reference.identifier.type.coding.*.code' => [
                    'required_with:findings.*.item_reference.identifier.type.coding',
                    'string',
                    'max:255',
                ],
                'findings.*.item_reference.identifier.type.coding.*.system' => [
                    'required_with:findings.*.item_reference.identifier.type.coding',
                    'string',
                    'max:255',
                ],
                'findings.*.item_reference.identifier.type.text' => ['nullable', 'string', 'max:255'],
                'findings.*.item_reference.identifier.value' => [
                    'required_with:findings.*.item_reference.identifier',
                    'uuid',
                ],
                'findings.*.basis' => ['nullable', 'string', 'max:255'],
            ],

            // Collections of identifiers
            ValidationRuleBuilder::identifierCollectionRules('problems'),
            ValidationRuleBuilder::identifierCollectionRules('supporting_info'),
        );
    }
}
