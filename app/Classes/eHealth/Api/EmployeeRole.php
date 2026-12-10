<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleDetails;
use App\Classes\eHealth\Api\Responses\Collections\EmployeeRoleGetMany;
use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\EmployeeRoleErrorTranslator;
use App\Contracts\ApiErrorTranslator;
use App\Contracts\EHealthApi;
use App\Enums\EmployeeRole\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeRole extends Request implements EHealthApi
{
    protected const string URL = '/api/employee_roles';

    /**
     * Get list of employee roles. At least one query parameter must be provided.
     *
     * @param  array{
     *     employee_id?: string,
     *     healthcare_service_id?: string,
     *     status?: value-of<Status>,
     *     page?: int,
     *     page_size?: int
     * } $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/employee_roles/
     */
    public function getMany(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        $mergedQuery = array_merge($this->options['query'], $query);

        return $this->get(self::URL, $mergedQuery);
    }

    /**
     * Get employee role by id.
     *
     * @param  string  $id  Employee role identifier
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/employee_roles/%7Bid%7D
     */
    public function getById(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::URL . "/$id");
    }

    /**
     * Add employee role.
     *
     * @param  array{healthcare_service_id: string, employee_id: string}  $data
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/POST/api/employee_roles
     */
    public function create(array $data): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->post(self::URL, $data);
    }

    /**
     * Deactivate a previously added employee role.
     *
     * @param  string  $uuid  Employee role identifier
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/PATCH/api/employee_roles/%7Bid%7D/actions/deactivate
     */
    public function deactivate(string $uuid): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::URL . '/' . $uuid . '/actions/deactivate');
    }

    /**
     * Get the translator of the errors the employee role resource returns.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new EmployeeRoleErrorTranslator();
    }

    /**
     * Validate employee role response (get by id, create, deactivate).
     *
     * @param  EHealthResponse  $response
     * @return EmployeeRoleDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): EmployeeRoleDetails
    {
        $validator = Validator::make($response->getData(), $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return new EmployeeRoleDetails($validator->validate());
    }

    /**
     * Validate list of employee roles.
     *
     * @param  EHealthResponse  $response
     * @return EmployeeRoleGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): EmployeeRoleGetMany
    {
        // Add *. to every rule
        $rules = collect($this->validationRules())
            ->mapWithKeys(static fn(string|array $rule, string $key): array => ["*.$key" => $rule])
            ->toArray();

        $validator = Validator::make($response->getData(), $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return new EmployeeRoleGetMany($validator->validate());
    }

    /**
     * List of validation rules for employee roles.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'healthcare_service_id' => ['required', 'uuid'],
            'employee_id' => ['required', 'uuid'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date'],
            'status' => ['required', Rule::in([Status::ACTIVE, Status::INACTIVE])],
            'is_active' => ['required', 'boolean:strict'],
            'inserted_at' => ['required', 'date'],
            'inserted_by' => ['required', 'uuid'],
            'updated_at' => ['required', 'date'],
            'updated_by' => ['required', 'uuid'],
        ];
    }
}
