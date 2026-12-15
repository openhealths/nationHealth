<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\MedicalEventsErrorTranslator;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Contracts\ApiErrorTranslator;
use App\Enums\Person\ConditionClinicalStatus;
use App\Enums\Person\ConditionVerificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Condition extends PatientApiBase
{
    /**
     * Get a list of summary info.
     *
     * @param  string  $patientId
     * @param  array{code?: string, onset_date_from?: string, onset_date_to?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/summary/conditions
     */
    public function getSummary(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateConditions(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query ?? []);

        return $this->get(self::URL . "/$patientId/summary/conditions", $mergedQuery);
    }

    /**
     * Return a condition context record by IDs.
     *
     * @param  string  $patientId
     * @param  string  $episodeId
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://medicaleventsmisapi.docs.apiary.io/#reference/medical-events/conditions/get-condition-context
     */
    public function getInEpisodeContext(
        string $patientId,
        string $episodeId,
        array $data = [],
    ): PromiseInterface|EHealthResponse {
        return $this->get(self::URL . "/$patientId/episodes/$episodeId/conditions", $data);
    }

    /**
     * Return detail data by ID.
     *
     * @param  string  $patientId
     * @param  string  $conditionId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/conditions/%7Bcondition_id%7D
     */
    public function getById(string $patientId, string $conditionId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateCondition(...));

        return $this->get(self::URL . "/$patientId/conditions/$conditionId");
    }

    /**
     * Get a list of observations.
     *
     * @param  string  $patientId
     * @param  array{
     *     code?: string,
     *     encounter_id?: string,
     *     episode_id?: string,
     *     onset_date_from?: string,
     *     onset_date_to?: string,
     *     managing_organization_id?: string,
     *     clinical_status?: string,
     *     verification_status?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/conditions
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateConditions(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $this->format($query, ['onset_date_from', 'onset_date_to']));

        return $this->get(self::URL . "/$patientId/conditions", $mergedQuery);
    }

    /**
     * Get the translator of the errors the medical events resources return.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new MedicalEventsErrorTranslator();
    }

    /**
     * Validate a single condition from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateCondition(EHealthResponse $response): array
    {
        $replaced = [$this->replaceEHealthPropNames($response->getData())];

        return $this->runConditionValidation($replaced)[0];
    }

    /**
     * Validate a list of conditions from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateConditions(EHealthResponse $response): array
    {
        $replaced = [];
        foreach ($response->getData() as $data) {
            $replaced[] = $this->replaceEHealthPropNames($data);
        }

        return $this->runConditionValidation($replaced);
    }

    /**
     * Apply condition validation rules to a pre-processed list of condition data.
     *
     * @param  array  $replacedItems
     * @return array
     */
    private function runConditionValidation(array $replacedItems): array
    {
        $rules = collect($this->conditionValidationRules())
            ->mapWithKeys(static fn($rule, $key) => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($replacedItems, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Condition validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for conditions from eHealth.
     *
     * @return array
     */
    protected function conditionValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            // Basic fields
            [
                'uuid' => ['required', 'uuid'],
                'primary_source' => ['required', 'boolean'],
                'clinical_status' => ['required', Rule::in(ConditionClinicalStatus::values())],
                'verification_status' => ['required', Rule::in(ConditionVerificationStatus::values())],
                'onset_date' => ['required', 'date'],
                'asserted_date' => ['nullable', 'date'],
                'explanatory_letter' => ['nullable', 'string', 'max:255'],
                'ehealth_inserted_at' => ['required', 'date'],
                'ehealth_updated_at' => ['required', 'date'],
            ],

            // Identifier relationships
            ValidationRuleBuilder::identifierRules('asserter'),
            ValidationRuleBuilder::identifierRules('context', true),

            // Codeable concept relationships
            ValidationRuleBuilder::codeableConceptRules('report_origin'),
            ValidationRuleBuilder::codeableConceptRules('code', true),
            ValidationRuleBuilder::codeableConceptRules('severity'),

            // Array of codeable concept
            ValidationRuleBuilder::codeableConceptCollectionRules('body_sites'),

            // Stage
            ['stage' => ['nullable', 'array']],
            ValidationRuleBuilder::codeableConceptRules('stage.summary'),

            // Evidences
            ['evidences' => ['nullable', 'array']],
            ValidationRuleBuilder::codeableConceptCollectionRules('evidences.*.codes'),
            ValidationRuleBuilder::identifierCollectionRules('evidences.*.details'),
        );
    }
}
