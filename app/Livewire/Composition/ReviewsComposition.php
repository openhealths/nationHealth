<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Classes\eHealth\EHealth;
use App\Dto\Composition\Model as CompositionData;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Jobs\ProcessComposition;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

trait ReviewsComposition
{
    #[Locked]
    public ?array $selectedEncounter = null;
    #[Locked]
    public array $authMethods = [];
    #[Locked]
    public ?int $compositionLinkId = null;
    #[Locked]
    public string $asyncJobStatus = '';
    #[Locked]
    public array $asyncJobErrors = [];
    #[Locked]
    public ?string $compositionUuid = null;
    #[Locked]
    public ?string $reviewFingerprint = null;
    public bool $showPrintModal = false;
    public ?string $printFormHtml = null;

    #[Computed]
    public function canIssue(): bool
    {
        $type = $this->conclusionType();
        $patient = $this->storagePatient();

        return ($type !== CompositionType::NEWBORN || filled($this->form->sectionFocusUuid))
            && Auth::user()->can('createForType', [Composition::class, $type, $patient]);
    }

    /**
     * Signing keeps the document UUID while the job is pending. Wait for its result before review.
     */
    #[Computed]
    public function isReviewable(): bool
    {
        return filled($this->compositionUuid) && $this->asyncJobStatus !== CompositionJobStatus::PENDING->value
            && $this->submittedRecord->isReviewable;
    }

    /**
     * Check whether the user can reopen the current local draft for correction.
     */
    #[Computed]
    public function canEdit(): bool
    {
        return Auth::user()->can('update', [$this->record(), $this->patient()]);
    }

    /**
     * Resolve the submitted document for the clinical subject and check read access.
     * A birth conclusion must also match the mother selected in this wizard.
     */
    #[Computed]
    public function submittedRecord(): Composition
    {
        $record = Repository::composition()->findForReviewOrFail(
            $this->storagePatient(),
            $this->compositionId,
            $this->compositionUuid,
            $this->conclusionType(),
            $this->form->subjectUuid,
            $this->form->sectionFocusUuid,
        );
        $this->authorize('view', [$record, $this->patient()]);

        return $record;
    }

    #[Computed]
    public function relatedDocuments(): Collection
    {
        $source = $this->compositionUuid ? $this->submittedRecord : $this->record();
        $user = Auth::user();
        if ($user->cannot('viewRelated', $source)) {
            return collect();
        }

        return Repository::composition()->relatedDocuments($source)->filter(fn(Composition $target) => $user->can('viewRelated', $target));
    }

    /**
     * Show recovery for a stopped attempt. The action rechecks the current job before resuming it.
     */
    #[Computed]
    public function canRecover(): bool
    {
        return $this->compositionLinkId && $this->asyncJobErrors && $this->asyncJobStatus === CompositionJobStatus::PENDING->value
            && Auth::user()->can('recoverSubmission', Composition::class);
    }

