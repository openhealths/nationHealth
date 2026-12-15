<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\MedicalEventsErrorTranslator;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Contracts\ApiErrorTranslator;
use App\Core\Arr;
use App\Enums\Person\ObservationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Observation extends PatientApiBase
{
    /**
     * Return an observation context record by IDs.
     *
     * @param  string  $patientUuid
     * @param  string  $episodeUuid
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getInEpisodeContext(
        string $patientUuid,
        string $episodeUuid,
        array $data = [],
    ): PromiseInterface|EHealthResponse {
        return $this->get(self::URL . "/$patientUuid/episodes/$episodeUuid/observations", $data);
    }

    /**
     * Get observation by ID.
     *
     * @param  string  $patientId
     * @param  string  $observationId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/observations/%7Bobservation_id%7D
     */
    public function getById(string $patientId, string $observationId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateObservation(...));

        return $this->get(self::URL . "/$patientId/observations/$observationId");
    }

    /**
     * Get a list of summary info about observations.
     *
     * @param  string  $patientId
     * @param  array{code?: string, issued_from?: string, issued_to?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/summary/observations
     */
    public function getSummary(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateObservations(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $this->format($query, ['issued_from', 'issued_to']));

        return $this->get(self::URL . "/$patientId/summary/observations", $mergedQuery);
    }

    /**
     * Get a list of observations.
     *
     * @param  string  $patientId
     * @param  array{
     *     code?: string,
     *     encounter_id?: string,
     *     diagnostic_report_id?: string,
     *     episode_id?: string,
     *     issued_from?: string,
     *     issued_to?: string,
     *     device_id?: string,
     *     managing_organization_id?: string,
     *     specimen_id?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/observations
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateObservations(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $this->format($query, ['issued_from', 'issued_to']));

        return $this->get(self::URL . "/$patientId/observations", $mergedQuery);
    }

    /**
     * Get a detail info about observation summary.
     *
     * @param  string  $patientId
     * @param  string  $id  Observation ID
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://medicaleventsmisapi.docs.apiary.io/#reference/medical-events/patient-summary/get-observation-by-id
     */
    public function getSummaryById(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        return $this->get(self::URL . "/$patientId/summary/observations/$id");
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
     * Validate a single observation from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateObservation(EHealthResponse $response): array
    {
        $replaced = [$this->replaceEHealthPropNames(Arr::toSnakeCase($response->getData()))];

        return $this->runObservationValidation($replaced)[0];
    }

    /**
     * Validate a list of observations from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateObservations(EHealthResponse $response): array
    {
        $replaced = [];
        foreach ($response->getData() as $data) {
            $replaced[] = $this->replaceEHealthPropNames(Arr::toSnakeCase($data));
        }

        return $this->runObservationValidation($replaced);
    }

    /**
     * Apply observation validation rules to a pre-processed list of observation data.
     *
     * @param  array  $replacedItems
     * @return array
     */
    private function runObservationValidation(array $replacedItems): array
    {
        $rules = collect($this->observationValidationRules())
            ->mapWithKeys(static fn($rule, $key) => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($replacedItems, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Observation validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * Validation rules for observation data.
     *
     * @return array
     */
    protected function observationValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            // Basic fields
            [
                'uuid' => ['required', 'string'],
                'status' => ['required', Rule::in(ObservationStatus::values())],
                'effective_date_time' => ['nullable', 'date'],
                'issued' => ['required', 'date'],
                'ehealth_inserted_at' => ['required', 'date'],
                'ehealth_updated_at' => ['required', 'date'],
                'primary_source' => ['required', 'boolean'],
                'comment' => ['nullable', 'string'],
                'reference_ranges' => ['nullable', 'array'], // TODO: add validation
                'explanatory_letter' => ['nullable', 'string', 'max:255'],
            ],
            ValidationRuleBuilder::periodRules(),

            // Identifier relationships
            ValidationRuleBuilder::identifierRules('diagnostic_report'),
            ValidationRuleBuilder::identifierRules('context'),
            ValidationRuleBuilder::identifierCollectionRules('performer'),
            ValidationRuleBuilder::identifierRules('specimen'),
            ValidationRuleBuilder::identifierRules('device'),
            ValidationRuleBuilder::identifierCollectionRules('based_on'),

            // Codeable concept relationships
            ValidationRuleBuilder::codeableConceptRules('code', true),
            ValidationRuleBuilder::codeableConceptRules('report_origin'),
            ValidationRuleBuilder::codeableConceptRules('interpretation'),
            ValidationRuleBuilder::codeableConceptRules('body_site'),
            ValidationRuleBuilder::codeableConceptRules('method'),

            // Codeable concept collections
            ValidationRuleBuilder::codeableConceptCollectionRules('categories', true),

            // Effective period
            ValidationRuleBuilder::periodRules(),

            // Observation value
            $this->valueValidationRules(),

            // Components
            [
                'components' => ['nullable', 'array'],
                'components.*.reference_ranges' => ['nullable', 'array'],
                'components.*.value_codeable_concept.coding.*.extension' => ['nullable', 'array'],
            ],
            ValidationRuleBuilder::codeableConceptRules('components.*.code'),
            ValidationRuleBuilder::codeableConceptRules('components.*.interpretation'),
            $this->valueValidationRules('components.*.'),
        );
    }

    /**
     * Validation rules for observation value fields.
     *
     * @param  string  $prefix
     * @return array
     */
    private function valueValidationRules(string $prefix = ''): array
    {
        return ValidationRuleBuilder::merge(
            [
                $prefix . 'value_quantity' => ['nullable', 'array'],
                $prefix . 'value_quantity.value' => ['required_with:' . $prefix . 'value_quantity', 'numeric'],
                $prefix . 'value_quantity.comparator' => ['nullable', 'string', 'max:255'],
                $prefix . 'value_quantity.unit' => ['nullable', 'string', 'max:255'],
                $prefix . 'value_quantity.system' => ['nullable', 'string', 'max:255'],
                $prefix . 'value_quantity.code' => ['nullable', 'string', 'max:255'],

                $prefix . 'value_string' => ['nullable', 'string'],
                $prefix . 'value_boolean' => ['nullable', 'boolean'],
                $prefix . 'value_date_time' => ['nullable', 'date'],
                $prefix . 'value_time' => ['nullable', 'string', 'max:255'],

                $prefix . 'value_range' => ['nullable', 'array'],
                $prefix . 'value_ratio' => ['nullable', 'array'],
                $prefix . 'value_sampled_data' => ['nullable', 'array'],
            ],
            ValidationRuleBuilder::codeableConceptRules($prefix . 'value_codeable_concept'),
        );
    }

}
