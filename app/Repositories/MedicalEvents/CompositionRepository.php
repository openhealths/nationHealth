<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionGetMany;
use App\Dto\CodeableConcept\Model as CodeableConceptData;
use App\Dto\Composition\Event\Model as EventData;
use App\Dto\Composition\Event\ValidityPeriod;
use App\Dto\Composition\Integration\Model as IntegrationData;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\Relation\Model as RelationData;
use App\Dto\Composition\SubmissionSnapshot;
use App\Dto\Identifier\Model as IdentifierData;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionExtension;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Enums\JobStatus;
use App\Events\EHealthSubmissionUpdated;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\EhealthJob;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionEvent;
use App\Models\MedicalEvents\Sql\CompositionIntegration;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @property Composition $model
 */
class CompositionRepository extends BaseRepository
{
    /**
     * @param  Composition  $model  The SQL model used for patient-scoped queries.
     */
    public function __construct(Composition $model)
    {
        parent::__construct($model);
    }

    /**
     * Load the local document and its read context only for the clinical subject.
     */
    public function findForPatientByUuid(Person|Preperson $patient, string $uuid): ?Composition
    {
        return $this->patientRecordQuery($patient, $uuid)->first();
    }

    public function findForPatientByUuidOrFail(Person|Preperson $patient, string $uuid): Composition
    {
        return $this->patientRecordQuery($patient, $uuid)->firstOrFail();
    }

    /**
     * Match the stored document to the original review, including the mother for a birth conclusion.
     * A later attempt can reuse the same local record.
     */
    public function findForReviewOrFail(
        Person|Preperson $patient,
        ?int $id,
        ?string $uuid,
        CompositionType $type,
        string $subjectUuid,
        string $focusUuid,
    ): Composition {
        $record = $uuid ? $this->findForPatientByUuid($patient, $uuid) : null;
        if (!$record?->hasReadContext
            || $record->id !== $id
            || $record->type !== $type
            || $record->subjectUuid !== $subjectUuid
            || ($type === CompositionType::NEWBORN && $record->sectionFocusUuid !== $focusUuid)) {
            throw (new ModelNotFoundException())->setModel(Composition::class);
        }

        return $record;
    }

    /**
     * A preliminary birth document can be opened from either the mother's or the newborn's card.
     */
    public function findPreliminaryForCardOrFail(Person|Preperson $card, string $uuid, CompositionType $type): Composition
    {
        if (!$card->uuid) {
            throw (new ModelNotFoundException())->setModel(Composition::class);
        }

        $query = $this->model->newQuery()
            ->whereUuid($uuid)
            ->whereStatus(CompositionStatus::PRELIMINARY->value)
            ->forType($type->value)
            ->withAllRelations();

        if ($type === CompositionType::NEWBORN && $card instanceof Person) {
            $query->forFocus($card->uuid)->with('preperson');
        } else {
            $query->forPatient($card)->forSubject($card->uuid);
        }

        $record = $query->firstOrFail();
        if (!$record->hasReadContext || !$record->belongsToCard($card)
            || ($type === CompositionType::NEWBORN && !$record->sectionFocusUuid)) {
            throw (new ModelNotFoundException())->setModel(Composition::class);
        }

        return $record;
    }

    /**
     * A continuation stays on the same clinical subject, even after a signed identification merge.
     */
    public function findForContinuation(Person|Preperson $patient, string $uuid): ?Composition
    {
        if (!$patient->uuid) {
            return null;
        }

        return Composition::forPatient($patient)
            ->forSubject($patient->uuid)
            ->whereUuid($uuid)
            ->withDisabilityCaseRelations()
            ->first();
    }

    /**
     * Recheck the selected predecessor against the same terminal cases offered in the registry.
     */
    public function findForClarification(Person|Preperson $patient, string $uuid): ?Composition
    {
        return $this->clarifiableCases($patient, $uuid)->first();
    }

    /**
     * @return Collection<int, Composition> Each disability case has its own last signed document.
     */
    public function getClarifiableCompositions(Person|Preperson $patient): Collection
    {
        return $this->clarifiableCases($patient);
    }

    /**
     * @return Collection<string, Composition> Candidates on this subject or a signed predecessor card.
     */
    public function relatedDocuments(Composition $source): Collection
    {
        if ($source->relatedIdentifiers->isEmpty()) {
            return collect();
        }

        $patient = $source->person ?? $source->preperson;
        if (!$patient || $patient->uuid !== $source->subjectUuid) {
            return collect();
        }

        $targets = $source->relatedIdentifiers->pluck('value');

        return Composition::whereIn('uuid', $targets)
            ->forPatientWithSignedMerges($patient)
            ->with(['encounter', 'episodeOfCare', 'subject', 'preperson', 'typeConcept.coding'])
            ->get()
            ->filter(fn(Composition $target) => $target->hasReadContext && $target->belongsToCard($target->preperson ?? $patient))
            ->toBase()
            ->keyBy('uuid');
    }

    /**
     * A successor can reference this record in any position, including after a replacement.
     */
    public function hasSignedSuccessor(Composition $record): bool
    {
        return Composition::whereStatus(CompositionStatus::FINAL->value)->referencing($record->uuid)->exists();
    }

    /**
     * Follow only continuation links on this subject. A missing or circular link cannot
     * provide a reliable start date for clarification or a treatment violation.
     *
     * @return Collection<int, Composition> Oldest first.
     */
    public function disabilityCase(Composition $last): Collection
    {
        $chain = $last->newCollection();
        $record = $last;

        do {
            if (!$record || $chain->has($record->uuid)) {
                throw new CompositionGuardException(__('compositions.errors.related_unreadable'));
            }
            $chain->put($record->uuid, $record);

            $links = $record->relatedIdentifiers->whereIn('pivot.code', ['appends', 'transforms']);
            if ($links->isEmpty()) {
                break;
            }
            if ($links->count() !== 1 || !$last->subjectUuid) {
                throw new CompositionGuardException(__('compositions.errors.related_unreadable'));
            }

            $record = Composition::whereUuid($links->first()->value)
                ->where('person_id', $last->personId)
                ->where('preperson_id', $last->prepersonId)
                ->forSubject($last->subjectUuid)
                ->whereIn('status', [CompositionStatus::FINAL, CompositionStatus::AMENDED])
                ->with('relatedIdentifiers')
                ->first();
        } while (true);

        // Only the links are needed to discover the chain. Fetch the clinical fields once for all predecessors.
        $chain->loadMissing(Composition::DISABILITY_CASE_RELATIONS);
        foreach ($chain as $item) {
            if (!$item->eventPeriodStartDate
                || !$item->eventPeriodEndDate
                || $item->category !== $last->category
                || $item->type !== CompositionType::TEMP_DISABILITY) {
                throw new CompositionGuardException(__('compositions.errors.related_unreadable'));
            }
        }

        return $chain->toBase()->reverse()->values();
    }

