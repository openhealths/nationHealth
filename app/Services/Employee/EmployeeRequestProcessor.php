<?php

declare(strict_types=1);

namespace App\Services\Employee;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\Employee\RequestStatus as LocalStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Role;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Guard;

class EmployeeRequestProcessor
{
    use BatchLegalEntityQueries;

    public const string OUTCOME_APPROVED = 'approved';
    public const string OUTCOME_REJECTED = 'rejected';
    public const string OUTCOME_EXPIRED = 'expired';
    public const string OUTCOME_PENDING = 'pending';
    public const string OUTCOME_FAILED = 'failed';

    /**
     * Access token of the current batch for the Employee search; null uses the session token.
     */
    protected ?string $token = null;

    public function __construct(private EmployeeRequestMatcher $matcher)
    {
    }

    /**
     * Sync one pending local employee request against eHealth (same outcome as login EmployeeCreate).
     *
     * @return array{outcome: string, message: string}
     */
    public function syncSinglePendingRequest(EmployeeRequest $request, LegalEntity $legalEntity): array
    {
        if (!$request->isPendingEhealth() || !$request->uuid) {
            return [
                'outcome' => self::OUTCOME_FAILED,
                'message' => __('employees.sync.employee_request_not_pending'),
            ];
        }

        $request->loadMissing(['revision', 'employee', 'party', 'division']);

        if (!session()->get(config('ehealth.api.oauth.bearer_token'))) {
            return [
                'outcome' => self::OUTCOME_FAILED,
                'message' => __('employees.sync.session_token_missing'),
            ];
        }

        $remoteData = EHealth::employeeRequest()
            ->getDetails($request->uuid)
            ->validate();

        $remoteStatus = $remoteData['status'] instanceof \BackedEnum
            ? $remoteData['status']->value
            : $remoteData['status'];

        // One outcome / one message only. Remote NEW with uuid is keep-NEW in ESOZ
        // (submitted, often awaiting email) — not a local unsigned draft (those have no uuid
        // and never reach getDetails here).
        switch ($remoteStatus) {
            case 'REJECTED':
                $request->update([
                    'status' => LocalStatus::REJECTED,
                    'applied_at' => $this->remoteAppliedAt($remoteData),
                ]);
                $request->revision?->update(['status' => RevisionStatus::OUTDATED]);

                return [
                    'outcome' => self::OUTCOME_REJECTED,
                    'message' => __('employees.sync.employee_request_status_updated', ['status' => $remoteStatus]),
                ];

            case 'EXPIRED':
                $request->update([
                    'status' => LocalStatus::EXPIRED,
                    'applied_at' => $this->remoteAppliedAt($remoteData),
                ]);
                $request->revision?->update(['status' => RevisionStatus::OUTDATED]);

                return [
                    'outcome' => self::OUTCOME_EXPIRED,
                    'message' => __('employees.sync.employee_request_status_updated', ['status' => $remoteStatus]),
                ];

            case 'NEW':
            case 'SIGNED':
                // Do not apply revision: APPROVED Employee may already exist (edit flow).
                return [
                    'outcome' => self::OUTCOME_PENDING,
                    'message' => __('employees.sync.employee_request_still_pending'),
                ];

            case LocalStatus::APPROVED->value:
                break;

            default:
                return [
                    'outcome' => self::OUTCOME_FAILED,
                    'message' => __('employees.sync.employee_request_status_updated', ['status' => (string) $remoteStatus]),
                ];
        }

        // Get EmployeeRequest Data has no employee_id — resolve via local edit link or Employee list search.
        $taxId = data_get($request->revision?->data, 'party.tax_id');
        $remoteEmployee = null;
        $employeeUuid = null;

        if (filled($request->employeeId)) {
            $employeeUuid = Employee::whereKey($request->employeeId)->value('uuid');
        }

        $employeeUuid ??= $this->employeeIdByRequest($request);

        if ($employeeUuid === null && is_string($taxId) && $taxId !== '') {
            $remoteEmployee = $this->matcher->findApprovedForRequest(
                $request,
                $taxId,
                $legalEntity->uuid
            );
            $employeeUuid = is_string($remoteEmployee['uuid'] ?? null) ? $remoteEmployee['uuid'] : null;
        }

        if ($employeeUuid === null) {
            return [
                'outcome' => self::OUTCOME_FAILED,
                'message' => __('employees.sync.no_employees_found'),
            ];
        }

        $applyPayload = array_merge($remoteData, $remoteEmployee ?? []);
        $applyPayload['employee_id'] = $employeeUuid;
        $applyPayload['status'] = $remoteEmployee['status'] ?? Status::APPROVED->value;
        $applyPayload['legal_entity_id'] = $applyPayload['legal_entity_id'] ?? $legalEntity->uuid;
        $applyPayload['party_uuid'] = data_get($remoteEmployee, 'party.uuid');

        $this->applyApprovedRequest($request, $applyPayload);

        return [
            'outcome' => self::OUTCOME_APPROVED,
            'message' => __('employees.sync.employee_request_success'),
        ];
    }

