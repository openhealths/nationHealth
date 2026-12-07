<?php

declare(strict_types=1);

namespace App\Services\Employee;

use App\Classes\eHealth\EHealth;
use App\Models\Employee\EmployeeRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Shared matching rules for linking local employee requests to eHealth employees.
 * Used by EmployeeRequestProcessor (syncOne / apply) and login EmployeeCreate.
 */
class EmployeeRequestMatcher
{
    public static function remoteDivisionUuid(array $employee): ?string
    {
        return $employee['division']['uuid'] ?? $employee['division_id'] ?? null;
    }

    /**
     * Remote Create Employee Request statuses that mean "not decided yet".
     */
    public static function isRemoteStillPending(mixed $status): bool
    {
        $value = $status instanceof \BackedEnum ? $status->value : $status;

        return is_string($value) && in_array($value, ['NEW', 'SIGNED'], true);
    }

    /**
     * Same-calendar-day comparison for local vs remote start dates.
     * Returns false when either value is empty or unparseable.
     */
    public static function datesMatchSameDay(mixed $localDate, mixed $remoteDate): bool
    {
        if ($localDate === null || $localDate === '' || $remoteDate === null || $remoteDate === '') {
            return false;
        }

        try {
            return Carbon::parse($localDate)->isSameDay(Carbon::parse($remoteDate));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Pick APPROVED employee from an eHealth list for this request.
     * Match: position + employee_type + start_date (same day when both set) + division when set.
     *
     * @param  list<array<string, mixed>>  $employeesList
     * @return array<string, mixed>|null
     */
    public function pickFromApprovedList(EmployeeRequest $request, array $employeesList): ?array
    {
        if ($employeesList === []) {
            return null;
        }

        $divisionUuid = $request->division?->uuid ?? $request->divisionUuid;
        $employeeType = $request->employeeType;
        $targetPosition = $request->position;
        $targetStartDate = $request->startDate;
        $employeeUuid = $request->employee?->uuid ?? data_get($request->revision?->data, 'employee_uuid');
        $matches = [];

        foreach ($employeesList as $remoteEmp) {
            if (!isset($remoteEmp['uuid'])) {
                Log::warning('[EmployeeRequestMatcher] Skipping remote employee record without uuid.');

                continue;
            }

            if (filled($employeeUuid) && $remoteEmp['uuid'] !== $employeeUuid) {
                continue;
            }

            $posMatch = ($remoteEmp['position'] ?? '') === $targetPosition;
            $typeMatch = ($remoteEmp['employee_type'] ?? '') === $employeeType;

            $dateMatch = true;
            if ($targetStartDate && !empty($remoteEmp['start_date'])) {
                $dateMatch = self::datesMatchSameDay($targetStartDate, $remoteEmp['start_date']);
            }

            $divisionMatch = filled($employeeUuid) || self::remoteDivisionUuid($remoteEmp) === $divisionUuid;

            if ($posMatch && $typeMatch && $dateMatch && $divisionMatch) {
                $matches[] = $remoteEmp;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Search eHealth APPROVED employees by tax_id and pick a match for the request.
     *
     * @param  string|null  $token  Access token; null uses the session token.
     * @return array<string, mixed>|null
     */
    public function findApprovedForRequest(
        EmployeeRequest $request,
        string $taxId,
        string $legalEntityUuid,
        ?string $token = null
    ): ?array {
        Log::info("[EmployeeRequestMatcher] Searching eHealth for Employee by TaxID: {$taxId}");

        try {
            $divisionUuid = $request->division?->uuid ?? $request->divisionUuid;
            $employeeType = $request->employeeType;

            $params = [
                'tax_id' => $taxId,
                'status' => 'APPROVED',
                'legal_entity_id' => $legalEntityUuid,
                'page_size' => 50,
            ];

            if ($divisionUuid) {
                $params['division_id'] = $divisionUuid;
            }

            if ($employeeType) {
                $params['employee_type'] = $employeeType;
            }

            $client = EHealth::employee();
            if ($token !== null) {
                $client->withToken($token);
            }

            $employeesList = $client->getMany($params, withIdentity: true)->validate();

            if (empty($employeesList)) {
                Log::warning(
                    "[EmployeeRequestMatcher] No APPROVED employees found in eHealth for Tax ID: {$taxId}."
                );

                return null;
            }

            return $this->pickFromApprovedList($request, $employeesList);
        } catch (\Throwable $e) {
            Log::error(
                '[EmployeeRequestMatcher] Search failed: ' . $e->getMessage(),
                ['exception' => $e, 'tax_id' => $taxId]
            );

            return null;
        }
    }
}