    /**
     * A changed period or link can alter the case boundaries. Clarification also copies
     * the findings from each document, so those must still match the stored record.
     */
    public function matchesDisabilityCaseRecord(Composition $record, CompositionData $document, bool $clarification): bool
    {
        $period = $document->event[0]->period ?? [];
        if ($document->author?->value !== $record->authorUuid
            || $document->status !== $record->status
            || $this->relationKeys($document) !== $this->relationKeys($record)
            || $this->periodDate($period['start'] ?? null) !== $record->eventPeriodStartDate
            || $this->periodDate($period['end'] ?? null) !== $record->eventPeriodEndDate) {
            return false;
        }

        if (!$clarification) {
            return true;
        }

        return (bool) $document->isAccident === (bool) $record->isAccident
            && (bool) $document->isIntoxicated === (bool) $record->isIntoxicated
            && $document->treatmentViolation === $record->treatmentViolation
            && $document->treatmentViolationDate === $record->treatmentViolationDate?->toDateString();
    }

    /**
     * Detect changes to the clinical values the doctor reviewed before signing.
     * A new title or transport metadata alone should not require another review.
     *
     * @param  Composition|null  $context  Stored record to use when eHealth omits the custodian.
     */
    public function reviewFingerprint(Composition|CompositionData $document, ?Composition $context = null): string
    {
        if ($document instanceof Composition) {
            $categoryCode = $document->categoryConcept?->coding->first()?->code;
            $custodianUuid = $document->custodian?->value;
            $birthDate = $document->newbornBirthDate?->toDateString();
            $violationDate = $document->treatmentViolationDate?->toDateString();
        } else {
            $categoryCode = $document->categoryCode;
            $custodianUuid = isset($document->provided['custodian'])
                ? $document->custodian?->value
                : $context?->custodian?->value;
            $birthDate = $document->newbornBirthDate;
            $violationDate = $document->treatmentViolationDate;
        }

        // Keep the field order stable so an open review stays valid across deployments.
        $clinicalValues = [
            $categoryCode,
            $this->reviewEvents($document),
            $this->relationKeys($document),
            $custodianUuid,
            $document->informWithUuid,
            $document->newbornSex,
            $birthDate,
            $document->treatmentViolation,
            $violationDate,
            (bool) $document->isAccident,
            (bool) $document->isIntoxicated,
            (bool) $document->isForeignTreatment,
            (bool) $document->isForceRenew,
        ];

        return hash('sha256', json_encode($clinicalValues, JSON_THROW_ON_ERROR));
    }

    public function hasActiveBirthConclusion(string $subjectUuid): bool
    {
        return $this->model->newQuery()->forSubject($subjectUuid)->activeBirthConclusions()->exists();
    }

    /**
     * Save an editable local draft without reserving a submission.
     */
    public function saveDraft(
        CompositionData $data,
        Person|Preperson $patient,
        ?Composition $composition = null,
        ?int $revision = null,
    ): Composition {
        return $this->storageTransaction(
            fn(): Composition => $this->saveDraftLocked($data, $patient, $composition, $revision),
        );
    }

    /**
     * Import one patient-scoped search page. Only the caller can tell whether the search
     * was restricted to this subject when a summary omits its subject.
     *
     * @return Collection<int, Composition> Stored summaries in search order, ready for authorized detail reads.
     */
    public function sync(Person|Preperson $patient, CompositionGetMany $compositions): Collection
    {
        if ($compositions->isEmpty()) {
            return collect();
        }

        $items = $compositions->toBase()->values()->map(function (CompositionDetails $details) use ($patient): CompositionData {
            $data = objectMapper()->map($details, new CompositionData($patient));
            $this->assertRemoteDocument($patient, $data);

            return $data;
        });

        return $this->storageTransaction(function () use ($patient, $items): Collection {
            // Lock overlapping pages in the same order. Include foreign owners so assignOwner can reject them.
            $records = Composition::whereIn('uuid', $items->pluck('uuid'))
                ->orderBy('uuid')
                ->lockForUpdate()
                ->with($this->pageRelations($items))
                ->get()
                ->keyBy('uuid');

            foreach ($items->sortBy('uuid') as $data) {
                $record = $records->get($data->uuid) ?? new Composition();
                $records->put($data->uuid, $this->syncLockedRecord($patient, $data, $record));
            }

            $records->loadMissing(['subject', 'encounter', 'episodeOfCare']);

            return $items->map(static fn(CompositionData $data) => $records->get($data->uuid));
        });
    }

    /**
     * Import a single document. A creation result promotes the original draft in place.
     */
    public function syncOne(Person|Preperson $patient, CompositionData $data, ?Composition $composition = null): Composition
    {
        $this->assertRemoteDocument($patient, $data);

        return $this->storageTransaction(function () use ($patient, $data, $composition): Composition {
            $current = $this->lockForSync($data, $composition);

            return $this->syncLockedRecord($patient, $data, $current, $composition)->refresh();
        });
    }

    /**
     * Check the current draft after waiting for any competing submission.
     */
    public function deleteDraft(Composition $composition, Person|Preperson $patient, int $revision): void
    {
        $this->storageTransaction(function () use ($composition, $patient, $revision): void {
            $patient = $this->lockPatientForWrite($patient);
            $draft = $this->lockDraft($composition, $patient, $revision);
            if ($draft->latestSubmission) {
                throw new CompositionGuardException(__('compositions.errors.draft_changed'));
            }

            $this->syncEvents($draft, []);
            $this->syncRelations($draft, []);
            $draft->delete();
            $this->deleteDetachedFields($draft->getAttributes());
        });
    }

    /**
     * @param  list<IntegrationData>  $integrations  An empty snapshot clears all previous results.
     * @return bool False when the response cannot supersede the stored snapshot.
     */
    public function syncIntegrations(Composition $composition, array $integrations): bool
    {
        return $this->storageTransaction(function () use ($composition, $integrations): bool {
            $composition->newQuery()->whereKey($composition->id)->lockForUpdate()->firstOrFail();

            return $this->replaceIntegrations($composition, $integrations);
        });
    }

    /**
     * Restore a creation or signing attempt only when its saved subject and focus match the card.
     */
    public function findSubmissionByRemoteJobIdOrFail(Person|Preperson $card, string $remoteJobId, CompositionType $type): CompositionLink
    {
        $operation = CompositionLink::whereHref(CompositionLink::jobHref($remoteJobId))
            ->creationOrSignature($type)
            ->with(['job', 'composition'])
            ->firstOrFail();

        $snapshot = $operation->submissionSnapshot;
        if (!$snapshot || !$operation->composition) {
            throw (new ModelNotFoundException())->setModel(CompositionLink::class);
        }

        if ($type === CompositionType::NEWBORN && $card instanceof Person) {
            $matchesCard = $snapshot['form']['sectionFocusUuid'] === $card->uuid
                && Preperson::whereKey($operation->composition->prepersonId)
                    ->whereUuid($snapshot['form']['subjectUuid'])
                    ->exists();
        } else {
            $owner = $card instanceof Person ? $operation->composition->personId : $operation->composition->prepersonId;
            $matchesCard = $owner === $card->id && data_get($snapshot, 'form.subjectUuid') === $card->uuid;
        }

        if (!$matchesCard) {
            throw (new ModelNotFoundException())->setModel(CompositionLink::class);
        }

        return $operation;
    }

    /**
     * A history link names one attempt. Without a link ID, show the latest creation or signature.
     */
    public function findSubmissionForStatusOrFail(int $compositionId, ?int $linkId): CompositionLink
    {
        return CompositionLink::with(['job', 'composition'])
            ->where('linkable_id', $compositionId)
            ->when($linkId !== null, fn($query) => $query->whereKey($linkId))
            ->creationOrSignature()
            ->latest('id')
            ->firstOrFail();
    }