    /**
     * Applies data from an APPROVED eHealth request to the local Employee entity.
     * The revision science degree replaces the stored one; an absent degree removes it.
     * Since the User Token response does not contain the created 'employee_id',
     * this method resolves the UUID by searching eHealth via Tax ID.
     * party_id of the request is filled from the employee.
     * legal_entity_uuid of the employee is filled from the request legal entity.
     * The request gets applied_at in the application timezone and the COMPLETED sync status;
     * its inserted_at keeps the creation time.
     * The employee UUID is taken from Get Employee ID by Employee Request ID (MIS token), then from the Tax ID search.
     * Party, documents, phones, educations, specialities, qualifications and science degree are taken
     * from Get Employee details; the revision is used when the details are unavailable.
     * A party without UUID in the revision gets the party UUID of the matched eHealth employee.
     *
     * @param  EmployeeRequest  $request  The local request entity.
     * @param  array  $eHealthData  Data array from the API response (primarily for status confirmation);
     *                              party_uuid is the party UUID of the validated eHealth employee.
     * @throws \Throwable
     */
    public function applyApprovedRequest(EmployeeRequest $request, array $eHealthData): void
    {
        Log::info('[EmployeeRequestProcessor] Start Apply.', [
            'request_uuid' => $request->uuid,
            'eHealth_status' => $eHealthData['status'] ?? 'N/A',
        ]);

        DB::transaction(function () use ($request, $eHealthData) {
            // 1. Prepare Local Data (Source of Truth for content)
            $revisionData = $request->revision->data;
            $mappedLocalData = EHealth::employeeRequest()->mapCreate($revisionData);

            $taxId = $mappedLocalData['party']['tax_id'] ?? null;

            if (!$taxId) {
                Log::error(
                    '[EmployeeRequestProcessor] Critical: Tax ID is missing in revision data for approved request.',
                    ['request_id' => $request->id]
                );
                // [EN: Throw an exception to halt the transaction if Tax ID is missing]
                throw new \RuntimeException('Cannot apply approved request: Tax ID is missing.');
            }

            // 2. Resolve Employee and Party UUIDs (from eHealth request details, MIS lookup or Tax ID search)
            $employeeUuid = $eHealthData['employee_id']
                ?? $eHealthData['employee_uuid']
                ?? $this->employeeIdByRequest($request);
            $partyUuid = $eHealthData['party_uuid'] ?? null;

            if (!$employeeUuid) {
                $remoteEmployee = $this->resolveRemoteEmployee($request, $taxId);
                $employeeUuid = $remoteEmployee['uuid'] ?? null;
                $partyUuid = data_get($remoteEmployee, 'party.uuid') ?? $partyUuid;
            }

            if (!$employeeUuid) {
                throw new \RuntimeException(
                    "Critical: Could not resolve Employee UUID from eHealth by searching Tax ID for Request {$request->id}"
                );
            }

            // 3. Find existing Employee by UUID or instantiate a new one
            $employee = Employee::where('uuid', $employeeUuid)->first();

            // Fallback for update scenarios (if we have a local link)
            if (!$employee && $request->employeeId) {
                $employee = Employee::find($request->employeeId);
            }

            if ($employee && !Repository::employee()->requestMatchesEmployee($request, $employee)) {
                throw new \RuntimeException('Cannot apply employee request to a different employee or position.');
            }

            $isNew = false;
            if (!$employee) {
                $isNew = true;
                Log::info("[EmployeeRequestProcessor] Creating NEW Employee locally with UUID {$employeeUuid}");

                $employee = new Employee();
                $employee->uuid = $employeeUuid;
            }

            // 4. Prepare System Overrides
            // We prioritize eHealth status and dates, but use local ID for Division
            $systemOverrides = Arr::only(
                $eHealthData,
                ['status', 'start_date', 'end_date', 'position', 'employee_type']
            );

            // Handle Division: API returns UUID, we need local ID
            if (isset($eHealthData['division_id'])) {
                $divisionUuid = $eHealthData['division_id'];
                if (is_string($divisionUuid) && strlen($divisionUuid) === 36) {
                    $division = Division::where('uuid', $divisionUuid)->first();
                    if ($division) {
                        $systemOverrides['division_id'] = $division->id;
                    }
                    // If not found locally, we rely on the Revision data (mappedLocalData) which has the correct int ID
                } else {
                    $systemOverrides['division_id'] = $divisionUuid;
                }
            }

            // 5. Merge Data: Revision (Base) + System Overrides
            $finalEmployeeData = array_merge(
                $mappedLocalData['employee'],
                $systemOverrides
            );

            // 6. Fill Model
            $employee->fill($finalEmployeeData);

            if ($isNew) {
                $employee->uuid = $employeeUuid; // Ensure UUID is set
                $employee->legalEntityId = $request->legalEntityId;
                $employee->userId = $request->userId;
                $employee->status = $systemOverrides['status'] ?? Status::APPROVED->value;

                if ($request->partyId) {
                    $employee->partyId = $request->partyId;
                }
            }

            $employee->legalEntityUuid ??= $request->loadMissing('legalEntity')->legalEntity?->uuid;

            // 7. Save to DB
            $employee->save();

            Log::info("[EmployeeRequestProcessor] Employee Saved. ID: {$employee->id}");

            // 8. Link Request to Employee
            if ($request->employeeId !== $employee->id) {
                $request->update([
                                     'employee_id' => $employee->id,
                                     'party_id' => $employee->partyId ?? $request->partyId,
                                 ]);
            }

            // 9. Update Details (Party, Documents, Phones...) from Get Employee details, or from the revision
            $partyData = $mappedLocalData['party'];
            if (!$isNew && $employee->partyId) {
                // A revision UUID may predate a confirmed canonical-party relink.
                unset($partyData['uuid']);
            } elseif (blank($partyData['uuid'] ?? null) && filled($partyUuid)) {
                $partyData['uuid'] = $partyUuid;
            }

            $details = $this->employeeDetails($employeeUuid) ?? [
                'party' => $partyData,
                'documents' => $mappedLocalData['documents'],
                'phones' => $mappedLocalData['phones'],
                'educations' => $mappedLocalData['educations'] ?? null,
                'specialities' => $mappedLocalData['specialities'] ?? null,
                'qualifications' => $mappedLocalData['qualifications'] ?? null,
                'scienceDegree' => $mappedLocalData['science_degree'] ?? [],
            ];

            Repository::employee()->updateDetails(
                $employee,
                $details['party'],
                $details['documents'],
                $details['phones'],
                $details['educations'],
                $details['specialities'],
                $details['qualifications'],
                $details['scienceDegree']
            );

            // 10. Assign Roles to User
            $this->assignUserRoles($employee, $request->legalEntityId, $request->userId);

            // 11. Finalize Request Status (applied_at = remote updated_at; inserted_at keeps the creation time)
            $appliedAt = $this->remoteAppliedAt($eHealthData);
            if (blank($employee->insertedAt)) {
                $employee->insertedAt = $appliedAt;
                $employee->save();
            }

            $request->update([
                'status' => LocalStatus::APPROVED,
                'party_id' => $employee->partyId ?? $request->partyId,
                'applied_at' => $appliedAt,
                'inserted_at' => $request->insertedAt ?? $appliedAt,
                'sync_status' => JobStatus::COMPLETED->value,
            ]);

            if ($request->revision) {
                $request->revision->update(['status' => RevisionStatus::APPLIED]);
            }

            $this->markOlderPendingEditsSuperseded($request);
        });
    }

