<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\MedicalEventsErrorTranslator;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Contracts\ApiErrorTranslator;
use App\Enums\Episode\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Episode extends PatientApiBase
{
    /**
     * Create episode.
     *
     * @param  string  $id
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/POST/api/patients/%7Bpatient_id%7D/episodes
     */
    public function create(string $id, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->post(self::URL . "/$id/episodes", $data);
    }

    /**
     * Update the editable parameters of an episode.
     *
     * @param  string  $patientId
     * @param  string  $episodeId
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/PATCH/api/patients/%7Bpatient_id%7D/episodes/%7Bepisode_id%7D
     */
    public function update(string $patientId, string $episodeId, array $data): PromiseInterface|EHealthResponse
    {
        return $this->patch(self::URL . "/$patientId/episodes/$episodeId", $data);
    }

    /**
     * Mark the episode as entered in error.
     *
     * @param  string  $patientId
     * @param  string  $episodeId
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/PATCH/api/patients/%7Bpatient_id%7D/episodes/%7Bepisode_id%7D/actions/cancel
     */
    public function cancel(string $patientId, string $episodeId, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$patientId/episodes/$episodeId/actions/cancel", $data);
    }

    /**
     * Close the episode with the reason and the summary behind it.
     *
     * @param  string  $patientId
     * @param  string  $episodeId
     * @param  array  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/PATCH/api/patients/%7Bpatient_id%7D/episodes/%7Bepisode_id%7D/actions/close
     */
    public function close(string $patientId, string $episodeId, array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$patientId/episodes/$episodeId/actions/close", $data);
    }

    /**
     * Get episode by ID.
     *
     * @param  string  $patientId
     * @param  string  $episodeId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/episodes/%7Bepisode_id%7D
     */
    public function getById(string $patientId, string $episodeId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateEpisode(...));

        return $this->get(self::URL . "/$patientId/episodes/$episodeId");
    }

    /**
     * Get episodes by search params.
     * Use period_from period_to to find episodes that were active in a certain period of time
     *
     * @param  string  $patientId  Person ID
     * @param  array{
     *     period_from?: string,
     *     period_to?: string,
     *     code?: string,
     *     status?: value-of<Status>,
     *     managing_organization_id?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/episodes
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateEpisodes(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query ?? []);

        return $this->get(self::URL . "/$patientId/episodes", $mergedQuery);
    }

    /**
     * Get brief information about episodes, in order not to disclose confidential and sensitive data.
     *
     * @param  string  $patientId
     * @param  array{
     *     period_start_from?: string,
     *     period_start_to?: string,
     *     period_end_from?: string,
     *     period_end_to?: string,
     *     page?: int,
     *     page_size?: int
     *     }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://medicaleventsmisapi.docs.apiary.io/#reference/medical-events/patient-summary/get-short-episodes-by-search-params
     */
    public function getShortEpisodes(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateShortEpisodes(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query ?? []);

        return $this->get(self::URL . "/$patientId/summary/episodes", $mergedQuery);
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
     * Validate episodes data from eHealth API.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateShortEpisodes(EHealthResponse $response): array
    {
        $replaced = [];
        foreach ($response->getData() as $data) {
            $replaced[] = $this->replaceEHealthPropNames($data);
        }

        $rules = collect($this->shortEpisodeValidationRules())
            ->mapWithKeys(static fn($rule, $key) => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($replaced, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Episode validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * Validate a single episode from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateEpisode(EHealthResponse $response): array
    {
        $replaced = [$this->replaceEHealthPropNames($response->getData())];

        return $this->runEpisodeValidation($replaced)[0];
    }

    /**
     * Validate a list of episodes from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateEpisodes(EHealthResponse $response): array
    {
        $replaced = [];
        foreach ($response->getData() as $data) {
            $replaced[] = $this->replaceEHealthPropNames($data);
        }

        return $this->runEpisodeValidation($replaced);
    }

    /**
     * Apply episode validation rules to a pre-processed list of episode data.
     *
     * @param  array  $replacedItems
     * @return array
     */
    private function runEpisodeValidation(array $replacedItems): array
    {
        $rules = collect($this->episodeValidationRules())
            ->mapWithKeys(static fn($rule, $key) => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($replacedItems, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Episode validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for episodes from eHealth.
     *
     * @return array
     */
    protected function shortEpisodeValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'uuid' => ['required', 'uuid'],
                'name' => ['required', 'string', 'max:255'],
                'status' => ['required', 'string', Rule::in(Status::values())],
                'ehealth_inserted_at' => ['required', 'date'],
                'ehealth_updated_at' => ['required', 'date'],
            ],
            ValidationRuleBuilder::periodRules('period'),
        );
    }

    /**
     * List of validation rules for episodes from eHealth.
     *
     * @return array
     */
    protected function episodeValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'closing_summary' => ['nullable', 'string'],
                'explanatory_letter' => ['nullable', 'string', 'max:255'],
                'uuid' => ['required', 'uuid'],
                'name' => ['required', 'string', 'max:255'],
                'status' => ['required', 'string', Rule::in(Status::values())],
                'ehealth_inserted_at' => ['required', 'date'],
                'ehealth_updated_at' => ['required', 'date'],
            ],

            // Identifier relationships
            ValidationRuleBuilder::identifierRules('care_manager', true),
            ValidationRuleBuilder::identifierRules('managing_organization', true),

            // Current diagnoses
            [
                'current_diagnoses' => ['nullable', 'array'],
                'current_diagnoses.*.rank' => ['nullable', 'integer'],
            ],
            ValidationRuleBuilder::codeableConceptRules('current_diagnoses.*.code'),
            ValidationRuleBuilder::identifierRules('current_diagnoses.*.condition'),
            ValidationRuleBuilder::codeableConceptRules('current_diagnoses.*.role'),

            // Diagnoses history
            [
                'diagnoses_history' => ['nullable', 'array'],
                'diagnoses_history.*.date' => ['nullable', 'date'],
                'diagnoses_history.*.is_active' => ['nullable', 'boolean'],
                'diagnoses_history.*.diagnoses.*.rank' => ['nullable', 'integer'],
            ],
            ValidationRuleBuilder::identifierRules('diagnoses_history.*.evidence'),
            ValidationRuleBuilder::codeableConceptRules('diagnoses_history.*.diagnoses.*.code'),
            ValidationRuleBuilder::identifierRules('diagnoses_history.*.diagnoses.*.condition'),
            ValidationRuleBuilder::codeableConceptRules('diagnoses_history.*.diagnoses.*.role'),
            ValidationRuleBuilder::periodRules('period', true),

            // Status History
            [
                'status_history' => ['required', 'array'],
                'status_history.*.status' => ['required', 'string', Rule::in(Status::values())],
                'status_history.*.ehealth_inserted_at' => ['required', 'date'],
                'status_history.*.ehealth_inserted_by' => ['required', 'uuid'],
            ],
            ValidationRuleBuilder::codeableConceptRules('status_history.*.status_reason'),

            // Codeable concept relationships
            ValidationRuleBuilder::codeableConceptRules('status_reason'),

            // Coding relationships
            ValidationRuleBuilder::codingRules('type', true),
        );
    }
}