    public function findForRejectionDetailsOrFail(Person|Preperson $card, User $user, int $recordId, int $linkId): Composition
    {
        $record = $this->model->newQuery()
            ->visibleOnCard($card, $user)
            ->with(['latestSubmission.job', 'preperson', 'subject', 'typeConcept.coding', 'sectionFocus'])
            ->findOrFail($recordId);

        // A retry in another tab may have replaced the attempt shown in the registry.
        if ($record->latestSubmission?->id !== $linkId) {
            throw (new ModelNotFoundException())->setModel(CompositionLink::class, [$linkId]);
        }

        return $record;
    }

    /**
     * Save the draft and reserve the request in one transaction so a second tab cannot submit it again.
     */
    public function beginCreation(
        CompositionData $data,
        Person|Preperson $patient,
        User $user,
        int $legalEntityId,
        SubmissionSnapshot $snapshot,
        ?Composition $composition = null,
        ?int $revision = null,
    ): CompositionLink {
        return $this->storageTransaction(function () use ($data, $patient, $user, $legalEntityId, $snapshot, $composition, $revision): CompositionLink {
            $record = $this->saveDraftLocked($data, $patient, $composition, $revision);
            $this->assertSubmissionAuthor($user, $legalEntityId, $record->authorUuid);

            return $this->startSubmission($record, $user->id, $legalEntityId, CompositionAction::CREATE, $snapshot)
                ->setRelation('composition', $record);
        });
    }

    /**
     * A registry refresh can import a preliminary document before CREATE returns its UUID.
     * Keep it unsigned until the worker can merge it into the original draft.
     */
    public function hasPendingCreation(Composition $record, Person|Preperson $patient): bool
    {
        return CompositionLink::forPatient($patient)
            ->pendingCreations($record->type)
            ->whereHas('job', fn(Builder $job) => $job
                ->where('request_data->context->author', $record->authorUuid)
                ->where('request_data->context->encounter', $record->encounterUuid)
                ->where('request_data->context->episode', $record->episodeOfCareUuid)
                ->where(fn($result) => $result
                    ->whereNull('response_data->compositionUuid')
                    ->orWhere('response_data->compositionUuid', $record->uuid)))
            ->exists();
    }

    /**
     * Keep the signature attempt separate from the creation that produced the preliminary document.
     */
    public function beginSignature(
        Composition $record,
        Person|Preperson $patient,
        User $user,
        int $legalEntityId,
        SubmissionSnapshot $snapshot,
    ): CompositionLink {
        return $this->beginOperation($record, $patient, $user, $legalEntityId, CompositionAction::SIGN, $snapshot);
    }

    /**
     * Reserve the cancellation while the document is still eligible.
     */
    public function beginCancellation(
        Composition $record,
        Person|Preperson $patient,
        User $user,
        int $legalEntityId,
    ): CompositionLink {
        return $this->beginOperation($record, $patient, $user, $legalEntityId, CompositionAction::CANCEL);
    }

    /**
     * Track the registry retry independently of the document's signature.
     */
    public function beginErlnRetry(
        Composition $record,
        Person|Preperson $patient,
        User $user,
        int $legalEntityId,
    ): CompositionLink {
        return $this->beginOperation($record, $patient, $user, $legalEntityId, CompositionAction::ERLN_RETRY);
    }

    /**
     * Attach a receipt without reopening a submission already confirmed by a full read.
     *
     * @param  array{id: string, status: string}  $receipt
     */
    public function trackSubmission(CompositionLink $operation, array $receipt): void
    {
        try {
            $this->storageTransaction(function () use ($operation, $receipt): void {
                $tracking = $operation->job()->lockForUpdate()->firstOrFail();
                if ($tracking->status === JobStatus::SUSPENDED->value) {
                    $tracking->update(['status' => JobStatus::PENDING->value, 'response_data' => $receipt]);
                }

                $operation->update([
                    'href' => CompositionLink::jobHref($receipt['id']),
                    'status' => $tracking->status,
                ]);
                $operation->setRelation('job', $tracking);
            });
        } catch (ClinicalStorageException $exception) {
            Log::error('Could not attach composition job', ['operationId' => $operation->id, 'jobId' => $receipt['id']]);

            throw new CompositionSubmissionException(__('clinical-storage.remote_import_pending'), previous: $exception);
        }
    }

    /**
     * A worker failure leaves the outcome unknown. Keep the receipt and submitter for recovery.
     */
    public function suspendSubmission(CompositionLink $operation, ?int $userId = null, ?int $legalEntityId = null): void
    {
        $this->storageTransaction(function () use ($operation, $userId, $legalEntityId): void {
            $job = $operation->job()->whereStatus(JobStatus::PENDING->value)->lockForUpdate()->first();
            if (!$job) {
                return;
            }

            // Older jobs kept the submitter only in the serialized batch, including non-author ERLN retries.
            $request = $job->request_data ?? [];
            $missingSubmitter = !array_key_exists('userId', $request) && !array_key_exists('legalEntityId', $request);
            if ($userId && $legalEntityId && $missingSubmitter) {
                $job->request_data = $request + compact('userId', 'legalEntityId');
            }

            $job->status = JobStatus::SUSPENDED->value;
            $job->save();
            $operation->update(['status' => $job->status]);
            EHealthSubmissionUpdated::dispatchFor($operation, $job);
        });
    }

    /**
     * @return Collection<int, CompositionLink> Suspended attempts with a receipt to poll.
     */
    public function suspendedSubmissions(Person|Preperson $patient, ?int $linkId): Collection
    {
        return CompositionLink::forPatient($patient)
            ->suspendedWithReceipt()
            ->when($linkId !== null, fn($query) => $query->whereKey($linkId))
            ->with('job')
            ->get();
    }

    /**
     * Only the request that claimed the suspended job should queue another poll.
     */
    public function resumeSubmission(CompositionLink $operation): bool
    {
        return $this->storageTransaction(function () use ($operation): bool {
            $claimed = $operation->job()
                ->whereStatus(JobStatus::SUSPENDED->value)
                ->update(['status' => JobStatus::PENDING->value]);

            if (!$claimed) {
                return false;
            }

            return $operation->update(['status' => JobStatus::PENDING->value]);
        });
    }

    /**
     * Only a full document can confirm a status change when we lost the job ID.
     * Creation has no known document ID, and ERLN retries leave the status unchanged.
     *
     * @param  array<int, CompositionData>  $documents  Validated details keyed by local composition ID.
     */
    public function reconcileStatusChanges(Person|Preperson $patient, array $documents): void
    {
        if (!$documents) {
            return;
        }

        $untracked = CompositionLink::forPatient($patient)
            ->pending()
            ->whereNull('href')
            ->whereIn('linkable_id', array_keys($documents))
            ->with(['job', 'composition'])
            ->whereHas('job', fn($job) => $job->whereIn('request_data->action', [
                CompositionAction::SIGN,
                CompositionAction::CANCEL,
            ]))
            ->get();

        $resolved = [];
        foreach ($untracked as $operation) {
            if ($this->matchesSubmissionResult($operation, $documents[$operation->linkableId], $patient)) {
                $resolved[$operation->ehealthJobId] = $operation;
            }
        }

        if (!$resolved) {
            return;
        }

        $this->storageTransaction(function () use ($resolved): void {
            // A receipt or manual recovery may have arrived since the document was read.
            $jobIds = EhealthJob::whereKey(array_keys($resolved))
                ->whereStatus(JobStatus::SUSPENDED->value)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            if ($jobIds->isEmpty()) {
                return;
            }

            EhealthJob::whereKey($jobIds)->update(['status' => JobStatus::COMPLETED->value]);
            CompositionLink::whereIn('ehealth_job_id', $jobIds)->update(['status' => JobStatus::COMPLETED->value]);
            foreach ($jobIds as $jobId) {
                $operation = $resolved[$jobId];
                EHealthSubmissionUpdated::dispatchFor($operation, $operation->job);
            }
        });
    }