    /**
     * After a newer edit is applied, close older still-pending edits for the same employee
     * in this LE so login/sync cannot re-apply yesterday's phones/documents.
     */
    public function markOlderPendingEditsSuperseded(EmployeeRequest $applied): void
    {
        if (blank($applied->employeeId) || blank($applied->legalEntityId)) {
            return;
        }

        $olderPending = EmployeeRequest::query()
            ->with('revision')
            ->filterByLegalEntityId((int) $applied->legalEntityId)
            ->where('employee_id', $applied->employeeId)
            ->where('id', '!=', $applied->id)
            ->pendingEhealth()
            ->whereNotNull('uuid')
            ->where(function ($query) use ($applied): void {
                $query->where('created_at', '<', $applied->createdAt)
                    ->orWhere(function ($inner) use ($applied): void {
                        $inner->where('created_at', $applied->createdAt)
                            ->where('id', '<', $applied->id);
                    });
            })
            ->get();

        foreach ($olderPending as $oldRequest) {
            $oldRequest->update([
                'status' => LocalStatus::EXPIRED,
                'applied_at' => now(),
            ]);
            $oldRequest->revision?->update(['status' => RevisionStatus::OUTDATED]);
        }
    }

    /**
     * eHealth request updated_at in the application timezone is the authoritative applied_at for terminal statuses.
     */
    private function remoteAppliedAt(array $remoteData): Carbon
    {
        return filled($remoteData['updated_at'] ?? null)
            ? Carbon::parse($remoteData['updated_at'])->setTimezone(config('app.timezone'))
            : now();
    }

