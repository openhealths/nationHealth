<?php

declare(strict_types=1);

namespace App\Services\Employee;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\Employee\RequestStatus as LocalStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Exceptions\UnresolvedEmployeeException;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\User;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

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

    public function __construct(protected EmployeeRequestMatcher $matcher) {}

    /**
     * Sync one pending local employee request against eHealth (same outcome as login EmployeeCreate).
     * Rejected and expired requests without a decision date or revision remain eligible for details sync.
     *
     * @param  EmployeeRequest  $request
     * @param  LegalEntity  $legalEntity
     * @return array{outcome: string, message: string}
     * @throws Throwable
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
            case 'EXPIRED':
                $status = LocalStatus::from($remoteStatus);

                DB::transaction(fn() => $this->saveOutdatedDecision($request, $status, $remoteData));

                return [
                    'outcome' => $status === LocalStatus::REJECTED ? self::OUTCOME_REJECTED : self::OUTCOME_EXPIRED,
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

        if ($employeeUuid === null && is_string($taxId) && $taxId !== '') {
            $remoteEmployee = $this->matcher->findApprovedForRequest(
                $request,
                $taxId,
                $legalEntity->uuid,
            );
            $employeeUuid = is_string($remoteEmployee['uuid'] ?? null) ? $remoteEmployee['uuid'] : null;
        }

        if ($employeeUuid === null) {
            return [
                'outcome' => self::OUTCOME_FAILED,
                'message' => __('employees.sync.no_employees_found'),
            ];
        }

        $applyPayload = array_merge($remoteData, Arr::except($remoteEmployee ?? [], ['inserted_at', 'updated_at']));
        $applyPayload['employee_id'] = $employeeUuid;
        $applyPayload['status'] = $remoteEmployee['status'] ?? Status::APPROVED->value;
        $applyPayload['legal_entity_id'] = $applyPayload['legal_entity_id'] ?? $legalEntity->uuid;
        $applyPayload['party_uuid'] = data_get($remoteEmployee, 'party.uuid');

        // A single request has no final account sync after the last page.
        $this->applyApprovedRequest($request, $applyPayload, syncAccount: true);

        return [
            'outcome' => self::OUTCOME_APPROVED,
            'message' => __('employees.sync.employee_request_success'),
        ];
    }

    /**
     * Applies data from an APPROVED eHealth request to the local Employee entity.
     * The revision science degree replaces the stored one. An absent degree removes it.
     * Since the User Token response does not contain the created 'employee_id',
     * this method resolves the UUID by searching eHealth via Tax ID.
     * party_id of the request is filled from the employee.
     * legal_entity_uuid of the employee is filled from the request legal entity.
     * The request keeps its creation time and gets applied_at from eHealth updated_at.
     * If that date is absent, the request remains PARTIAL for the queued details sync.
     * A party without UUID in the revision gets the party UUID of the matched eHealth employee.
     * New positions use is_active from the employee list, falling back to employee details only if missing.
     * Applying a request to an existing position preserves its activity.
     * Lock the position and reload its revision before checking for a newer applied edit.
     * For an outdated revision, record only the decision without changing the position or its access.
     * Synchronize access only after the position date and approval are saved.
     *
     * @param  EmployeeRequest  $request  The local request entity.
     * @param  array  $eHealthData  Data array from the API response (primarily for status confirmation);
     *                              party_uuid is the party UUID of the validated eHealth employee.
     * @param  bool  $syncAccount  Transfer the account immediately only for a single request.
     * @return void
     * @throws UnresolvedEmployeeException
     * @throws Throwable
     */
    public function applyApprovedRequest(EmployeeRequest $request, array $eHealthData, bool $syncAccount = false): void
    {
        Log::info('[EmployeeRequestProcessor] Start Apply.', [
            'request_uuid' => $request->uuid,
            'eHealth_status' => $eHealthData['status'] ?? 'N/A',
        ]);

        DB::transaction(function () use ($request, $eHealthData, $syncAccount) {
            if ($request->employeeId !== null) {
                Employee::whereKey($request->employeeId)->lockForUpdate()->first();
            }

            $request->load('revision');
            if ($request->revision?->status === RevisionStatus::OUTDATED) {
                $this->saveOutdatedDecision($request, LocalStatus::APPROVED, $eHealthData);

                return;
            }

            $isCreationRequest = $request->employeeId === null && $request->isCreationRequest();

            // 1. Prepare Local Data (Source of Truth for content)
            $revisionData = $request->revision->data;
            $mappedLocalData = EHealth::employeeRequest()->mapCreate($revisionData);

            $taxId = $mappedLocalData['party']['tax_id'] ?? null;

            if (!$taxId) {
                Log::error(
                    '[EmployeeRequestProcessor] Critical: Tax ID is missing in revision data for approved request.',
                    ['request_id' => $request->id],
                );
                // [EN: Throw an exception to halt the transaction if Tax ID is missing]
                throw new RuntimeException('Cannot apply approved request: Tax ID is missing.');
            }

            // 2. Resolve Employee and Party UUIDs (from eHealth request details or Tax ID search)
            $employeeUuid = $eHealthData['employee_id'] ?? $eHealthData['employee_uuid'] ?? null;
            $partyUuid = $eHealthData['party_uuid'] ?? null;
            $isActive = $eHealthData['is_active'] ?? null;

            if (!$employeeUuid) {
                $remoteEmployee = $this->resolveRemoteEmployee($request, $taxId);
                $employeeUuid = $remoteEmployee['uuid'] ?? null;
                $partyUuid = data_get($remoteEmployee, 'party.uuid') ?? $partyUuid;
                $isActive = $remoteEmployee['is_active'] ?? $isActive;
            }

            if (!$employeeUuid) {
                throw new UnresolvedEmployeeException(
                    "No unique approved employee for request {$request->id}.",
                );
            }

            // 3. Find existing Employee by UUID or instantiate a new one
            $employee = Employee::where('uuid', $employeeUuid)->first();

            // Fallback for update scenarios (if we have a local link)
            if (!$employee && $request->employeeId) {
                $employee = Employee::find($request->employeeId);
            }

            if ($employee && !Repository::employee()->requestMatchesEmployee($request, $employee)) {
                throw new RuntimeException('Cannot apply employee request to a different employee or position.');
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
                ['status', 'start_date', 'end_date', 'position', 'employee_type'],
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
                Arr::except($mappedLocalData['employee'], ['is_active']),
                $systemOverrides,
            );

            // 6. Fill Model
            $employee->fill($finalEmployeeData);

            if ($isNew) {
                $employee->uuid = $employeeUuid; // Ensure UUID is set
                $employee->legalEntityId = $request->legalEntityId;
                $employee->userId = $request->userId;
                $employee->status = $systemOverrides['status'] ?? Status::APPROVED->value;
                $employee->isActive = $isActive ?? $this->isEmployeeActiveFromDetails($employeeUuid, $request);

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

            // 9. Update Details (Party, Documents, Phones...)
            $partyData = $mappedLocalData['party'];
            if (!$isNew && $employee->partyId) {
                // A revision UUID may predate a confirmed canonical-party relink.
                unset($partyData['uuid']);
            } elseif (blank($partyData['uuid'] ?? null) && filled($partyUuid)) {
                $partyData['uuid'] = $partyUuid;
            }

            Repository::employee()->updateDetails(
                $employee,
                $partyData,
                $mappedLocalData['documents'],
                $mappedLocalData['phones'],
                $mappedLocalData['educations'] ?? null,
                $mappedLocalData['specialities'] ?? null,
                $mappedLocalData['qualifications'] ?? null,
                $mappedLocalData['science_degree'] ?? [],
            );

            // 10. Finalize Request Status (applied_at = remote updated_at; inserted_at keeps the creation time)
            $appliedAt = $this->remoteRequestDate($eHealthData, 'updated_at');
            if ($isCreationRequest && $employee->insertedAt === null && $appliedAt !== null) {
                $employee->insertedAt = $appliedAt;
                $employee->save();
            }

            $request->update([
                'status' => LocalStatus::APPROVED,
                'party_id' => $employee->partyId ?? $request->partyId,
                'applied_at' => $appliedAt,
                'inserted_at' => $request->insertedAt ?? $this->remoteRequestDate($eHealthData, 'inserted_at'),
                'sync_status' => $appliedAt === null ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            ]);

            if ($request->revision) {
                $request->revision->update(['status' => RevisionStatus::APPLIED]);
            }

            $this->markOlderPendingEditsSuperseded($request);

            // 11. Assign roles and employee links using the same rules as login and bulk synchronization.
            $this->syncApprovedEmployeeAccess($employee, $request, $syncAccount);
        });
    }

    /**
     * After a newer edit is applied, mark the revisions of older still-pending edits for the same employee
     * in this LE as outdated so login/sync cannot re-apply yesterday's phones/documents.
     * The request status stays pending until eHealth returns the actual decision.
     *
     * @param  EmployeeRequest  $applied
     * @return void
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
            $oldRequest->revision?->update(['status' => RevisionStatus::OUTDATED]);
        }
    }

    /**
     * Read a date from the eHealth request in the application timezone.
     *
     * @param  array  $remoteData
     * @param  string  $field
     * @return Carbon|null
     */
    protected function remoteRequestDate(array $remoteData, string $field): ?Carbon
    {
        return filled($remoteData[$field] ?? null)
            ? Carbon::parse($remoteData[$field])->setTimezone(config('app.timezone'))
            : null;
    }

    /**
     * Save the eHealth decision and mark any existing revision as outdated.
     * Keep the request eligible for details sync until both the decision date and revision are available.
     *
     * @param  EmployeeRequest  $request
     * @param  LocalStatus  $status
     * @param  array  $remoteData
     * @return void
     * @throws Throwable
     */
    protected function saveOutdatedDecision(EmployeeRequest $request, LocalStatus $status, array $remoteData): void
    {
        $appliedAt = $this->remoteRequestDate($remoteData, 'updated_at');

        $request->update([
            'status' => $status,
            'applied_at' => $appliedAt,
            'inserted_at' => $request->insertedAt ?? $this->remoteRequestDate($remoteData, 'inserted_at'),
            'sync_status' => match (true) {
                $appliedAt === null || $request->revision === null => JobStatus::PARTIAL->value,
                $status === LocalStatus::APPROVED,
                $request->syncStatus === JobStatus::FAILED->value,
                $request->syncStatus === JobStatus::PARTIAL->value => JobStatus::COMPLETED->value,
                default => $request->syncStatus,
            },
        ]);

        $request->revision?->update(['status' => RevisionStatus::OUTDATED]);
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
    protected function resolveRemoteEmployee(EmployeeRequest $request, string $taxId): ?array
    {
        $legalEntityUuid = $request->loadMissing('legalEntity')->legalEntity->uuid;

        return $this->matcher->findApprovedForRequest($request, $taxId, $legalEntityUuid, $this->token);
    }

    /**
     * Confirm activity before saving a new position when the list omitted is_active.
     * Use the batch token when provided, otherwise keep the client's session token.
     * A failed lookup leaves the approval pending for the next synchronization.
     *
     * @param  string  $employeeUuid
     * @param  EmployeeRequest  $request
     * @return bool
     * @throws Throwable
     */
    protected function isEmployeeActiveFromDetails(string $employeeUuid, EmployeeRequest $request): bool
    {
        $details = EHealth::employee()
            ->when($this->token !== null, fn ($api) => $api->withToken($this->token))
            ->getDetails($employeeUuid)
            ->validate();

        if ($details['uuid'] !== $employeeUuid
            || (isset($details['legal_entity_uuid']) && $details['legal_entity_uuid'] !== $request->loadMissing('legalEntity')->legalEntity->uuid)
        ) {
            throw new RuntimeException(__('employees.request_employee_mismatch'));
        }

        return $details['status'] === Status::APPROVED->value && (bool) $details['is_active'];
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
            ->sortBy(fn(EmployeeRequest $request): array => [
                $request->createdAt?->timestamp ?? 0,
                $request->id,
            ])
            ->values();

        $apply = collect();
        $superseded = collect();

        foreach ($sorted->groupBy(
            fn(EmployeeRequest $request): string => filled($request->employeeId)
                ? 'employee-' . $request->employeeId
                : 'create-' . $request->id,
        ) as $group) {
            /** @var Collection<int, EmployeeRequest> $group */
            $latest = $group->last();
            $apply->push($latest);
            $superseded = $superseded->merge($group->filter(
                fn(EmployeeRequest $request): bool => $request->id !== $latest->id,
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
     * @throws Throwable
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
     * Leave interrupted imports without revisions for the request details job.
     * Retry unresolved identities on the next list sync. Report other failures after processing the page.
     *
     * @param  array  $eHealthData
     * @param  LegalEntity  $legalEntity
     * @return void
     * @throws Throwable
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

        $localRequests = EmployeeRequest::query()
            ->filterByLegalEntityId($legalEntity->id)
            ->whereIn('uuid', $eHealthRequests->keys())
            ->where(fn(Builder $query) => $query->pendingEhealth()
                ->orWhere(fn(Builder $expired) => $expired->whereStatus(LocalStatus::EXPIRED)
                    ->whereNull('applied_at')
                    ->whereHas('revision', fn(Builder $revision) => $revision->whereStatus(RevisionStatus::OUTDATED))))
            ->with(['revision', 'employee', 'party', 'division'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $approvedLocals = collect();
        $firstFailure = null;

        foreach ($localRequests as $localRequest) {
            $remoteRequestData = $eHealthRequests->get($localRequest->uuid);

            if (!$remoteRequestData) {
                continue;
            }

            $remoteStatus = $remoteRequestData['status'] ?? null;

            if (!$remoteStatus) {
                Log::warning(
                    "[EmployeeRequestProcessor] Remote status missing for Request UUID: {$localRequest->uuid}",
                );
                continue;
            }

            try {
                if ($remoteStatus === 'APPROVED' && $localRequest->isPendingEhealth()) {
                    // An interrupted list import has no local revision to apply. Keep it PARTIAL for the details job.
                    if ($localRequest->syncStatus === JobStatus::PARTIAL->value && $localRequest->revision === null) {
                        continue;
                    }

                    // Keep payload only in the batch map ($eHealthRequests). Do not setAttribute a
                    // pseudo-column — Eloquent update() would try to persist it and abort PG.
                    $approvedLocals->push($localRequest);
                } elseif (in_array($remoteStatus, ['APPROVED', 'REJECTED', 'EXPIRED'], true)) {
                    // A later page can report the eHealth decision of a locally superseded edit.
                    $newStatus = LocalStatus::from($remoteStatus);
                    DB::transaction(fn() => $this->saveOutdatedDecision($localRequest, $newStatus, $remoteRequestData));

                    Log::info(
                        "[EmployeeRequestProcessor] Request status updated to {$newStatus->value}. Request ID: {$localRequest->id}",
                    );
                }
            } catch (Throwable $e) {
                $firstFailure ??= $e;
                Log::error(
                    "[EmployeeRequestProcessor] Failed to process request ID {$localRequest->id}: " . $e->getMessage(),
                    ['exception' => $e],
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

                DB::transaction(function () use ($localRequest, $remoteRequestData, $supersededRequests, $eHealthRequests): void {
                    $this->applyApprovedRequest($localRequest, $remoteRequestData);

                    // Close remote APPROVED edits only after their replacement has applied successfully.
                    // A failure here must also roll back the employee content and latest request status.
                    foreach ($supersededRequests as $supersededRequest) {
                        $this->saveOutdatedDecision(
                            $supersededRequest,
                            LocalStatus::APPROVED,
                            $eHealthRequests->get($supersededRequest->uuid),
                        );
                    }
                });
            } catch (UnresolvedEmployeeException $e) {
                // Keep the whole group pending. PARTIAL would let the details job replace local revisions.
                EmployeeRequest::whereKey($supersededRequests->pluck('id')
                    ->push($localRequest->id)
                    ->all())
                    ->pendingEhealth()
                    ->update(['sync_status' => JobStatus::FAILED->value]);

                Log::warning('[EmployeeRequestProcessor] ' . $e->getMessage(), [
                    'legal_entity_id' => $legalEntity->id,
                    'employee_request_id' => $localRequest->id,
                ]);
            } catch (Throwable $e) {
                $firstFailure ??= $e;
                Log::error(
                    "[EmployeeRequestProcessor] Failed to process request ID {$localRequest->id}: " . $e->getMessage(),
                    ['exception' => $e],
                );
            }
        }

        // Insert missing requests from this eHealth page that don't exist locally.
        $localEmployeeRequestUuids = EmployeeRequest::query()
            ->filterByLegalEntityId($legalEntity->id)
            ->whereIn('uuid', $eHealthRequests->keys())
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
                'sync_status' => JobStatus::PARTIAL->value,
            ];
        }

        if (!empty($employeeRequestsUpsertData)) {
            EmployeeRequest::insert($employeeRequestsUpsertData);
        }

        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    /**
     * Link the request account to its party and recalculate access in this legal entity.
     * During bulk sync the final page determines which approved edit can transfer the account.
     *
     * @param  Employee  $employee
     * @param  EmployeeRequest  $request
     * @param  bool  $syncAccount
     * @return void
     * @throws Throwable
     */
    protected function syncApprovedEmployeeAccess(Employee $employee, EmployeeRequest $request, bool $syncAccount): void
    {
        // Link User to Party if missing (critical for the User->Employee relation)
        if ($request->userId && $employee->partyId) {
            $user = User::whereKey($request->userId)
                ->whereNull('party_id')
                ->lockForUpdate()
                ->first();

            if ($user) {
                $user->partyId = $employee->partyId;
                $user->save();
            }
        }

        if ($syncAccount) {
            Repository::employee()->linkEmployeeRequest($employee);
        }

        $employee->loadMissing(['party', 'legalEntity.type']);

        Repository::party()->syncUserEmployeesAndRoles($employee->party, $employee->legalEntity);
    }
}