    /**
     * Read back a missing receipt only for the original submitter, organization and subject.
     */
    public function findRecoverableSubmissionOrFail(Person|Preperson $patient, int $linkId, User $user, int $legalEntityId): CompositionLink
    {
        return CompositionLink::visibleForPatient($patient, $user)
            ->recoverableBy($user->id, $legalEntityId)
            ->with(['job', 'composition'])
            ->findOrFail($linkId);
    }

    /**
     * Preserve the remote document UUID while waiting for the document to become readable.
     *
     * @param  array{status: string, compositionUuid: ?string, errors: list<string>}  $result
     * @return bool False when the job is no longer pending.
     */
    public function saveSubmissionResult(CompositionLink $operation, array $result): bool
    {
        return (bool) $operation->job()
            ->whereStatus(JobStatus::PENDING->value)
            ->update(['response_data' => json_encode($result, JSON_THROW_ON_ERROR)]);
    }

    /**
     * Record a confirmed rejection without overwriting an earlier completion.
     *
     * @param  list<string>  $errors
     */
    public function failSubmission(CompositionLink $operation, array $errors): void
    {
        $this->storageTransaction(function () use ($operation, $errors): void {
            $job = $operation->job()->lockForUpdate()->firstOrFail();
            if (!in_array($job->status, [JobStatus::SUSPENDED->value, JobStatus::PENDING->value], true)) {
                return;
            }

            $job->update([
                'status' => JobStatus::FAILED->value,
                'response_data' => ['status' => CompositionJobStatus::FAILED->value, 'errors' => $errors],
            ]);
            $operation->setRelation('job', $job);
            $operation->update([
                'status' => JobStatus::FAILED->value,
                'error' => ['message' => implode(' ', $errors)],
            ]);
            EHealthSubmissionUpdated::dispatchFor($operation, $job);
        });
    }

    /**
     * Commit the verified document, registry snapshot and job outcome together.
     * Manual recovery can confirm the document without a remote job result.
     *
     * @param  array{status: string, compositionUuid?: ?string, errors?: list<string>}  $result
     * @param  list<IntegrationData>|null  $integrations  Null preserves previous results. An empty list clears them.
     * @return bool Whether this or another request completed the submission.
     */
    public function finishSubmission(
        CompositionLink $operation,
        Person|Preperson $patient,
        CompositionData $data,
        array $result,
        ?array $integrations = null,
    ): bool {
        return $this->storageTransaction(function () use ($operation, $patient, $data, $result, $integrations): bool {
            $job = $operation->job()->lockForUpdate()->firstOrFail();
            $manualRecovery = !$operation->remoteJobId;
            $expectedStatus = $manualRecovery ? JobStatus::SUSPENDED : JobStatus::PENDING;
            if ($job->status !== $expectedStatus->value) {
                return $job->status === JobStatus::COMPLETED->value;
            }

            // A receipt may have arrived while manual recovery was reading the document.
            if ($manualRecovery && CompositionLink::whereKey($operation->id)->whereNotNull('href')->exists()) {
                return false;
            }

            $this->assertRemoteDocument($patient, $data);
            $record = $this->lockForSync($data, $operation->composition);
            if ($integrations !== null && !$this->replaceIntegrations($record, $integrations, $operation)) {
                return false;
            }

            $this->syncLockedRecord($patient, $data, $record, $operation->composition);
            $operation->update(['status' => JobStatus::COMPLETED->value]);
            $job->update(['status' => JobStatus::COMPLETED->value, 'response_data' => $result]);
            EHealthSubmissionUpdated::dispatchFor($operation, $job);

            return true;
        });
    }

    /**
     * Compare the document with the identity and expected status captured at submission time.
     */
    public function matchesSubmissionResult(CompositionLink $operation, CompositionData $document, Person|Preperson $patient): bool
    {
        if ($operation->action === CompositionAction::CREATE) {
            $submittedFocus = $operation->submissionSnapshot['form']['sectionFocusUuid'] ?? null;
            $documentFocus = $document->sectionFocus?->value;
            if ($operation->compositionType === CompositionType::TEMP_DISABILITY) {
                $documentFocus ??= $patient->uuid;
            }

            if ($submittedFocus && $submittedFocus !== $documentFocus) {
                return false;
            }
        } elseif ($document->uuid !== $operation->composition->uuid) {
            return false;
        }

        return $document->status === $operation->action->expectedStatus()
            && $document->subject?->value === $patient->uuid
            && $document->author?->value === $operation->authorUuid
            && $document->encounter?->value === $operation->encounterUuid
            && $document->episodeOfCare?->value === $operation->episodeUuid
            && $document->typeCode === $operation->compositionType?->value;
    }

    /**
     * A matching encounter alone cannot identify a conclusion found through search.
     */
    public function matchesClinicalFields(SubmissionSnapshot $snapshot, CompositionData $document): bool
    {
        $period = $document->event[0]->period ?? [];
        if (empty($period['start'])) {
            return false;
        }

        $form = $snapshot->form;
        foreach (['informWithUuid', 'newbornSex', 'treatmentViolation', 'treatmentViolationDate'] as $field) {
            if (blank($form[$field] ?? null)) {
                $form[$field] = null;
            }
        }

        $expectedStart = $form['newbornBirthDate'] ?? $form['eventPeriodStart'] ?? null;
        $expectedEnd = $form['eventPeriodEnd'] ?? null;

        return $document->categoryCode === ($form['category'] ?? null)
            && $this->matchesSubmittedRelations($form, $document)
            && $document->informWithUuid === $form['informWithUuid']
            && $document->newbornSex === $form['newbornSex']
            && $this->formDate($document->newbornBirthDate) === ($form['newbornBirthDate'] ?? null)
            && $document->treatmentViolation === $form['treatmentViolation']
            && $this->formDate($document->treatmentViolationDate) === $form['treatmentViolationDate']
            && $this->periodDate($period['start']) === $expectedStart
            && $this->periodDate($period['end'] ?? null) === $expectedEnd
            && $this->matchesSubmittedFlags($form, $document);
    }

    protected function patientRecordQuery(Person|Preperson $patient, string $uuid): Builder
    {
        return $this->model->newQuery()
            ->forPatient($patient)
            ->withAllRelations()
            ->withExists('pendingSubmissions')
            ->whereUuid($uuid);
    }

