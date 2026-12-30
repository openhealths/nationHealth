<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Enums\Party\VerificationStatus;
use GuzzleHttp\Promise\PromiseInterface;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Employee extends EHealthRequest
{
    public const string URL = '/api/employees';

    /**
     * If true, groups the response by entities associated with the employee, e.g., employee itself, party, educations, specialities, etc.
     */
    public bool $groupByEntities = false;

    /**
     * Gets a single page of employees from E-Health.
     * It now attaches a validator to process the response.
     *
     * @param  array  $filters  An associative array of query parameters to filter the results.
     * @param  int  $page  The page number to fetch.
     * @param  bool  $withIdentity  Retain division and tax identity for request matching and for linking synced positions to divisions.
     * @return PromiseInterface|EHealthResponse The EHealthResponse object containing the validated and transformed data.
     * @throws EHealthConnectionException
     */
    public function getMany(array $filters, int $page = 1, bool $withIdentity = false): PromiseInterface|EHealthResponse
    {
        $this->setValidator(fn (EHealthResponse $response): array => $this->validateMany($response, $withIdentity));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::URL, $mergedQuery);
    }

    /**
     * @throws EHealthConnectionException
     */
    public function getDetails(string $uuid, $query = null, bool $groupByEntities = false): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));
        $this->groupByEntities = $groupByEntities;

        return $this->get(self::URL . '/' . $uuid, $query);
    }

    /**
     * Deactivate an employee with the STOPPED or ENTERED_IN_ERROR status.
     * The response contains the deactivated employee and is validated as employee details grouped by entities.
     *
     * @param  string  $uuid  The UUID of the employee.
     * @param  array{status: string, end_date?: string}  $data  Prepared request body.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/PATCH/api/employees/{id}/actions/deactivate
     */
    public function deactivate(string $uuid, array $data): PromiseInterface|EHealthResponse
    {
        $this->groupByEntities = true;
        $this->setValidator($this->validateDetails(...));

        return $this->patch(self::URL . '/' . $uuid . '/actions/deactivate', $data);
    }

    /**
     * Validates the response for a list of employees.
     *
     * Get Employees returns is_active for each position. Accept older responses without the flag.
     * employee_type is required for local storage. Normalize dates and UTC timestamps to Y-m-d.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @param  bool  $withIdentity  Keep division, division_id and party.tax_id.
     * @return array The validated and transformed data.
     */
    protected function validateMany(EHealthResponse $response, bool $withIdentity = false): array
    {
        $transformedData = [];
        foreach ($response->getData() as $item) {
            $transformedData[] = self::replaceEHealthPropNames($item);
        }

        $rules = [
            '*' => 'required|array',
            '*.uuid' => 'required|uuid',
            '*.status' => 'required|string',
            '*.position' => 'required|string',
            '*.employee_type' => 'required|string',
            '*.start_date' => 'required|date',
            '*.end_date' => 'nullable|date',
            '*.is_active' => 'sometimes|boolean',
            '*.party' => 'required|array',
            '*.party.uuid' => 'required|uuid',
            '*.party.no_tax_id' => 'sometimes|boolean',
            '*.party.first_name' => 'required|string',
            '*.party.last_name' => 'required|string',
            '*.party.second_name' => 'nullable|string',
            '*.doctor' => 'sometimes|array',
            '*.doctor.specialities' => 'required_with:*.doctor|array',
            '*.doctor.specialities.*.speciality' => 'required_with:*.doctor|string',
            '*.doctor.specialities.*.speciality_officio' => 'required_with:*.doctor|boolean',
            '*.doctor.specialities.*.attestation_date' => 'required_with:*.doctor|date_format:Y-m-d',
            '*.doctor.specialities.*.attestation_name' => 'required_with:*.doctor|string',
            '*.doctor.specialities.*.certificate_number' => 'required_with:*.doctor|string',
            '*.doctor.specialities.*.level' => 'string',
        ];

        if ($withIdentity) {
            $rules += [
                '*.division' => 'nullable|array',
                '*.division.uuid' => 'sometimes|uuid',
                '*.division_id' => 'nullable|uuid',
                '*.party.tax_id' => 'nullable|string',
            ];
        }

        $validator = Validator::make($transformedData, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth Employee validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return array_map(static function (array $employee): array {
            $employee['start_date'] = Carbon::parse($employee['start_date'])->toDateString();
            if (isset($employee['end_date'])) {
                $employee['end_date'] = Carbon::parse($employee['end_date'])->toDateString();
            }

            return $employee;
        }, $validator->validated());
    }

    /**
     * Validates the response for a single employee.
     * Keep the legal entity UUID, when provided, for the owner login check.
     *
     * start_date and end_date are returned as Y-m-d.
     * Grouped result: a section absent in the response is null, an explicit null or empty list is [].
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated and transformed data.
     */
    protected function validateDetails(EHealthResponse $response): array
    {
        $transformedData = self::replaceEHealthPropNames($response->getData());

        $employeeTypeKey = strtolower($transformedData['employee_type'] ?? '');
        $medTypes = implode(',', config('ehealth.medical_employees', []));

        $rules = [
            'uuid' => 'required|uuid',
            'status' => 'required|string',
            'position' => 'required|string',
            'employee_type' => 'required|string',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date',
            'is_active' => 'required|boolean',

            'division' => 'nullable|array',

            'party' => 'required|array',
            'party.uuid' => 'required|uuid',
            'party.no_tax_id' => 'sometimes|boolean',
            'party.tax_id' => 'required|string',
            'party.first_name' => 'required|string',
            'party.last_name' => 'required|string',
            'party.second_name' => 'nullable|string',
            'party.about_myself' => 'nullable|string',
            'party.working_experience' => 'nullable|integer',
            'party.gender' => 'nullable|string',
            'party.birth_date' => 'required|date',
            'party.verification_status' => ['required', Rule::enum(VerificationStatus::class)->only(VerificationStatus::OVERALL_STATUSES)],
            'party.declaration_count' => 'nullable|integer',
            'party.declaration_limit' => 'nullable|integer',

            'party.phones' => 'nullable|array',
            'party.phones.*.type' => 'required|string',
            'party.phones.*.number' => 'required|string',

            'party.documents' => 'nullable|array',
            'party.documents.*.type' => 'required|string',
            'party.documents.*.number' => 'required|string',
            'party.documents.*.issued_by' => 'nullable|string',
            'party.documents.*.issued_at' => 'nullable|date_format:Y-m-d',
            'party.documents.*.expiration_date' => 'nullable|date_format:Y-m-d',
        ];

        // If not grouping by entities, extract and validate the legal entity UUID from the transformed data.
        if (!$this->groupByEntities) {
            $legalEntityUuid = $transformedData['legal_entity_id'] ?? $transformedData['legal_entity']['uuid'] ?? null;

            if ($legalEntityUuid !== null) {
                $transformedData['legal_entity_uuid'] = $legalEntityUuid;
                $rules['legal_entity_uuid'] = 'required|uuid';
            }
        }

        if (!empty($employeeTypeKey)) {
            $rules[$employeeTypeKey] = 'required_if:employee_type,' . $medTypes . '|array';

            $rules["{$employeeTypeKey}.specialities"] = "nullable|array"; // TODO temporary fix for data inconsistency with eHealth
            $rules["{$employeeTypeKey}.specialities.*.speciality"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.speciality_officio"] = "required|boolean";
            $rules["{$employeeTypeKey}.specialities.*.attestation_date"] = "required|date_format:Y-m-d";
            $rules["{$employeeTypeKey}.specialities.*.attestation_name"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.certificate_number"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.level"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.qualification_type"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.valid_to_date"] = 'nullable|date_format:Y-m-d';

            $rules["{$employeeTypeKey}.educations"] = "required_with:{$employeeTypeKey}|array|min:1";
            $rules["{$employeeTypeKey}.educations.*.city"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.country"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.degree"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.diploma_number"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.institution_name"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.speciality"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.issued_date"] = "nullable|date_format:Y-m-d";

            $rules["{$employeeTypeKey}.science_degree"] = 'nullable|array';
            $rules["{$employeeTypeKey}.science_degree.country"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.city"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.degree"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.institution_name"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.diploma_number"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.speciality"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.issued_date"] = 'nullable|date_format:Y-m-d';

            $rules["{$employeeTypeKey}.qualifications"] = 'sometimes|array';
            $rules["{$employeeTypeKey}.qualifications.*.type"] = "required_with:{$employeeTypeKey}.qualifications|string";
            $rules["{$employeeTypeKey}.qualifications.*.institution_name"] = "required_with:{$employeeTypeKey}.qualifications|string";
            $rules["{$employeeTypeKey}.qualifications.*.speciality"] = "required_with:{$employeeTypeKey}.qualifications|string";
            $rules["{$employeeTypeKey}.qualifications.*.issued_date"] = "nullable|date_format:Y-m-d"; // optional because of the sync with test eHealth instance
            $rules["{$employeeTypeKey}.qualifications.*.certificate_number"] = "nullable|string"; // optional because of the sync with test instance
            //            $rules["{$employeeTypeKey}.qualifications.*.valid_to"] = "nullable|date_format:Y-m-d|after_or_equal:{$employeeTypeKey}.qualifications.*.issued_date";
            $rules["{$employeeTypeKey}.qualifications.*.valid_to"] = "nullable|date_format:Y-m-d";
            $rules["{$employeeTypeKey}.qualifications.*.additional_info"] = 'nullable|string';
        }

        $validator = Validator::make($transformedData, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth Employee validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        $validated = $validator->validated();

        $validated['start_date'] = Carbon::parse($validated['start_date'])->toDateString();
        if (isset($validated['end_date'])) {
            $validated['end_date'] = Carbon::parse($validated['end_date'])->toDateString();
        }

        if (!$this->groupByEntities) {
            return $validated;
        }

        $party = Arr::pull($validated, 'party', []);
        $doctorData = Arr::pull($validated, $employeeTypeKey, []);
        $receivedParty = $transformedData['party'] ?? [];
        $receivedDoctorData = $transformedData[$employeeTypeKey] ?? [];

        $section = static fn (?array $source, ?array $received, string $key): ?array => is_array($received) && array_key_exists($key, $received)
            ? (($source ?? [])[$key] ?? [])
            : null;

        return [
            'employee' => new EmployeeDetails($validated),
            'party' => Arr::except($party, ['documents', 'phones']),
            'documents' => $section($party, $receivedParty, 'documents'),
            'phones' => $section($party, $receivedParty, 'phones'),
            'educations' => $section($doctorData, $receivedDoctorData, 'educations'),
            'specialities' => $section($doctorData, $receivedDoctorData, 'specialities'),
            'qualifications' => $section($doctorData, $receivedDoctorData, 'qualifications'),
            'scienceDegree' => $section($doctorData, $receivedDoctorData, 'science_degree'),
            'division' => $validated['division'] ?? null,
        ];
    }

    /**
     * Replaces eHealth property names with the ones used in the application (e.g., id -> uuid).
     *
     * @param  array  $properties  Raw properties from a single API item.
     * @return array Properties with application-friendly names.
     */
    protected static function replaceEHealthPropNames(array $properties): array
    {
        $replaced = [];
        foreach ($properties as $name => $value) {
            switch ($name) {
                case 'id':
                    $replaced['uuid'] = $value;
                    break;
                case 'party':
                    $value['uuid'] = $value['id'];
                    unset($value['id']);
                    $replaced['party'] = $value;
                    break;
                case 'division':
                    if (is_array($value)) {
                        $value['uuid'] = $value['id'];
                        unset($value['id']);
                    }
                    $replaced['division'] = $value;
                    break;
                case 'legal_entity':
                    if (is_array($value)) {
                        $value['uuid'] = $value['id'];
                        unset($value['id']);
                    }
                    $replaced['legal_entity'] = $value;
                    break;
                default:
                    $replaced[$name] = $value;
                    break;
            }
        }

        return $replaced;
    }
}
