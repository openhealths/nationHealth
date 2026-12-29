<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\Composition\EhealthCancel;
use App\Dto\Composition\Integration\Model as IntegrationData;
use App\Dto\Composition\Model as CompositionData;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\ProcessComposition;
use App\Livewire\Composition\Forms\CompositionCancellationForm;
use App\Livewire\Composition\SubmitsComposition;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\Preperson;
use App\Policies\CompositionPolicy;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class PatientCompositions extends BasePatientComponent
{
    use SubmitsComposition;
    use WithPagination;

    public CompositionCancellationForm $form;

    #[Url(as: 'type', except: '')]
    public string $filterType = '';
    #[Url(as: 'status', except: '')]
    public string $filterStatus = '';
    #[Url(as: 'encounter', except: '')]
    public string $filterEncounterId = '';
    public string $filterEpisodeOfCareId = '';
    public string $filterSectionFocusUuid = '';

    /** Search summaries are not clinical records on the focus person's card. */
    #[Locked]
    public array $focusSummaries = [];

    public bool $showSignatureModal = false;
    public bool $showDetailModal = false;
    public bool $showRejectionModal = false;
    public bool $showPrintModal = false;
    public bool $showErlnResendModal = false;
    public ?string $printFormHtml = null;
    #[Locked]
    public ?string $viewingCompositionUuid = null;
    #[Locked]
    public array $rejectionDetails = [];
    #[Locked]
    public ?string $resendingErlnCompositionUuid = null;

    #[Computed]
    public function createNewbornUrl(): string
    {
        return $this->creationUrl(CompositionType::NEWBORN);
    }

    #[Computed]
    public function createTempDisabilityUrl(): string
    {
        return $this->creationUrl(CompositionType::TEMP_DISABILITY);
    }

    /**
     * @return LengthAwarePaginator<int, Composition>
     */
    #[Computed]
    public function paginatedCompositions(): LengthAwarePaginator
    {
        $query = Composition::visibleOnCard($this->patient(), Auth::user())
            ->withAllRelations()
            ->with('preperson')
            ->withExists([
                'blockingSubmissions as has_blocking_submission',
                'pendingSubmissions',
            ])
            ->latest('synced_at')
            ->latest('id');

        if (!empty($this->filterType)) {
            $query->forType($this->filterType);
        }

        if (!empty($this->filterStatus)) {
            $query->whereStatus($this->filterStatus);
        }

        if (Str::isUuid($this->filterEncounterId)) {
            $query->forEncounter($this->filterEncounterId);
        }

        if (Str::isUuid($this->filterEpisodeOfCareId)) {
            $query->forEpisode($this->filterEpisodeOfCareId);
        }

        if (Str::isUuid($this->filterSectionFocusUuid)) {
            $query->forFocus($this->filterSectionFocusUuid);
        }

        return $query->paginate((int) config('ehealth.api.page_size', 15));
    }

    #[Computed]
    public function clarifiableUnidentifiedConclusions(): Collection
    {
        $user = Auth::user();
        if ($user->cannot('viewClarifications', Composition::class)) {
            return collect();
        }

        return Repository::composition()->getClarifiableCompositions($this->patient())
            ->filter(fn(Composition $record) => $user->can('viewRelated', $record))->values();
    }

    #[Computed]
    public function unresolvedSubmissions(): Collection
    {
        return CompositionLink::visibleOnCard($this->patient(), Auth::user())->pending()
            ->with('job:id,status')->orderBy('id')->get(['id', 'href', 'ehealth_job_id']);
    }

    #[Computed]
    public function hasPendingAsyncJobs(): bool
    {
        return $this->unresolvedSubmissions->contains(
            static fn(CompositionLink $link): bool => $link->href !== null && $link->job->status === JobStatus::PENDING->value,
        );
    }

    #[Computed]
    public function submissionWarnings(): Collection
    {
        return $this->unresolvedSubmissions->where('isSuspended', true)->pluck('errorMessage')->unique();
    }

    #[Computed]
    public function recoverableSubmissions(): Collection
    {
        if (Auth::user()->cannot('composition:read')) {
            return collect();
        }

        return CompositionLink::visibleForPatient($this->patient(), Auth::user())->recoverableBy(Auth::id(), legalEntity()->id)
            ->with('job')->get();
    }

    #[Computed]
    public function viewingComposition(): ?Composition
    {
        return $this->viewingCompositionUuid ? $this->readableRecord($this->viewingCompositionUuid) : null;
    }

    #[Computed]
    public function deniedContexts(): array
    {
        return Session::get(CompositionPolicy::deniedContextsKey(Auth::user(), $this->patient()->uuid), []);
    }

    #[Computed]
    public function relatedDocuments(): Collection
    {
        $source = $this->viewingComposition;
        $user = Auth::user();
        if (!$source || $user->cannot('viewRelated', $source)) {
            return collect();
        }

        return Repository::composition()->relatedDocuments($source)->filter(fn(Composition $target) => $user->can('viewRelated', $target));
    }

    #[Computed]
    public function cancellationReasons(): array
    {
        return $this->form->reasonDictionary ? dictionary()->basics()->byName($this->form->reasonDictionary)->asCodeDescription()->all() : [];
    }

    public function recoverSubmission(int $id): void
    {
        $this->authorize('viewAny', Composition::class);
        $this->authorize('composition:read');
        try {
            $recovered = ProcessComposition::recover($this->patient(), $id, EHealth::composition());
            if ($recovered) {
                $this->resetFilters();
                Session::flash('success', __('compositions.messages.result_recovered'));
            } else {
                Session::flash('info', __('compositions.async.result_unavailable'));
            }
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to recover medical conclusion submission');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        } catch (ClinicalStorageException|CompositionGuardException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    public function resetFilters(): void
    {
        $this->reset('filterType', 'filterStatus', 'filterEncounterId', 'filterEpisodeOfCareId', 'filterSectionFocusUuid', 'focusSummaries');
        $this->resetValidation();
        $this->resetPage();
    }

    public function search(): void
    {
        $this->reset('focusSummaries');
        if (!$this->canViewRegistry()) {
            return;
        }

        $this->validate([
            'filterType' => ['nullable', Rule::enum(CompositionType::class)],
            'filterStatus' => ['nullable', Rule::enum(CompositionStatus::class)],
            'filterEncounterId' => 'nullable|uuid', 'filterEpisodeOfCareId' => 'nullable|uuid', 'filterSectionFocusUuid' => 'nullable|uuid',
        ]);
        if ($this->filterStatus === CompositionStatus::DRAFT->value) {
            $this->resetPage();

            return;
        }
        $this->refreshRecords($this->eHealthFilters());
    }

    public function sync(): void
    {
        $this->reset('focusSummaries');
        if (!$this->canViewRegistry() || !$this->refreshRecords([])) {
            return;
        }

        try {
            ProcessComposition::resumePolling($this->patient());
            Session::flash('success', __('compositions.messages.sync_success'));
        } catch (ClinicalStorageException|CompositionSubmissionException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    public function viewComposition(string $uuid): void
    {
        $record = $this->readableRecord($uuid);
        if (!$record) {
            $this->closeDetailModal();

            return;
        }

        $this->viewingCompositionUuid = $record->uuid;
        $this->showDetailModal = true;
    }

    public function closeDetailModal(): void
    {
        $this->reset('showDetailModal', 'viewingCompositionUuid');
    }

    public function openRejectionDetails(int $recordId, int $linkId): void
    {
        $this->reset('showRejectionModal', 'rejectionDetails');
        $user = Auth::user();
        if ($user->cannot('viewAny', Composition::class)) {
            Session::flash('error', __('compositions.errors.access_denied'));

            return;
        }

        $card = $this->patient();
        $record = Repository::composition()->findForRejectionDetailsOrFail($card, $user, $recordId, $linkId);
        if ($user->cannot('viewRejection', [$record, $card])) {
            Session::flash('error', __('compositions.errors.access_denied'));

            return;
        }

        $link = $record->latestSubmission;
        $this->rejectionDetails = [
            'id' => $link->remoteJobId,
            'error' => $link->translatedErrorMessage(),
        ];
        $this->showRejectionModal = true;
    }

    public function loadPrintForm(string $uuid): void
    {
        $record = $this->readableRecord($uuid);
        if (!$record) {
            $this->closePrintModal();

            return;
        }

        if (!$record->isPrintable) {
            $this->closePrintModal();
            Session::flash('error', $record->hasReadContext ? __('compositions.errors.print_unavailable') : __('compositions.errors.missing_read_context'));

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

    public function closePrintModal(): void
    {
        $this->reset('showPrintModal', 'printFormHtml');
    }

    public function refreshIntegration(string $uuid): void
    {
        $record = $this->readableRecord($uuid);
        if (!$record) {
            $this->closeDetailModal();

            return;
        }

        if (!$record->hasReadContext) {
            Session::flash('error', __('compositions.errors.missing_read_context'));

            return;
        }
        try {
            if (!$this->refreshIntegrationSnapshot($record)) {
                return;
            }
            $this->viewingCompositionUuid = $record->uuid;
            $this->showDetailModal = true;
            Session::flash('success', __('compositions.messages.integration_refreshed'));
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to refresh medical conclusion integration data');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    public function openCancellationModal(string $uuid): void
    {
        $this->closeCancellationModal();
        $record = $this->writableRecord($uuid, 'cancel');
        if (!$record || !$this->canSubmitCancellation($record)) {
            return;
        }
        $this->form->compositionUuid = $record->uuid;
        $this->form->reasonDictionary = $record->type->cancellationReasonDictionary();
        $this->showSignatureModal = true;
    }

    public function closeCancellationModal(): void
    {
        $this->form->resetCancellationFields();
        $this->resetValidation();
        $this->showSignatureModal = false;
    }

    public function cancelComposition(string $keyContainer = '', string $password = ''): void
    {
        $record = $this->writableRecord($this->form->compositionUuid, 'cancel');
        if (!$record) {
            $this->closeCancellationModal();

            return;
        }

        $this->form->useSigningSecrets($keyContainer, $password);
        $signing = $this->form->validate(
            $this->form->cancellationRules($this->cancellationReasons) + $this->form->signingRules(),
        );

        try {
            $user = $this->submissionUser();
            if (!$this->canSubmitCancellation($record)) {
                $this->closeCancellationModal();

                return;
            }

            $payload = objectMapper()->map($this->form, EhealthCancel::class)->toArray();
            $signed = signatureService()->signData(
                $payload,
                $signing['knedp'],
                $signing['keyContainer'],
                $signing['password'],
                $user->party->taxId,
            );

            if ($user->cannot('cancel', $record)) {
                $this->closeCancellationModal();

                return;
            }

            $operation = Repository::composition()->beginCancellation($record, $this->patient(), $user, legalEntity()->id);
            $this->sendComposition($operation, fn() => EHealth::composition()->cancel($record->uuid, ['data' => $signed]));

            $this->closeCancellationModal();
            Session::flash('success', __('compositions.messages.cancellation_submitted'));
        } catch (SignatureException|EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to cancel a medical conclusion');
        } catch (CompositionSubmissionException $exception) {
            $this->closeCancellationModal();
            Session::flash('error', $exception->getMessage());
        } catch (CompositionGuardException|ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    public function openErlnResendModal(string $uuid): void
    {
        $this->closeErlnResendModal();
        $record = $this->writableRecord($uuid, 'resendErln');
        if (!$record) {
            return;
        }

        $this->resendingErlnCompositionUuid = $record->uuid;
        $this->showErlnResendModal = true;
    }

    public function closeErlnResendModal(): void
    {
        $this->reset('resendingErlnCompositionUuid', 'showErlnResendModal');
    }

    public function resendErln(): void
    {
        if (!$this->resendingErlnCompositionUuid) {
            return;
        }
        $record = $this->writableRecord($this->resendingErlnCompositionUuid, 'resendErln');
        $this->closeErlnResendModal();
        if (!$record) {
            return;
        }

        if (!$record->authorUuid) {
            Session::flash('error', __('compositions.errors.missing_read_context'));

            return;
        }
        try {
            $user = $this->submissionUser();
            if (!$this->refreshIntegrationSnapshot($record)) {
                return;
            }
            if ($user->cannot('resendErln', $record)) {
                return;
            }

            $operation = Repository::composition()->beginErlnRetry($record, $this->patient(), $user, legalEntity()->id);
            $this->sendComposition($operation, fn() => EHealth::composition()->resendErln($record->uuid));
            Session::flash('success', __('compositions.messages.erln_resent_successfully'));
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to resend a medical conclusion');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        } catch (CompositionGuardException|ClinicalStorageException|CompositionSubmissionException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    protected function creationUrl(CompositionType $type): string
    {
        $family = $this->prepersonId ? 'prepersons' : 'persons';
        $segment = $type->routeSegment();

        return route("$family.compositions.$segment.create", [legalEntity(), $this->prepersonId ?? $this->personId]);
    }

    /** An older response cannot confirm that the registry still needs a retry. */
    protected function refreshIntegrationSnapshot(Composition $record): bool
    {
        $data = EHealth::composition()->getIntegrationData(...$record->readContext())->validate();
        if (!Repository::composition()->syncIntegrations($record, IntegrationData::mapMany($data))) {
            Session::flash('info', __('compositions.errors.integration_stale'));

            return false;
        }

        return true;
    }

    protected function validationAttributes(): array
    {
        return [
            'filterType' => __('compositions.filter.type'),
            'filterStatus' => __('compositions.filter.status'),
            'filterEncounterId' => __('compositions.detail.encounter'),
            'filterEpisodeOfCareId' => __('compositions.detail.episodeOfCare'),
            'filterSectionFocusUuid' => __('compositions.detail.focus'),
        ];
    }

    protected function eHealthFilters(): array
    {
        return array_filter([
            'type' => $this->filterType,
            'status' => $this->filterStatus,
            'encounter' => $this->filterEncounterId,
            'episodeOfCare' => $this->filterEpisodeOfCareId,
            'focus' => $this->filterSectionFocusUuid,
        ]);
    }

    protected function canViewRegistry(): bool
    {
        if (Auth::user()->cannot('viewAny', Composition::class)) {
            Session::flash('error', __('compositions.errors.view_not_allowed'));

            return false;
        }

        return true;
    }

    /**
     * Use readableRecord() or writableRecord() in actions. Finding a composition on
     * the current patient's card does not grant permission to read or change it.
     *
     *     patientRecord()
     *     ├── readableRecord()
     *     │   ├── viewingComposition()
     *     │   ├── viewComposition()
     *     │   ├── loadPrintForm()
     *     │   └── refreshIntegration()
     *     └── writableRecord()
     *         ├── openCancellationModal()
     *         ├── cancelComposition()
     *         ├── openErlnResendModal()
     *         └── resendErln()
     *
     * Return 404 for missing records, records on another card and records blocked
     * by eHealth so the response does not reveal which ones exist. Both helpers
     * return null if the user lacks permission, so they can stay on the page.
     *
     * Check again on confirmation. While the modal is open, the patient may become
     * inactive or another tab may start a submission. The write helper shows the
     * policy message for pending submissions and expired cancellation windows.
     */
    protected function patientRecord(string $uuid): Composition
    {
        abort_unless(Str::isUuid($uuid), 404);
        abort_if(isset($this->deniedContexts[$uuid]), 404);

        return Repository::composition()->findForPatientByUuidOrFail($this->patient(), $uuid);
    }

    protected function readableRecord(string $uuid): ?Composition
    {
        $record = $this->patientRecord($uuid);

        return Auth::user()->cannot('view', $record) ? null : $record;
    }

    protected function writableRecord(string $uuid, string $ability): ?Composition
    {
        $record = $this->patientRecord($uuid);
        $patient = $this->patient();
        if ($patient instanceof Preperson && Auth::user()->cannot('writeForPreperson', [Composition::class, $patient])) {
            return null;
        }

        $decision = Gate::inspect($ability, $record);
        if ($decision->code() === 'unavailable') {
            Session::flash($record->hasReadContext ? 'info' : 'error', $decision->message());
        }

        return $decision->allowed() ? $record : null;
    }

    private function refreshRecords(array $filters): bool
    {
        $this->resetPage();
        $patient = $this->patient();
        $denials = CompositionPolicy::deniedContextsKey(Auth::user(), $patient->uuid);
        if (!isset($filters['focus'])) {
            $filters['subject'] = $patient->uuid;
        }

        try {
            $api = EHealth::composition();
            $records = Repository::composition();
            $limit = (int) config('ehealth.api.page_size', 15);
            $seen = [];
            for ($offset = 0; ; $offset += $limit) {
                $page = $api->getBySearchParams($filters + compact('offset', 'limit'))->validate();
                $before = count($seen);
                $summaries = $page->filter(function (CompositionDetails $item) use (&$seen, $filters, $patient): bool {
                    $uuid = $item['identifier']['value'];
                    if (isset($seen[$uuid])) {
                        return false;
                    }
                    $seen[$uuid] = true;

                    $subject = data_get($item, 'subject.value') ?? $filters['subject'] ?? null;
                    if (isset($filters['focus'])) {
                        if (data_get($item, 'section.focus.value', $filters['focus']) !== $filters['focus']) {
                            return false;
                        }
                        if ($subject !== $patient->uuid) {
                            $this->focusSummaries[] = [
                                'uuid' => $uuid, 'title' => $item->get('title'), 'status' => $item['status'], 'date' => $item->get('date'),
                                'subject' => $subject, 'type' => data_get($item, 'type.coding.0.code'), 'category' => data_get($item, 'category.coding.0.code'),
                                'encounter' => data_get($item, 'encounter.value'), 'episodeOfCare' => data_get($item, 'episodeOfCare.value'),
                            ];
                        }
                    }

                    return $subject === $patient->uuid;
                });

                $confirmed = [];
                foreach ($records->sync($patient, $summaries) as $record) {
                    if ($record->hasReadContext && Auth::user()->can('refreshDetails', $record)) {
                        try {
                            $document = $api->getById(...$record->readContext())->validate();
                        } catch (EHealthResponseException $exception) {
                            if ($exception->getCode() !== 403 || $exception->isCloudflareBlock()) {
                                throw $exception;
                            }
                            Session::put("$denials.$record->uuid", [$record->episodeOfCareUuid, $record->encounterUuid]);
                            unset($this->deniedContexts);
                            if ($this->viewingCompositionUuid === $record->uuid) {
                                $this->closeDetailModal();
                            }

                            continue;
                        }
                        $details = objectMapper()->map($document, new CompositionData($patient, $record->episodeOfCareUuid));
                        $stored = $records->syncOne($patient, $details);
                        Session::forget("$denials.$record->uuid");
                        unset($this->deniedContexts);
                        if ($stored->status === $details->status) {
                            $confirmed[$stored->id] = $details;
                        }
                    }
                }
                $records->reconcileStatusChanges($patient, $confirmed);
                if (count($page) < $limit || count($seen) === $before) {
                    return true;
                }
            }
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to synchronize medical conclusions');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());
        }

        return false;
    }

    private function canSubmitCancellation(Composition $record): bool
    {
        try {
            if (Repository::composition()->hasSignedSuccessor($record)) {
                Session::flash('error', __('compositions.errors.cancel_successor'));

                return false;
            }
            $encounter = EHealth::encounter()->getById($record->subjectUuid, $record->encounterUuid)->validate();
            if ($encounter['uuid'] !== $record->encounterUuid || data_get($encounter, 'performer.identifier.value') !== $record->authorUuid
                || data_get($encounter, 'episode.identifier.value') !== $record->episodeOfCareUuid) {
                Session::flash('error', __('compositions.errors.cancel_not_author'));

                return false;
            }
            $items = EHealth::composition()->getIntegrationData(...$record->readContext())->validate();
            if ($record->type === CompositionType::NEWBORN) {
                if ($items->isEmpty()) {
                    return true;
                }
                Session::flash('error', __('compositions.errors.cancel_has_integration'));

                return false;
            }
            $erln = $items->where('component', 'ERLN')->firstWhere('type', 'CREATE_ERLN_RECORD');
            if (!$erln && $record->prepersonId && $record->subjectUuid === $record->sectionFocusUuid) {
                return true;
            }
            if (in_array($erln['integrationStatus'] ?? null, ['DONE', 'ERROR', 'SUCCESS'], true)
                && !in_array($erln['taskStatus'] ?? null, ['PENDING', 'IN_PROGRESS'], true)) {
                return true;
            }
            Session::flash('error', __('compositions.errors.cancel_erln_pending'));
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to check integration data before cancellation');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        }

        return false;
    }

    public function render(): View
    {
        return view('livewire.composition.index');
    }
}