    /**
     * Keep the patient and draft locked until the caller commits the save and any reservation.
     */
    protected function saveDraftLocked(
        CompositionData $data,
        Person|Preperson $patient,
        ?Composition $composition,
        ?int $revision,
    ): Composition {
        if ($data->status !== CompositionStatus::DRAFT || $data->uuid !== null) {
            throw new InvalidArgumentException('Only local drafts can be saved.');
        }

        // Concurrent creations have no shared draft yet. Lock the patient first.
        $patient = $this->lockPatientForWrite($patient);
        if ($data->subject?->value !== $patient->uuid) {
            throw new InvalidArgumentException('Unexpected composition subject.');
        }

        $type = CompositionType::from($data->typeCode);
        if ($composition) {
            $composition = $this->lockDraft($composition, $patient, $revision);
            if ($composition->type !== $type || $composition->authorUuid !== $data->author?->value) {
                throw new CompositionGuardException(__('compositions.errors.encounter_not_selectable'));
            }
        }

        $this->assertNoConflictingCreation($patient, $type, $data);

        $composition ??= new Composition();
        $composition->draftRevision = ($composition->draftRevision ?? 0) + 1;
        $this->assignOwner($composition, $patient);

        return $this->save($data, $composition)->refresh();
    }

    /**
     * A supplied target carries the status observed before polling. A stale result
     * cannot undo another action, even if the document still has the same UUID.
     */
    protected function syncLockedRecord(
        Person|Preperson $patient,
        CompositionData $data,
        Composition $composition,
        ?Composition $target = null,
    ): Composition {
        $this->assignOwner($composition, $patient);
        if ($composition->uuid && $composition->uuid !== $data->uuid) {
            throw new InvalidArgumentException('Unexpected composition identifier.');
        }

        if ($composition->exists && !$composition->status->canSyncTo($data->status)) {
            if ($target) {
                throw new CompositionGuardException(__('compositions.errors.status_changed'));
            }

            // Skip the whole stale summary, but let the registry refresh the other records on this page.
            return $composition;
        }

        if ($target && $composition->status !== $target->status && $composition->status !== $data->status) {
            throw new CompositionGuardException(__('compositions.errors.status_changed'));
        }

        if ($composition->exists && !$composition->uuid) {
            // An appends hint on the draft is not evidence that eHealth linked the cases.
            if (!isset($data->provided['relatesTo']) && $composition->relatedIdentifiers->contains('pivot.code', 'appends')) {
                $this->syncRelations($composition, []);
            }
            $this->mergeSynchronizedRecord($composition, $patient, $data);
        }

        return $this->save($data, $composition);
    }

    /**
     * Compare the same registry operation under the composition lock. A late response
     * must not replace a newer snapshot, even if another component advanced.
     *
     * @param  list<IntegrationData>  $integrations
     */
    protected function replaceIntegrations(Composition $composition, array $integrations, ?CompositionLink $operation = null): bool
    {
        $composition->load('integrations');
        foreach ($integrations as $data) {
            $stored = $composition->integrations
                ->where('component', $data->component)
                ->firstWhere('type', $data->type);

            if ($stored && !$this->canReplaceIntegration($stored, $data, $operation)) {
                return false;
            }
        }

        $composition->integrations()->delete();
        foreach ($integrations as $data) {
            $composition->integrations()->save(objectMapper()->map($data, CompositionIntegration::class));
        }
        $composition->unsetRelation('integrations');

        return true;
    }

    /**
     * Persist the verified draft or remote document and its FHIR relationships together.
     * Search results can omit fields that a previous detail read populated.
     */
    protected function save(CompositionData $data, Composition $composition): Composition
    {
        $composition->fill($this->providedAttributes($data));
        $composition->syncedAt = $data->uuid ? now() : null;

        $this->syncCompositionConcepts($composition, $data);
        $this->syncCompositionIdentifiers($composition, $data);
        $composition->saveOrFail();
        $this->deleteDetachedFields($composition->getPrevious());

        if (isset($data->provided['relatesTo'])) {
            $this->syncRelations($composition, $data->relatesTo);
        }
        if (isset($data->provided['event'])) {
            $this->syncEvents($composition, $data->event);
        }

        return $composition;
    }

    /**
     * Map into a separate model so omitted fields cannot clear the locked record.
     *
     * @return array<string, mixed> Explicit nulls are kept to clear stored values.
     */
    protected function providedAttributes(CompositionData $data): array
    {
        $attributes = objectMapper()->map($data, Composition::class)->getAttributes();
        foreach (['title', 'date'] as $field) {
            if (!isset($data->provided[$field])) {
                unset($attributes[$field]);
            }
        }
        if (!isset($data->provided['extension'])) {
            foreach (CompositionExtension::cases() as $extension) {
                unset($attributes[$extension->column()]);
            }
        }

        return $attributes;
    }

    /**
     * A sparse page needs only the read context and the fields it can update.
     *
     * @param  Collection<int, CompositionData>  $items
     * @return list<string>
     */
    protected function pageRelations(Collection $items): array
    {
        $relations = [];
        $fieldRelations = [
            'type' => ['typeConcept.coding'],
            'category' => ['categoryConcept.coding'],
            'relatesTo' => ['relatedIdentifiers.type.coding'],
            'event' => ['events.code.coding', 'events.period'],
        ];

        foreach ($fieldRelations as $field => $paths) {
            if ($items->contains(fn(CompositionData $data) => isset($data->provided[$field]))) {
                array_push($relations, ...$paths);
            }
        }

        foreach (CompositionData::IDENTIFIER_PATHS as $relation => $field) {
            if (!$items->contains(fn(CompositionData $data) => $data->$relation !== null)) {
                continue;
            }

            $updatesType = $items->contains(fn(CompositionData $data) => isset($data->provided["$field.type.coding"])
                || isset($data->provided["$field.type.text"]));
            $relations[] = $updatesType ? "$relation.type.coding" : $relation;
        }

        return $relations;
    }

    /**
     * Compare event codes and UTC calendar dates in the order shown for review.
     *
     * @return list<array{list<array{string, string}>, ?string, ?string}>
     */
    protected function reviewEvents(Composition|CompositionData $document): array
    {
        $stored = $document instanceof Composition;
        $events = $stored ? $document->events : $document->event;
        $reviewEvents = [];

        foreach ($events as $position => $event) {
            $codes = [];
            foreach ($event->code?->coding ?? [] as $coding) {
                $codes[] = [$coding->system, $coding->code];
            }

            // Older eHealth responses omit the code on the first validity period.
            if ($position === 0 && !$codes) {
                $codes[] = array_values(ValidityPeriod::CODE);
            }

            $period = $stored ? $event->period?->getRawOriginal() : $event->period;
            $reviewEvents[] = [
                $codes,
                $this->periodDate($period['start'] ?? null),
                $this->periodDate($period['end'] ?? null),
            ];
        }

        return $reviewEvents;
    }

    /**
     * Link order and identifier metadata can differ between local storage and eHealth.
     *
     * @return list<array{string, string}> Relationship code and target UUID.
     */
    protected function relationKeys(Composition|CompositionData $document): array
    {
        $keys = [];
        if ($document instanceof Composition) {
            foreach ($document->relatedIdentifiers as $target) {
                $keys[] = [$target->pivot->code, $target->value];
            }
        } else {
            foreach ($document->relatesTo as $link) {
                $keys[] = [$link->code, $link->targetIdentifier->value];
            }
        }

        sort($keys);

        return $keys;
    }