    /**
     * Returns employee_id of the approved request from Get Employee ID by Employee Request ID with the MIS token.
     *
     * @param  EmployeeRequest  $request
     * @return string|null Null when the request has no UUID, the MIS token is unavailable or the position is not linked yet.
     */
    protected function employeeIdByRequest(EmployeeRequest $request): ?string
    {
        if (blank($request->uuid)) {
            return null;
        }

        try {
            return EHealth::employeeRequest()->getEmployeeIdWithMisToken($request->uuid)->validate()['employee_id'] ?? null;
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|RuntimeException|ValidationException $exception) {
            Log::warning('[EmployeeRequestProcessor] Employee id lookup with the MIS token failed', [
                'employee_request_id' => $request->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Returns Get Employee details grouped by entities and validated against the eHealth contract.
     *
     * @param  string  $employeeUuid
     * @return array|null Null when the details are unavailable.
     */
    protected function employeeDetails(string $employeeUuid): ?array
    {
        try {
            $client = EHealth::employee();

            if ($this->token !== null) {
                $client->withToken($this->token);
            }

            return $client->getDetails($employeeUuid, groupByEntities: true)->validate();
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|ValidationException $exception) {
            Log::warning('[EmployeeRequestProcessor] Get Employee details failed, the revision is applied', [
                'employee_uuid' => $employeeUuid,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Resolves the approved eHealth employee by searching eHealth using Tax ID.
     * Since User Token endpoints do not return the created ID, we must find it
     * by matching Tax ID + Position + Start Date within the legal entity of the request.
     *
     * @param  EmployeeRequest  $request
     * @param  string  $taxId
     * @return array|null Validated eHealth employee with uuid and party.uuid.
     */
    private function resolveRemoteEmployee(EmployeeRequest $request, string $taxId): ?array
    {
        $legalEntityUuid = $request->loadMissing('legalEntity')->legalEntity->uuid;

        return $this->matcher->findApprovedForRequest($request, $taxId, $legalEntityUuid, $this->token);
    }

    /**
     * Among approved local requests, keep only the newest per employee_id.
     * Creates (no employee_id) are kept individually. Older superseded edits are returned separately.
     *
     * @param  Collection<int, EmployeeRequest>  $approvedRequests
     * @return array{apply: Collection<int, EmployeeRequest>, superseded: Collection<int, EmployeeRequest>}
     */
    public function partitionLatestApprovedPerEmployee(Collection $approvedRequests): array
    {
        $sorted = $approvedRequests
            ->sortBy(fn (EmployeeRequest $request): array => [
                $request->createdAt?->timestamp ?? 0,
                $request->id,
            ])
            ->values();

        $apply = collect();
        $superseded = collect();

        foreach ($sorted->groupBy(
            fn (EmployeeRequest $request): string => filled($request->employeeId)
                ? 'employee-'.$request->employeeId
                : 'create-'.$request->id
        ) as $group) {
            /** @var Collection<int, EmployeeRequest> $group */
            $latest = $group->last();
            $apply->push($latest);
            $superseded = $superseded->merge($group->filter(
                fn (EmployeeRequest $request): bool => $request->id !== $latest->id
            ));
        }

        return [
            'apply' => $apply->values(),
            'superseded' => $superseded->values(),
        ];
    }

    /**
     * Processes a batch of remote Employee Request data from eHealth with the batch access token
     * and restores the previous token afterwards.
     *
     * @param  array  $eHealthData
     * @param  LegalEntity  $legalEntity
     * @param  string|null  $token  Batch access token; null uses the session token.
     * @return void
     */
    public function processBatch(array $eHealthData, LegalEntity $legalEntity, ?string $token = null): void
    {
        $previousToken = $this->token;
        $this->token = $token;

        try {
            $this->processBatchData($eHealthData, $legalEntity);
        } finally {
            $this->token = $previousToken;
        }
    }

    /**
     * Processes a batch of remote Employee Request data from eHealth with the current access token.
     *
     * @param  array  $eHealthData
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    protected function processBatchData(array $eHealthData, LegalEntity $legalEntity): void
    {
        // Fix for single object response vs array response
        // If eHealth returns a single associative array (has 'uuid' or 'id'), wrap it in a list.
        if (!empty($eHealthData) && (isset($eHealthData['uuid']) || isset($eHealthData['id']))) {
            $eHealthData = [$eHealthData];
        }

        $eHealthRequests = collect($eHealthData)->keyBy('uuid');

        if ($eHealthRequests->isEmpty()) {
            return;
        }

        $localPendingRequests = EmployeeRequest::query()
            ->filterByLegalEntityId($legalEntity->id)
            ->pendingEhealth()
            ->whereIn('uuid', $eHealthRequests->keys())
            ->with(['revision', 'employee', 'party', 'division'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $approvedLocals = collect();

        foreach ($localPendingRequests as $localRequest) {
            $remoteRequestData = $eHealthRequests->get($localRequest->uuid);

            if (!$remoteRequestData) {
                continue;
            }

            $remoteStatus = $remoteRequestData['status'] ?? null;

            if (!$remoteStatus) {
                Log::warning(
                    "[EmployeeRequestProcessor] Remote status missing for Request UUID: {$localRequest->uuid}"
                );
                continue;
            }

            try {
                if ($remoteStatus === 'APPROVED') {
                    // Keep payload only in the batch map ($eHealthRequests). Do not setAttribute a
                    // pseudo-column — Eloquent update() would try to persist it and abort PG.
                    $approvedLocals->push($localRequest);
                } elseif (in_array($remoteStatus, ['REJECTED', 'EXPIRED'], true)) {
                    $newStatus = match ($remoteStatus) {
                        'REJECTED' => LocalStatus::REJECTED,
                        'EXPIRED' => LocalStatus::EXPIRED,
                        default => null,
                    };

                    if ($newStatus) {
                        $localRequest->update([
                            'status' => $newStatus,
                            'applied_at' => now(),
                        ]);
                        $localRequest->revision?->update(['status' => RevisionStatus::OUTDATED]);

                        Log::info(
                            "[EmployeeRequestProcessor] Request status updated to {$newStatus->value}. Request ID: {$localRequest->id}"
                        );
                    }
                }
            } catch (\Throwable $e) {
                Log::error(
                    "[EmployeeRequestProcessor] Failed to process request ID {$localRequest->id}: ".$e->getMessage(),
                    ['exception' => $e]
                );
            }
        }

        $partition = $this->partitionLatestApprovedPerEmployee($approvedLocals);
        $supersededByEmployee = $partition['superseded']->groupBy('employeeId');

        foreach ($partition['apply'] as $localRequest) {
            try {
                $remoteRequestData = $eHealthRequests->get($localRequest->uuid);
                // Capture the group before applying: a create request can acquire employeeId during apply.
                $supersededRequests = $supersededByEmployee->get($localRequest->employeeId, collect());

                DB::transaction(function () use ($localRequest, $remoteRequestData, $supersededRequests): void {
                    $this->applyApprovedRequest($localRequest, $remoteRequestData);

                    // Close remote APPROVED edits only after their replacement has applied successfully.
                    // A failure here must also roll back the employee content and latest request status.
                    foreach ($supersededRequests as $supersededRequest) {
                        $supersededRequest->update([
                            'status' => LocalStatus::APPROVED,
                            'applied_at' => now(),
                        ]);
                        $supersededRequest->revision?->update(['status' => RevisionStatus::OUTDATED]);
                    }
                });
            } catch (\Throwable $e) {
                Log::error(
                    "[EmployeeRequestProcessor] Failed to process request ID {$localRequest->id}: ".$e->getMessage(),
                    ['exception' => $e]
                );
            }
        }

        // Logic to insert missing requests from eHealth that don't exist locally
        $localEmployeeRequestUuids = EmployeeRequest::query()
            ->filterByLegalEntityId($legalEntity->id)
            ->pluck('uuid')
            ->toArray();

        $employeeRequestsUpsertData = [];

        foreach ($eHealthData as $ehealthEmployeeRequest) {
            if (in_array($ehealthEmployeeRequest['uuid'], $localEmployeeRequestUuids, true)) {
                continue;
            }

            // Check if 'inserted_at' exists, otherwise use current time
            $insertedAt = isset($ehealthEmployeeRequest['inserted_at'])
                ? Carbon::parse($ehealthEmployeeRequest['inserted_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')
                : now();

            $employeeRequestsUpsertData[] = [
                'uuid' => $ehealthEmployeeRequest['uuid'],
                'inserted_at' => $insertedAt,
                'status' => $ehealthEmployeeRequest['status'],
                'legal_entity_id' => $legalEntity->id,
                'sync_status' => JobStatus::PARTIAL->value
            ];
        }

        if (!empty($employeeRequestsUpsertData)) {
            EmployeeRequest::insert($employeeRequestsUpsertData);
        }
    }

    /**
     * Assigns the employee type role to the users of the employee party for every guard of the user model that has
     * this role globally or in the legal entity of the request
     * and restores the default guard and the permissions team afterwards.
     */
    private function assignUserRoles(Employee $employee, int $legalEntityId, ?int $requestUserId = null): void
    {
        // Link User to Party if missing (critical for the User->Employee relation)
        if ($requestUserId && $employee->partyId) {
            $user = \App\Models\User::find($requestUserId);
            if ($user && !$user->partyId) {
                $user->partyId = $employee->partyId;
                $user->save();
            }
        }

        $users = $employee->party->users()->get();

        if ($users->isEmpty() && $requestUserId) {
            $requestUser = \App\Models\User::find($requestUserId);

            if ($requestUser) {
                $users = collect([$requestUser]);
            }
        }

        if ($users->isEmpty()) {
            return;
        }

        $roleName = $employee->employeeType;
        $guards = $roleName
            ? Role::whereName($roleName)
                ->whereIn('guard_name', array_keys((array) config('auth.guards')))
                ->where(static fn (Builder $query) => $query->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legalEntityId))
                ->pluck('guard_name')
                ->unique()
                ->all()
            : [];
        $savedGuard = Auth::getDefaultDriver();
        $savedTeamId = getPermissionsTeamId();

        try {
            foreach ($users as $user) {
                $employee->users()->syncWithoutDetaching([$user->id]);

                if (!$user->partyId && $employee->partyId) {
                    $user->partyId = $employee->partyId;
                    $user->save();
                }

                if (!$roleName) {
                    continue;
                }

                setPermissionsTeamId($legalEntityId);

                foreach (array_intersect($guards, Guard::getNames($user)->all()) as $guard) {
                    if ($user->unsetRelation('roles')->roles->where('guard_name', $guard)->contains('name', $roleName)) {
                        continue;
                    }

                    Auth::shouldUse($guard);
                    $user->assignRole($roleName);
                }
            }
        } finally {
            Auth::shouldUse($savedGuard);
            setPermissionsTeamId($savedTeamId);
        }
    }
}
