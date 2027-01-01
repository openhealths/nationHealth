<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\MedicalEventsErrorTranslator;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Contracts\ApiErrorTranslator;
use App\Enums\Person\DiagnosticReportStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DiagnosticReport extends PatientApiBase
{
    /**
     * Create the diagnostic report for patient.
     *
     * @param  string  $uuid  Person UUID
     * @param  array  $data
     * @return EHealthResponse|PromiseInterface
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/POST/api/patients/%7Bid%7D/diagnostic_report_package
     */
    public function create(string $uuid, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->post(self::URL . "/$uuid/diagnostic_report_package", $data);
    }

    /**
     * Cancel diagnostic report package by marking the diagnostic report and related observations as entered in error.
     *
     * @param  string  $uuid  Person UUID
     * @param  array  $data
     * @return EHealthResponse|PromiseInterface
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/PATCH/api/patients/%7Bid%7D/diagnostic_report_package
     */
    public function cancel(string $uuid, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$uuid/diagnostic_report_package", $data);
    }

    /**
     * Get a diagnostic report by ID.
     *
     * @param  string  $patientId
     * @param  string  $diagnosticReportId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/diagnostic_reports/%7Bdiagnostic_report_id%7D
     */
    public function getById(string $patientId, string $diagnosticReportId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDiagnosticReport(...));

        return $this->get(self::URL . "/$patientId/diagnostic_reports/$diagnosticReportId");
    }

    /**
     * Get a list of info filtered by search params.
     *
     * @param  string  $patientId
     * @param  array{
     *     code?: string,
     *     encounter_id?: string,
     *     context_episode_id?: string,
     *     origin_episode_id?: string,
     *     issued_from?: string,
     *     issued_to?: string,
     *     based_on?: string,
     *     managing_organization_id?: string,
     *     specimen_id?: string,
     *     page?: int,
     *     page_size?: int
     *     }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/diagnostic_reports/
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDiagnosticReports(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $this->format($query, ['issued_from', 'issued_to']));

        return $this->get(self::URL . "/$patientId/diagnostic_reports", $mergedQuery);
    }

    /**
     * Get a list of summary info about diagnostic reports.
     *
     * @param  string  $patientId
     * @param  array{code?: string, issued_from?: string, issued_to?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/medical-events/GET/api/patients/%7Bpatient_id%7D/summary/diagnostic_reports/
     */
    public function getSummary(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDiagnosticReports(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query ?? []);

        return $this->get(self::URL . "/$patientId/summary/diagnostic_reports", $mergedQuery);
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
     * Validate a single diagnostic report from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateDiagnosticReport(EHealthResponse $response): array
    {
        $replaced = [$this->replaceEHealthPropNames($response->getData())];

        return $this->runDiagnosticReportValidation($replaced)[0];
    }

    /**
     * Validate a list of diagnostic reports from eHealth API response.
     *
     * @param  EHealthResponse  $response
     * @return array
     */
    protected function validateDiagnosticReports(EHealthResponse $response): array
    {
        $replaced = [];
        foreach ($response->getData() as $data) {
            $replaced[] = $this->replaceEHealthPropNames($data);
        }

        return $this->runDiagnosticReportValidation($replaced);
    }

    /**
     * Apply diagnostic report validation rules to a pre-processed list of diagnostic report data.
     *
     * @param  array  $replacedItems
     * @return array
     */
    private function runDiagnosticReportValidation(array $replacedItems): array
    {
        $rules = collect($this->diagnosticReportValidationRules())
            ->mapWithKeys(static fn($rule, $key) => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($replacedItems, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Diagnostic report validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * Validation rules for diagnostic report data.
     *
     * @return array
     */
    protected function diagnosticReportValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            // Basic fields
            [
                'uuid' => ['required', 'uuid'],
                'status' => ['required', Rule::in(DiagnosticReportStatus::values())],
                'effective_date_time' => ['nullable', 'date'],
                'issued' => ['required', 'date'],
                'primary_source' => ['required', 'boolean'],
                'performer' => ['nullable', 'array'],
                'conclusion' => ['nullable', 'string'],
                'explanatory_letter' => ['nullable', 'string', 'max:255'],
                'ehealth_inserted_at' => ['required', 'date'],
                'ehealth_updated_at' => ['required', 'date'],
            ],

            // Identifier relationships
            ValidationRuleBuilder::identifierRules('based_on'),
            ValidationRuleBuilder::identifierRules('division'),
            ValidationRuleBuilder::identifierRules('code', true),
            ValidationRuleBuilder::identifierRules('encounter'),
            ValidationRuleBuilder::identifierRules('origin_episode'),
            ValidationRuleBuilder::identifierRules('recorded_by', true),
            ValidationRuleBuilder::identifierRules('managing_organization'),

            // Codeable concept relationships
            ValidationRuleBuilder::codeableConceptRules('report_origin'),
            ValidationRuleBuilder::codeableConceptRules('conclusion_code'),
            ValidationRuleBuilder::codeableConceptRules('cancellation_reason'),

            // Codeable concept collections
            ValidationRuleBuilder::codeableConceptCollectionRules('category', true),

            // Performer relationships
            ValidationRuleBuilder::referenceRules('performer.*', true),
            ValidationRuleBuilder::referenceRules('results_interpreter'),

            // Special relationships
            ValidationRuleBuilder::paperReferralRules(),
            ValidationRuleBuilder::periodRules(),

            // Collections of identifiers
            ValidationRuleBuilder::identifierCollectionRules('specimens'),
            ValidationRuleBuilder::identifierCollectionRules('used_references'),
        );
    }
}