    /**
     * Even for a single UUID, include documents that reference it. A signed successor on either
     * card rules out clarification, including when the reference is not the first link.
     *
     * @return Collection<int, Composition>
     */
    protected function clarifiableCases(Person|Preperson $patient, ?string $uuid = null): Collection
    {
        if ($patient instanceof Preperson) {
            return collect();
        }
        $query = Composition::forPatientWithSignedMerges($patient)
            ->whereStatus(CompositionStatus::FINAL->value)
            ->forType(CompositionType::TEMP_DISABILITY->value)
            ->forCategory(CompositionCategory::SICKNESS->value);
        if ($uuid !== null) {
            $query->where(fn(Builder $case) => $case->whereUuid($uuid)->orWhere->referencing($uuid));
        }

        $documents = $query->withDisabilityCaseRelations()
            ->with('preperson')
            ->latest('date')
            ->get();

        $superseded = $documents
            ->flatMap(fn(Composition $record) => $record->relatedIdentifiers->pluck('value'))
            ->flip();

        return $documents->filter(function (Composition $record) use ($uuid, $superseded): bool {
            return ($uuid === null || $record->uuid === $uuid)
                && $record->preperson
                && $record->subjectUuid === $record->preperson->uuid
                && $record->hasReadContext
                && $record->eventPeriodStartDate
                && $record->eventPeriodEndDate
                && !$superseded->has($record->uuid);
        })->values();
    }