    /** Resume only this job, or read the document when eHealth returned no receipt. */
    public function recoverSubmission(): void
    {
        if (!$this->compositionLinkId || $this->asyncJobStatus !== CompositionJobStatus::PENDING->value) {
            return;
        }
        if (Auth::user()->cannot('recoverSubmission', Composition::class)) {
            Session::flash('error', __('compositions.errors.recovery_not_allowed'));

            return;
        }

        $operation = $this->reviewSubmission();
        $patient = $this->storagePatient();
        if ($this->personId && $patient instanceof Preperson) {
            $this->authorize('view', $patient);
        }
        try {
            if ($this->asyncJobErrors && $operation->isSuspended) {
                if ($operation->remoteJobId) {
                    ProcessComposition::resumePolling($patient, $operation->id);
                } elseif (!ProcessComposition::recover($patient, $operation->id, EHealth::composition())) {
                    Session::flash('info', __('compositions.async.result_unavailable'));
                }
            }
            $this->refreshSubmissionStatus();
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to recover medical conclusion submission');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        } catch (ClinicalStorageException|CompositionGuardException|CompositionSubmissionException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    /**
     * Request the eHealth printout for the reviewed document using its type-specific template.
     */
    public function loadPrintForm(): void
    {
        $record = $this->reviewRecord();
        if (!$record?->isPrintable) {
            $this->closePrintModal();

            return;
        }

        try {
            $this->printFormHtml = EHealth::composition()->getPrintForm(
                ...$record->readContext(),
                templateId: $record->type?->printTemplateId(),
            )->body();
            $this->showPrintModal = true;
        } catch (EHealthConnectionException|EHealthException) {
            Session::flash('error', __('compositions.errors.print_form_failed'));
        }
    }

    /**
     * Clear the printout on close so the next preview cannot show stale content.
     */
    public function closePrintModal(): void
    {
        $this->reset('printFormHtml', 'showPrintModal');
    }

    /**
     * Read the worker's latest local result when the status component reports an update.
     * A completed creation and a completed signature have different confirmation messages.
     */
    #[On('composition-submission-updated')]
    public function refreshSubmissionStatus(): void
    {
        if ($this->compositionLinkId && $this->asyncJobStatus === CompositionJobStatus::PENDING->value) {
            $operation = $this->reviewSubmission();
            $this->showResult($operation);
            $this->rememberReview();
            if ($operation->resultStatus === CompositionJobStatus::DONE->value && $operation->composition) {
                $type = strtolower($this->conclusionType()->value);
                $key = $operation->action === CompositionAction::CREATE ? "compositions.create_$type.created"
                    : ($operation->composition->title ? "compositions.create_$type.signed" : 'compositions.messages.signed_without_number');
                Session::flash('success', __($key, [
                    'number' => $operation->composition->title, 'type' => $this->conclusionType()->label(),
                    'identifier' => $operation->composition->uuid,
                ]));
            }
        }
    }

    /** Restore an immutable attempt or a document already imported from eHealth. */
    protected function loadReview(Composition $record, ?CompositionLink $operation = null): void
    {
        $this->compositionId = $record->id;
        $newborn = $this->conclusionType() === CompositionType::NEWBORN;
        if ($operation) {
            $this->showResult($operation);
            $snapshot = $operation->submissionSnapshot;
            $this->form->fill($snapshot['form']);
            $this->authMethods = isset($snapshot['authMethod']) ? [$snapshot['authMethod']] : [];
            $encounter = $snapshot['encounter'];
        } else {
            $this->compositionUuid = $record->uuid;
            $this->form->subjectUuid = $record->subjectUuid;
            $this->form->sectionFocusUuid = $record->reviewFocusUuid ?? '';
            $this->form->encounterUuid = $record->encounterUuid;
            $encounter = [
                'uuid' => $record->encounterUuid, 'episodeUuid' => $record->episodeOfCareUuid,
                'subjectUuid' => $record->subjectUuid, 'authorUuid' => $record->authorUuid,
            ];
        }

        $this->getDictionary();
        $this->selectedEncounter = $this->reviewEncounter($encounter);
        $focus = $this->form->sectionFocusUuid;
        $name = $this->personId && $focus === $this->patient()->uuid ? $this->patientFullName : '';
        if (!$name && Str::isUuid($focus) && $focus !== $this->form->subjectUuid && Auth::user()->can('viewAny', Person::class)) {
            $name = Person::with('names')->whereUuid($focus)->first()?->fullName ?? '';
        }
        if ($newborn) {
            $this->motherFullName = $name;
            $baby = $this->storagePatient();
            if ($this->prepersonId || Auth::user()->can('view', $baby)) {
                $this->newbornFullName = $baby->fullName;
            }
        } else {
            $this->form->isUnidentified = $record->prepersonId !== null;
            $this->form->category = $snapshot['form']['category'] ?? $record->category?->value ?? $this->form->category;
            $this->caregiverFullName = $name;
        }
        $this->rememberReview();
    }

    /**
     * Another tab may have already imported the changed document. Compare both copies
     * with the version the clinician reviewed before allowing a signature.
     */
    protected function refreshChangedReview(Composition $record, CompositionData $data, Person|Preperson $patient): bool
    {
        if ($this->reviewFingerprint === Repository::composition()->reviewFingerprint($record)
            && $this->reviewFingerprint === Repository::composition()->reviewFingerprint($data, $record)) {
            return false;
        }

        $this->closePrintModal();
        Repository::composition()->syncOne($patient, $data, $record);
        unset($this->submittedRecord, $this->relatedDocuments);
        $this->rememberReview();

        return true;
    }

    /** Keep the version displayed to the doctor even if another tab refreshes the local record. */
    protected function rememberReview(): void
    {
        if ($this->compositionUuid && $this->submittedRecord->isSignable) {
            $this->reviewFingerprint = Repository::composition()->reviewFingerprint($this->submittedRecord);
        }
    }

    /**
     * Fill gaps in the encounter shown for an imported document or an older job snapshot.
     *
     * @param  array<string, mixed>  $encounter
     * @return array<string, mixed>
     */
    protected function reviewEncounter(array $encounter): array
    {
        if (!isset($encounter['authorName']) && ($author = Auth::user()->getConclusionAuthorEmployees($this->conclusionType())->firstWhere('uuid', $encounter['authorUuid']))) {
            $encounter['authorName'] = Auth::user()->party->fullName;
            $encounter['authorPosition'] = $author->position;
        }

        // Imported conclusions and older jobs may only have the encounter identifier.
        if (!isset($encounter['class']) && Str::isUuid($encounter['uuid'])) {
            $local = Repository::encounter()->findForComposition($this->storagePatient(), $encounter['uuid']);
            if ($local) {
                $encounter['class'] = $local->class?->only(['system', 'code']);
                $encounter['ehealthInsertedAt'] ??= $local->getRawOriginal('ehealth_inserted_at');
            }
        }

        return $encounter;
    }

    /**
     * Another tab may have submitted the document after this attempt finished.
     * Keep the review open and show the pending operation instead of repeating it.
     */
    protected function reviewRecord(): ?Composition
    {
        if (!$this->selectedEncounter || !$this->compositionUuid || $this->asyncJobStatus === CompositionJobStatus::PENDING->value) {
            return null;
        }
        $record = $this->submittedRecord;
        if (!$record->isReviewable) {
            Session::flash('info', $record->latestSubmission?->pendingMessage ?? __('compositions.async.pending'));

            return null;
        }

        return $record;
    }

    /**
     * Show the result of this attempt. A failed creation must not open a document created
     * by a later retry, while a failed signature can return to the existing document for review.
     */
    protected function showResult(CompositionLink $operation): void
    {
        $this->compositionLinkId = $operation->id;
        $this->asyncJobId = $operation->remoteJobId;
        $this->asyncJobStatus = $operation->resultStatus;
        // SubmissionStatus loads rejection details on demand. Keep recovery messages visible without a receipt.
        $this->asyncJobErrors = !$operation->hasRejectionDetails && $operation->errorMessage ? [$operation->errorMessage] : [];
        $this->compositionUuid = $operation->resultCompositionUuid;
        unset($this->isReviewable, $this->submittedRecord, $this->canRecover);
    }

    /**
     * Refresh and recovery must both authorize the exact attempt displayed in the wizard.
     */
    private function reviewSubmission(): CompositionLink
    {
        $operation = Repository::composition()->findSubmissionForStatusOrFail($this->compositionId, $this->compositionLinkId);
        $this->authorize('viewSubmission', [Composition::class, $operation]);

        return $operation;
    }
}