    /**
     * A remote UUID cannot transfer an existing document between patients.
     */
    protected function assignOwner(Composition $composition, Person|Preperson $patient): void
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);
        if ($composition->exists && (int) $composition->getAttribute($ownerColumn) !== (int) $ownerId) {
            throw new InvalidArgumentException('A Composition cannot be reassigned to another patient.');
        }
        $otherOwnerColumn = $ownerColumn === 'person_id' ? 'preperson_id' : 'person_id';
        $composition->fill([
            $ownerColumn => $ownerId,
            $otherOwnerColumn => null,
        ]);
    }

    /**
     * Search results can supply text and codings independently. Preserve omitted values
     * without copying stored text back into the caller's DTO.
     */
    protected function syncCompositionConcepts(Composition $composition, CompositionData $data): void
    {
        foreach (['type', 'category'] as $field) {
            $relation = $field . 'Concept';
            $concept = $data->$field;
            if ($concept === null) {
                if (isset($data->provided[$field])) {
                    $composition->$relation()->dissociate();
                }

                continue;
            }

            $stored = $this->syncConceptFields(
                $composition->$relation,
                $concept,
                isset($data->provided["$field.coding"]),
                isset($data->provided["$field.text"]),
            );
            $composition->$relation()->associate($stored);
        }
    }

    /**
     * A partial concept can change its label without replacing its codes, or vice versa.
     */
    protected function syncConceptFields(
        ?CodeableConcept $existing,
        CodeableConceptData $incoming,
        bool $codingProvided,
        bool $textProvided,
    ): CodeableConcept {
        if (!$existing) {
            return Repository::codeableConcept()->store($incoming);
        }
        if (!$codingProvided) {
            return $textProvided ? Repository::codeableConcept()->update($existing, ['text' => $incoming->text]) : $existing;
        }
        if (!$textProvided) {
            $incoming = clone $incoming;
            $incoming->text = $existing->text;
        }

        return Repository::codeableConcept()->update($existing, $incoming, $existing->getRelations()['coding'] ?? null);
    }

    /**
     * A UUID-only reference cannot replace a more specific stored type for the same UUID.
     */
    protected function syncCompositionIdentifiers(Composition $composition, CompositionData $data): void
    {
        $identifiers = Repository::identifier();
        foreach (CompositionData::IDENTIFIER_PATHS as $relation => $field) {
            $identifier = $data->$relation;
            if (!$identifier) {
                if (isset($data->provided[$field])) {
                    $composition->$relation()->dissociate();
                }

                continue;
            }

            $existing = $composition->$relation;
            if (!$existing) {
                $composition->$relation()->associate($identifiers->store($identifier));
            } else {
                $this->updateCompositionIdentifier(
                    $existing,
                    $identifier,
                    isset($data->provided["$field.type.coding"]),
                    isset($data->provided["$field.type.text"]),
                );
            }
        }
    }

    /**
     * Carry type metadata forward only for the same resource. A text-only result has
     * a fallback coding for new identifiers, not a replacement for a known coding.
     */
    protected function updateCompositionIdentifier(
        Identifier $existing,
        IdentifierData $incoming,
        bool $codingProvided,
        bool $textProvided,
    ): void {
        if ($existing->value !== $incoming->value) {
            Repository::identifier()->update($existing, $incoming);

            return;
        }
        if (!$codingProvided && !$textProvided) {
            return;
        }

        $type = $existing->type->first();
        if (!$type) {
            Repository::identifier()->update($existing, $incoming);

            return;
        }

        $this->syncConceptFields($type, $incoming->type, $codingProvided, $textProvided);
    }

    /**
     * Match by target rather than position. A reordered search result may omit the identifier types.
     *
     * @param  list<RelationData>  $links
     */
    protected function syncRelations(Composition $composition, array $links): void
    {
        $identifiers = Repository::identifier();
        $composition->loadMissing('relatedIdentifiers.type.coding');
        $remaining = $composition->relatedIdentifiers->keyBy('id');
        $attach = [];
        $moved = [];

        foreach ($links as $position => $link) {
            $target = $link->targetIdentifier;
            $matches = $remaining->whereStrict('value', $target->value);
            $stored = $matches->firstWhere('pivot.code', $link->code) ?? $matches->first();

            if ($stored) {
                $remaining->forget($stored->id);
                $this->updateCompositionIdentifier(
                    $stored,
                    $target,
                    isset($link->provided['targetIdentifier.type.coding']),
                    isset($link->provided['targetIdentifier.type.text']),
                );
                if ($stored->pivot->position === $position && $stored->pivot->code === $link->code) {
                    continue;
                }
                $moved[] = $stored->id;
            } else {
                $stored = $identifiers->store($target);
            }
            $attach[$stored->id] = ['code' => $link->code, 'position' => $position];
        }

        if (!$attach && $remaining->isEmpty()) {
            return;
        }

        // Release moved positions before a swap can violate the unique position constraint.
        $relation = $composition->relatedIdentifiers();
        $removed = $remaining->modelKeys();
        $relation->detach([...$moved, ...$removed]);
        $relation->attach($attach);
        $composition->unsetRelation('relatedIdentifiers');
        $this->deleteDetachedIdentifiers($removed);
    }

    /**
     * Reuse events by position and remove their owned concepts when a code or event disappears.
     *
     * @param  list<EventData>  $events
     */
    protected function syncEvents(Composition $composition, array $events): void
    {
        $periods = Repository::period();
        $composition->loadMissing(['events.code.coding', 'events.period']);
        $remaining = $composition->events->keyBy('position');
        $composition->unsetRelation('events');

        foreach ($events as $position => $item) {
            $event = $remaining->pull($position) ?? $composition->events()->make();
            $event->position = $position;
            $this->saveEventWithCode($event, $item);

            if (!isset($item->provided['period'])) {
                continue;
            }

            $period = $item->period;
            if ($period !== null && $event->period) {
                // Array union fills missing boundaries but keeps an explicit null end.
                $period += $periods->toResource($event->period);
            }
            $periods->sync($event, $period);
        }

        foreach ($remaining as $event) {
            $event->period()->delete();
            $event->delete();
            if ($event->code) {
                Repository::codeableConcept()->delete($event->code);
            }
        }
    }

    /**
     * An omitted code leaves the existing concept in place. An explicit null clears it.
     * Save the event first so it releases the foreign key before the concept is deleted.
     */
    protected function saveEventWithCode(CompositionEvent $event, EventData $item): void
    {
        $removedCode = null;
        if (isset($item->provided['code'])) {
            if ($item->code === null) {
                $removedCode = $event->code;
                $event->codeId = null;
            } else {
                $concept = $this->syncConceptFields(
                    $event->code,
                    $item->code,
                    isset($item->provided['code.coding']),
                    isset($item->provided['code.text']),
                );
                $event->codeId = $concept->id;
            }
        }

        $event->save();
        if ($removedCode) {
            Repository::codeableConcept()->delete($removedCode);
        }
    }

    /**
     * A search by focus can return a document whose clinical subject is another patient.
     */
    private function assertRemoteDocument(Person|Preperson $patient, CompositionData $data): void
    {
        if ($data->subject?->value !== $patient->uuid) {
            throw new InvalidArgumentException('Unexpected composition subject.');
        }
        if ($data->status === CompositionStatus::DRAFT || !$data->uuid) {
            throw new InvalidArgumentException('Synchronization requires a remote composition.');
        }
    }

    /**
     * A creation result belongs to the original draft even though it has no remote UUID yet.
     */
    private function lockForSync(CompositionData $data, ?Composition $target): Composition
    {
        $query = $this->model->newQuery()
            ->with(['typeConcept.coding', 'categoryConcept.coding'])
            ->lockForUpdate();

        return $target ? $query->findOrFail($target->id) : $query->firstOrNew(['uuid' => $data->uuid]);
    }

    /**
     * A tracked ERLN retry can confirm success without a timestamp only over its original error.
     */
    private function canReplaceIntegration(CompositionIntegration $stored, IntegrationData $incoming, ?CompositionLink $operation): bool
    {
        if (!$stored->ehealthUpdatedAt) {
            return true;
        }
        if ($incoming->ehealthUpdatedAt) {
            return CarbonImmutable::parse($incoming->ehealthUpdatedAt, 'UTC')->gte($stored->ehealthUpdatedAt);
        }

        return $operation?->remoteJobId
            && $operation->action === CompositionAction::ERLN_RETRY
            && $incoming->component === 'ERLN'
            && $incoming->type === 'CREATE_ERLN_RECORD'
            && in_array($incoming->integrationStatus, ['DONE', 'SUCCESS'], true)
            && $stored->integrationStatus === 'ERROR'
            && $stored->ehealthUpdatedAt->lte($operation->createdAt);
    }

    /**
     * A lock serializes writes, but another editor may have saved since this form was opened.
     */
    private function lockDraft(Composition $original, Person|Preperson $patient, ?int $revision): Composition
    {
        $draft = Composition::forPatient($patient)->lockForUpdate()->findOrFail($original->id);
        if ($draft->draftRevision !== $revision || !$draft->isEditable || !$draft->belongsToCard($patient)
            || !$draft->encounterUuid || !$draft->sectionFocusUuid || !$this->sameDraftOwnership($draft, $original)) {
            throw new CompositionGuardException(__('compositions.errors.draft_changed'));
        }

        return $draft;
    }

    /**
     * A rejected draft also belongs to the submitter recorded on its last attempt.
     */
    private function sameDraftOwnership(Composition $draft, Composition $original): bool
    {
        $current = $draft->latestSubmission;
        $previous = $original->latestSubmission;

        return $draft->type === $original->type
            && $draft->authorUuid === $original->authorUuid
            && $draft->custodian?->value === $original->custodian?->value
            && $draft->sectionFocusUuid === $original->sectionFocusUuid
            && $current?->id === $previous?->id
            && $current?->job?->request_data === $previous?->job?->request_data;
    }

    /**
     * Check under the patient lock. Birth conclusions compete across all encounters,
     * while a pending disability request blocks only its own encounter.
     */
    private function assertNoConflictingCreation(Person|Preperson $patient, CompositionType $type, CompositionData $data): void
    {
        $pending = CompositionLink::forPatient($patient)->pendingCreations($type);
        if ($type !== CompositionType::NEWBORN) {
            $pending->whereRelation('job', 'request_data->context->encounter', $data->encounter->value);
        }

        $existing = $pending->with('job')->first();
        if ($existing) {
            throw new CompositionGuardException($existing->pendingMessage);
        }

        if ($type === CompositionType::NEWBORN && $this->hasActiveBirthConclusion($patient->uuid)) {
            throw new CompositionGuardException(__('compositions.errors.newborn_duplicate'));
        }
    }

    /**
     * Serialize competing submissions even when they have different local draft IDs.
     */
    private function lockPatientForWrite(Person|Preperson $patient): Person|Preperson
    {
        $patient = $patient->newQueryWithoutRelationships()
            ->lockForUpdate()
            ->findOrFail($patient->id);

        if ($patient instanceof Preperson && !$patient->isActive) {
            throw new CompositionGuardException(__('preperson.policy.create_medical_events'));
        }

        return $patient;
    }

    /**
     * Hold the document lock until the reservation is visible to other requests.
     */
    private function beginOperation(
        Composition $record,
        Person|Preperson $patient,
        User $user,
        int $legalEntityId,
        CompositionAction $action,
        ?SubmissionSnapshot $snapshot = null,
    ): CompositionLink {
        return $this->storageTransaction(function () use ($record, $patient, $user, $legalEntityId, $action, $snapshot): CompositionLink {
            // SIGN must see a CREATE reservation even if a registry import created a second local record.
            if ($patient instanceof Preperson || $action === CompositionAction::SIGN) {
                $patient = $this->lockPatientForWrite($patient);
            }

            $current = $this->lockForSubmission($record, $patient, $action);
            if ($action !== CompositionAction::ERLN_RETRY) {
                $this->assertSubmissionAuthor($user, $legalEntityId, $current->authorUuid);
            }

            if ($action === CompositionAction::CANCEL && $this->hasSignedSuccessor($current)) {
                throw new CompositionGuardException(__('compositions.errors.cancel_successor'));
            }

            return $this->startSubmission($current, $user->id, $legalEntityId, $action, $snapshot);
        });
    }

    /**
     * The tracked submitter and entity must match the author, except on an ERLN retry.
     */
    private function assertSubmissionAuthor(User $user, int $legalEntityId, ?string $authorUuid): void
    {
        if (!$authorUuid || !$user->party?->employees()->whereLegalEntityId($legalEntityId)->whereUuid($authorUuid)->exists()) {
            throw new CompositionGuardException(__('compositions.errors.encounter_not_selectable'));
        }
    }

    /**
     * Recheck eligibility and identity under lock because the reviewed document may have changed.
     */
    private function lockForSubmission(Composition $record, Person|Preperson $patient, CompositionAction $action): Composition
    {
        $current = Composition::forPatient($patient)->lockForUpdate()->findOrFail($record->id);
        if (!$current->uuid
            || $current->uuid !== $record->uuid
            || $current->status !== $record->status
            || $current->type !== $record->type
            || $current->subjectUuid !== $patient->uuid
            || $current->authorUuid !== $record->authorUuid
            || $current->encounterUuid !== $record->encounterUuid
            || $current->episodeOfCareUuid !== $record->episodeOfCareUuid) {
            throw new CompositionGuardException(__('compositions.errors.status_changed'));
        }

        // Read after locking so a request that waited sees the other tab's reservation.
        $current->loadExists('pendingSubmissions');
        if ($current->hasPendingSubmission) {
            $pending = $current->pendingSubmissions()->with('job')->first();

            throw new CompositionGuardException($pending?->pendingMessage ?? __('compositions.async.pending'));
        }

        $eligible = match ($action) {
            CompositionAction::SIGN => $current->isSignable,
            CompositionAction::CANCEL => $current->isCancellable && $current->withinCancellationWindow(),
            CompositionAction::ERLN_RETRY => $current->isCancellable && $current->supportsErln() && $current->hasRetryableErlnError(),
            CompositionAction::CREATE => false,
        };
        if (!$eligible) {
            throw new CompositionGuardException(__('compositions.errors.status_changed'));
        }

        if ($action === CompositionAction::SIGN) {
            $this->assertReviewIsCurrent($current, $record, $patient);
        }

        return $current;
    }

    /**
     * A registry refresh can change the reviewed values before SIGN acquires the lock.
     */
    private function assertReviewIsCurrent(Composition $current, Composition $reviewed, Person|Preperson $patient): void
    {
        if ($this->hasPendingCreation($current, $patient)) {
            throw new CompositionGuardException(__('compositions.async.pending'));
        }

        $current->loadMissing(['events.code.coding', 'events.period']);
        if ($current->reviewFocusUuid !== $reviewed->reviewFocusUuid
            || $this->reviewFingerprint($current) !== $this->reviewFingerprint($reviewed)) {
            throw new CompositionGuardException(__('compositions.errors.review_changed'));
        }
    }

    /**
     * Keep the attempt suspended until eHealth returns a job ID that the worker can poll.
     */
    private function startSubmission(
        Composition $record,
        int $userId,
        int $legalEntityId,
        CompositionAction $action,
        ?SubmissionSnapshot $snapshot,
    ): CompositionLink {
        return RemoteEHealthLinksProcessing::startSubmission($record, [
            'action' => $action->value,
            'wizard' => $snapshot?->toArray() ?? [],
            'userId' => $userId,
            'legalEntityId' => $legalEntityId,
            // Sync may refresh the document while the job is running. Verify against what was submitted.
            'context' => [
                'type' => $record->type->value,
                'author' => $record->authorUuid,
                'encounter' => $record->encounterUuid,
                'episode' => $record->episodeOfCareUuid,
            ],
        ], JobStatus::SUSPENDED);
    }

    /**
     * Only replacements are submitted explicitly. eHealth can add automatic links unless renewal was forced.
     */
    private function matchesSubmittedRelations(array $form, CompositionData $document): bool
    {
        $replacements = [];
        foreach ($this->relationKeys($document) as [$code, $target]) {
            if ($code === 'replaces') {
                $replacements[] = $target;
            } elseif (!in_array($code, ['appends', 'transforms', 'amends'], true) || ($form['isForceRenew'] ?? false)) {
                return false;
            }
        }

        return ($form['relatesToCode'] ?? null) === 'replaces'
            ? $replacements === [$form['relatesToTargetUuid']]
            : !$replacements;
    }

    /**
     * eHealth can omit unchecked flags. The local snapshot keeps them as false.
     */
    private function matchesSubmittedFlags(array $form, CompositionData $document): bool
    {
        return (bool) $document->isAccident === (bool) ($form['isAccident'] ?? false)
            && (bool) $document->isIntoxicated === (bool) ($form['isIntoxicated'] ?? false)
            && (bool) $document->isForeignTreatment === (bool) ($form['isForeignTreatment'] ?? false)
            && (bool) $document->isForceRenew === (bool) ($form['isForceRenew'] ?? false);
    }

    /**
     * The wizard stores birth and violation dates in the application's calendar format.
     */
    private function formDate(?string $date): ?string
    {
        return $date ? CarbonImmutable::parse($date)->format(config('app.date_format')) : null;
    }

    /**
     * Compare the UTC calendar day even when a remote period boundary includes an offset.
     */
    private function periodDate(?string $boundary): ?string
    {
        return $boundary ? CarbonImmutable::parse($boundary, 'UTC')->utc()->format(config('app.date_format')) : null;
    }

    /**
     * A patient sync can import the confirmed UUID before the creation worker receives it.
     */
    private function mergeSynchronizedRecord(Composition $draft, Person|Preperson $patient, CompositionData $data): void
    {
        $imported = Composition::forPatient($patient)->whereUuid($data->uuid)->lockForUpdate()->first();
        if (!$imported) {
            return;
        }

        $this->assertImportMatchesDraft($imported, $draft, $data);

        $imported->integrations()->update(['composition_id' => $draft->id]);
        if ($imported->events()->exists()) {
            $this->syncEvents($draft, []);
            $imported->events()->update(['composition_id' => $draft->id]);
        }

        $relations = $imported->relatedIdentifiers()->newPivotQuery();
        if ($relations->exists()) {
            $this->syncRelations($draft, []);
            $relations->update(['composition_id' => $draft->id]);
        }

        // Keep the draft's identity and revision. A false clinical flag is still a supplied value.
        $attributes = Arr::only($imported->getAttributes(), $draft->getFillable());
        $draft->fill(array_filter($attributes, static fn($value) => $value !== null));
        $draft->unsetRelations();
        $imported->delete();

        // Release the draft's old keys before applying any further clears from the full document.
        $draft->saveOrFail();
        $this->deleteDetachedFields($draft->getPrevious());
    }

    /**
     * Only merge an untouched preliminary import. A search summary may omit references,
     * but any reference it includes must agree with the creation result or the draft.
     */
    private function assertImportMatchesDraft(Composition $imported, Composition $draft, CompositionData $data): void
    {
        if ($imported->status !== CompositionStatus::PRELIMINARY
            || $imported->ehealthLinks()->exists()
            || ($imported->type && $imported->type->value !== $data->typeCode)) {
            throw new CompositionGuardException(__('compositions.errors.status_changed'));
        }

        foreach (['subject', 'author', 'encounter', 'episodeOfCare', 'sectionFocus'] as $relation) {
            $expected = $data->$relation?->value ?? $draft->$relation?->value;
            if ($expected && $imported->$relation && $imported->$relation->value !== $expected) {
                throw new CompositionGuardException(__('compositions.errors.status_changed'));
            }
        }
    }

    /**
     * The parent owns these rows and points to them. Only delete them after it releases its foreign keys.
     *
     * @param  array<string, mixed>  $previous  Changed columns before a save, or all columns after deletion.
     */
    private function deleteDetachedFields(array $previous): void
    {
        $ids = [];
        foreach (array_keys(CompositionData::IDENTIFIER_PATHS) as $relation) {
            if ($id = $previous[Str::snake($relation) . '_id'] ?? null) {
                $ids[] = $id;
            }
        }
        $this->deleteDetachedIdentifiers($ids);

        $conceptIds = array_filter([$previous['type_id'] ?? null, $previous['category_id'] ?? null]);
        foreach (CodeableConcept::findMany($conceptIds) as $concept) {
            Repository::codeableConcept()->delete($concept);
        }
    }

    /**
     * @param  list<int>  $ids  Identifiers no longer referenced by the document or its links.
     */
    private function deleteDetachedIdentifiers(array $ids): void
    {
        $concepts = Repository::codeableConcept();
        foreach (Identifier::with('type')->findMany($ids) as $identifier) {
            $identifier->delete();
            foreach ($identifier->type as $type) {
                $concepts->delete($type);
            }
        }
    }
}
