<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Classes\eHealth\EHealth;
use App\Dto\Composition\Ehealth as EhealthData;
use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\SubmissionSnapshot;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Enums\Person\EncounterStatus;
use App\Enums\Preperson\Status as PrepersonStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\Composition\Forms\BaseCompositionForm;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\FormTrait;
use App\Traits\ResolvesDictionaryLabels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

abstract class BaseCompositionCreate extends BaseCompositionComponent
{
    use FormTrait;
    use ResolvesDictionaryLabels;
    use ReviewsComposition;
    use SubmitsComposition;

    public string $counterpartQuery = '';
    public bool $showCounterpartSearch = false;
    #[Locked]
    public string $counterpartSearchTerm = '';
    public bool $showEncounterPicker = false;

    #[Locked]
    public ?array $loadedEncounters = null;

    #[Locked]
    public ?int $nextEncounterPage = 1;

    public bool $showSignatureModal = false;
    #[Locked]
    public bool $acknowledgedMissingAuthMethod = false;

    #[Locked, Url(as: 'job')]
    public ?string $asyncJobId = null;
    #[Locked, Url]
    public ?string $draft = null;
    #[Locked]
    public bool $editing = false;
    #[Locked]
    public int $draftRevision = 0;

    #[Url]
    public ?string $encounter = null;

    /**
     * Return the form Livewire created for the concrete wizard.
     */
    abstract protected function compositionForm(): BaseCompositionForm;

    /**
     * Set up the patient roles and defaults for a new conclusion.
     */
    abstract protected function initializeCreation(): void;

    /**
     * Restore the fields and patient names specific to this type of local draft.
     */
    abstract protected function fillDraft(Composition $record): void;

    /**
     * Recheck the clinical rules that apply only when sending the draft to eHealth.
     *
     * @throws CompositionGuardException If a rule fails or cannot be verified.
     */
    abstract protected function assertSubmissionAllowed(): void;

    /**
     * Identify the DTO that defines the conclusion type and its eHealth payload.
     *
     * @return class-string<EhealthData>
     */
    abstract protected function ehealthDtoClass(): string;

    /**
     * An attempt stays read-only even if its draft can be corrected in a separate editor.
     */
    #[Computed]
    public function isReadonly(): bool
    {
        return filled($this->asyncJobId) || filled($this->draft);
    }

    /**
     * A missing method counts only when the user explicitly chose to skip it.
     */
    #[Computed]
    public function hasAuthenticationChoice(): bool
    {
        return filled($this->compositionForm()->informWithUuid) || $this->acknowledgedMissingAuthMethod;
    }

    /**
     * Check the prerequisites shared by both draft actions. Each action still validates the form.
     */
    #[Computed]
    public function isReadyToSave(): bool
    {
        return !$this->isReadonly && $this->selectedEncounter !== null
            && filled($this->compositionForm()->sectionFocusUuid) && $this->hasAuthenticationChoice;
    }

    /**
     * Only offer deletion in the editor for drafts with no submission history.
     */
    #[Computed]
    public function canDelete(): bool
    {
        return $this->editing && Auth::user()->can('delete', [$this->record(), $this->patient()]);
    }

    /**
     * Find local matches for the last search. Only include newborns the user can view and treat.
     *
     * @return Collection<int, Person|Preperson>
     */
    #[Computed]
    public function counterpartMatches(): Collection
    {
        if ($this->counterpartSearchTerm === '' || !$this->checkCounterpartSearchPermission(notify: false)) {
            return collect();
        }

        if (!$this->searchesForNewborn()) {
            return Person::with('names')->whereNotNull('uuid')->matchingNameOrUuid($this->counterpartSearchTerm)->limit(10)->get();
        }

        return Preperson::whereStatus(PrepersonStatus::ACTIVE->value)->whereNotNull('uuid')
            ->matchingNameOrUuid($this->counterpartSearchTerm)->limit(10)->get()
            ->filter(fn(Preperson $baby) => Auth::user()->can('writeForPreperson', [Composition::class, $baby]));
    }

    /**
     * Show eligible encounters from all loaded pages, newest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function availableEncounters(): Collection
    {
        return collect($this->loadedEncounters)->sortByDesc(static fn(array $item) => isset($item['period']['start'])
            ? CarbonImmutable::parse($item['period']['start'], 'UTC') : null)->values();
    }

    /**
     * List the user's employee records that can author this conclusion in the current legal entity.
     *
     * @return Collection<int, \App\Models\Employee\Employee>
     */
    #[Computed]
    public function authors(): Collection
    {
        return Auth::user()->getConclusionAuthorEmployees($this->conclusionType());
    }

    /**
     * A deep link or saved draft can open with a selection before the picker has loaded its first page.
     */
    public function updatedShowEncounterPicker(bool $open): void
    {
        if ($open && $this->loadedEncounters === null) {
            $this->loadMoreEncounters();
        }
    }

    /**
     * Run the local search only on request so editing the query does not change the current results.
     */
    public function searchCounterpart(): void
    {
        if ($this->isReadonly || !$this->checkCounterpartSearchPermission()) {
            return;
        }

        $this->showCounterpartSearch = true;
        $this->counterpartSearchTerm = trim($this->counterpartQuery);
        unset($this->counterpartMatches);
    }

    /**
     * Fetch one page for the subject and legal entity. Keep eligible encounters keyed by UUID
     * so overlapping pages cannot add the same encounter twice.
     */
    public function loadMoreEncounters(): void
    {
        if ($this->nextEncounterPage === null || $this->isReadonly || $this->authors->isEmpty()
            || $this->encounterSubjectUuid() === '' || !$this->assertCounterpartReadyForEncounter()) {
            return;
        }

        // After a failed first page, wait for an explicit retry instead of fetching on every render.
        $this->loadedEncounters ??= [];
        try {
            $response = EHealth::encounter()->getBySearchParams($this->encounterSubjectUuid(), [
                'managing_organization_id' => legalEntity()->uuid,
                'page' => $this->nextEncounterPage,
            ]);
            foreach ($response->validate() as $item) {
                if ($this->eligibleEncounter($item)) {
                    $this->loadedEncounters[$item['uuid']] = Arr::only($item, [
                        'uuid', 'status', 'period', 'class', 'type', 'division', 'performer', 'episode', 'ehealth_inserted_at',
                    ]);
                }
            }
            $page = (int) ($response->getPaging()['page_number'] ?? 0);
            $this->nextEncounterPage = $page === $this->nextEncounterPage && $response->isNotLast() ? $page + 1 : null;
            unset($this->availableEncounters);
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to read encounters');
        } catch (ValidationException) {
            Session::flash('error', __('compositions.errors.invalid_response'));
        }
    }

    /**
     * Verify the encounter before using its episode and author. A new selection requires
     * a fresh authentication choice, even when the clinical details are already filled in.
     *
     * @param  string  $reference  Local encounter ID or eHealth encounter UUID.
     */
    public function selectEncounter(string $reference): void
    {
        if ($this->isReadonly || !$this->assertCounterpartReadyForEncounter()) {
            return;
        }
        $uuid = ctype_digit($reference)
            ? Repository::encounter()->findUuidForPatient((int) $reference, $this->storagePatient())
            : $reference;

        try {
            $item = Str::isUuid($uuid) ? $this->resolveEncounter($uuid) : null;
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to read the selected encounter');

            return;
        } catch (ValidationException) {
            $item = null;
        }

        if (!$item) {
            Session::flash('error', __('compositions.errors.encounter_not_selectable'));

            return;
        }

        $author = $this->authors->firstWhere('uuid', data_get($item, 'performer.identifier.value'));
        $this->selectedEncounter = [
            'uuid' => $uuid,
            'period' => $item['period'] ?? [],
            'class' => $item['class'] ?? [],
            'type' => data_get($item, 'type.coding.0.code'),
            'divisionUuid' => data_get($item, 'division.identifier.value'),
            'ehealthInsertedAt' => $item['ehealth_inserted_at'],
            'episodeUuid' => data_get($item, 'episode.identifier.value'),
            'subjectUuid' => $this->encounterSubjectUuid(),
            'authorUuid' => $author->uuid,
            'authorName' => Auth::user()->party->fullName,
            'authorPosition' => $author->position,
        ];
        $this->compositionForm()->encounterUuid = $uuid;
        $this->compositionForm()->informWithUuid = null;
        $this->reset('showEncounterPicker', 'acknowledgedMissingAuthMethod');
        $this->loadAuthMethods();
        $this->prepareDetails();
        if (!$this->editing) {
            $this->dispatch('scroll-to-element', selector: '#composition-details');
        }
    }

    /**
     * Accept only a method offered for the person who will receive the notification.
     */
    public function selectAuthMethod(string $uuid): void
    {
        if (!$this->isKnownAuthMethod($uuid)) {
            $this->addError('form.informWithUuid', __('compositions.errors.auth_method_not_offered'));

            return;
        }
        $this->applyAuthenticationChoice($uuid);
    }

    /**
     * Record the explicit choice to proceed without a notification method.
     */
    public function skipAuthMethod(): void
    {
        $this->applyAuthenticationChoice(null);
    }

    /**
     * Start over on a clean route while the form has no saved draft or submission.
     */
    public function discard(): void
    {
        abort_if($this->compositionId || $this->isReadonly, 404);
        $this->redirect($this->createUrl);
    }

    /**
     * Delete an eligible local draft and its clinical data. Keep the editor open if storage fails.
     */
    public function delete(): void
    {
        abort_unless($this->editing && !$this->isReadonly, 404);
        try {
            $draft = $this->record();
            $this->authorize('delete', [$draft, $this->patient()]);
            Repository::composition()->deleteDraft($draft, $draft->preperson ?? $this->patient(), $this->draftRevision);
        } catch (CompositionGuardException|ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());

            return;
        }

        Session::flash('success', __('compositions.messages.draft_deleted'));
        $this->redirect($this->createUrl);
    }

    /**
     * Save the validated draft locally and open its detail page without submitting it to eHealth.
     */
    public function save(): void
    {
        if ($this->isReadonly) {
            return;
        }

        $composition = $this->authorizeDraftWrite();
        $this->compositionForm()->validate();
        $patient = $this->authorizedStoragePatient();
        $this->resetValidation('form.guard');

        try {
            $author = $this->requireDraftAuthor();
            $this->validateAuthenticationChoice();

            $saved = Repository::composition()->saveDraft(
                $this->draftData($author),
                $patient,
                $composition,
                $this->draftRevision,
            );

            $this->compositionId = $saved->id;
            Session::flash('success', __('compositions.messages.draft_saved'));
            $this->redirectToView();
        } catch (CompositionGuardException $exception) {
            $this->addError('form.guard', $exception->getMessage());
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    /**
     * Save the draft and reserve a creation attempt before sending it to eHealth.
     */
    public function create(): void
    {
        if ($this->isReadonly) {
            return;
        }

        $composition = $this->authorizeDraftWrite();
        $validated = $this->compositionForm()->validate();
        $patient = $this->authorizedStoragePatient();
        $this->resetValidation('form.guard');

        try {
            $author = $this->requireDraftAuthor();
            $user = $this->submissionUser();
            $this->assertClinicalContext($patient, $author);
            $this->assertSubmissionAllowed();
            $this->validateAuthenticationChoice();

            $draft = $this->draftData($author);
            $payload = $this->creationPayload($author);
            $operation = Repository::composition()->beginCreation(
                $draft,
                $patient,
                $user,
                legalEntity()->id,
                $this->creationSnapshot($validated),
                $composition,
                $this->draftRevision,
            );

            // Keep the local ID even if eHealth never returns a receipt.
            $this->compositionId = $operation->linkableId;
            $this->draftRevision = $operation->composition->draftRevision;
            $this->sendComposition($operation, fn() => EHealth::composition()->create($payload));
            $this->redirectToReview($operation->remoteJobId);
        } catch (CompositionGuardException $exception) {
            $this->addError('form.guard', $exception->getMessage());
        } catch (EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to create a medical conclusion');
        } catch (CompositionSubmissionException $exception) {
            Session::flash('error', $exception->getMessage());
            $this->redirectToReview($exception->remoteJobId);
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());
        }
    }

    /**
     * Check signing rights and patient eligibility before asking for the signing key.
     */
    public function openSigningModal(): void
    {
        $record = $this->reviewRecord();
        if (!$record || !$this->canSign($record)) {
            $this->showSignatureModal = false;

            return;
        }

        $this->authorizedStoragePatient();
        $this->showSignatureModal = true;
    }

    /**
     * Sign the original document only if its identity and clinical values still match the review.
     * An unresolved submission blocks another signing attempt.
     *
     * @throws ValidationException If the signing credentials fail form validation.
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $record = $this->reviewRecord();
        if (!$record || !$this->canSign($record)) {
            $this->showSignatureModal = false;

            return;
        }

        $patient = $this->authorizedStoragePatient();
        $form = $this->compositionForm();
        $form->useSigningSecrets($keyContainer, $password);
        $signing = $form->validate($form->signingRules());

        try {
            $user = $this->submissionUser();
            $details = EHealth::composition()->getById(...$record->readContext())->validate();
            $data = objectMapper()->map($details, new CompositionData($patient, $record->episodeOfCareUuid));

            $this->assertSigningContext($record, $data, $patient);
            if ($this->refreshChangedReview($record, $data, $patient)) {
                $this->showSignatureModal = false;
                Session::flash('error', __('compositions.errors.review_changed'));

                return;
            }

            $signed = signatureService()->signData(
                $details->document,
                $signing['knedp'],
                $signing['keyContainer'],
                $signing['password'],
                $user->party->taxId,
            );
            $operation = Repository::composition()->beginSignature(
                $record,
                $patient,
                $user,
                legalEntity()->id,
                $this->signatureSnapshot($record),
            );
            $this->sendComposition(
                $operation,
                fn() => EHealth::composition()->sign($record->uuid, ['data' => $signed]),
            );

            Session::flash('info', __('compositions.messages.signature_submitted'));
            $this->showSignatureModal = false;
            $this->redirectToView();
        } catch (SignatureException|EHealthConnectionException|EHealthException $exception) {
            $exception->handle('Unable to sign a medical conclusion');
        } catch (ValidationException) {
            $this->showSignatureModal = false;
            Session::flash('error', __('compositions.errors.invalid_response'));
        } catch (CompositionSubmissionException $exception) {
            Session::flash('error', $exception->getMessage());
            $this->redirectToView();
        } catch (CompositionGuardException|ClinicalStorageException $exception) {
            $this->showSignatureModal = false;
            $this->closePrintModal();
            unset($this->submittedRecord, $this->relatedDocuments);
            Session::flash('error', $exception->getMessage());
        }
    }

    /**
     * Open the requested review, restore a local draft or start a new conclusion.
     */
    protected function initializeComponent(): void
    {
        abort_if($this->hasConflictingEntryPoints(), 404);

        if (filled($this->asyncJobId)) {
            $this->openSubmission();

            return;
        }

        if (filled($this->draft)) {
            $this->openPreliminary();

            return;
        }

        if ($this->compositionId) {
            $this->openDraft();

            return;
        }

        $this->getDictionary();
        $this->initializeCreation();
    }

    /**
     * Once the patients are known, try the deep link before requesting the first page.
     */
    protected function initializeEncounterPicker(): void
    {
        if (filled($this->encounter)) {
            $this->selectEncounter($this->encounter);
        }
        if (!$this->selectedEncounter && $this->loadedEncounters === null) {
            $this->loadMoreEncounters();
        }
    }

    /**
     * Use the request DTO as the source of the conclusion type for this wizard.
     */
    protected function conclusionType(): CompositionType
    {
        return $this->ehealthDtoClass()::TYPE;
    }

    /**
     * Use the clinical subject's UUID to look up encounters, even when another person's card is open.
     */
    protected function encounterSubjectUuid(): string
    {
        return $this->compositionForm()->subjectUuid;
    }

    /**
     * Identify whose authentication methods to request. The recipient may be the mother
     * or caregiver. A null UUID means there is no person to look up.
     */
    protected function authenticationSubjectUuid(): ?string
    {
        return $this->compositionForm()->sectionFocusUuid ?: null;
    }

    /**
     * Choose between the newborn registry and the person registry for the current search.
     */
    protected function searchesForNewborn(): bool
    {
        return false;
    }

    /**
     * Check access to the registry used by the current search.
     *
     * @param  bool  $notify  Set to false during rendering to avoid repeating a permission error.
     */
    protected function checkCounterpartSearchPermission(bool $notify = true): bool
    {
        $model = $this->searchesForNewborn() ? Preperson::class : Person::class;
        if (Auth::user()->cannot('viewAny', $model)) {
            if ($notify) {
                Session::flash('error', __('patients.policy.view_any'));
            }

            return false;
        }

        return true;
    }

    /**
     * Use the open card's name when it matches the focus. Return an empty string if another
     * person's name is unavailable or the user cannot search the registry.
     */
    protected function focusPersonName(): string
    {
        $uuid = $this->compositionForm()->sectionFocusUuid;
        if ($this->personId && $uuid === $this->patient()->uuid) {
            return $this->patientFullName;
        }

        return Str::isUuid($uuid) && $this->checkCounterpartSearchPermission(notify: false)
            ? (Person::with('names')->whereUuid($uuid)->first()?->fullName ?? '') : '';
    }

    /**
     * Let a wizard require both patients before listing or selecting encounters.
     * The birth wizard needs both the newborn and the mother.
     */
    protected function assertCounterpartReadyForEncounter(): bool
    {
        return true;
    }

    /**
     * Return the performer's employee UUID only while the selected encounter still matches
     * the form and the employee remains eligible to author this conclusion.
     */
    protected function authorEmployeeUuid(): ?string
    {
        $selected = $this->selectedEncounter;
        if (!$selected || $selected['subjectUuid'] !== $this->encounterSubjectUuid()
            || $selected['uuid'] !== $this->compositionForm()->encounterUuid) {
            return null;
        }

        return $this->authors->firstWhere('uuid', $selected['authorUuid'])?->uuid;
    }

    /**
     * Clear the previous recipient's methods before fetching the current ones. Keep only active
     * methods and mask phone numbers before they enter Livewire state.
     */
    protected function loadAuthMethods(): void
    {
        $this->resetValidation('form.informWithUuid');
        $this->authMethods = [];
        if ($focus = $this->authenticationSubjectUuid()) {
            try {
                $this->authMethods = collect(EHealth::person()->getAuthMethods($focus)->validate())
                    ->filter(fn(array $method) => filled($method['uuid'] ?? null) && empty($method['ehealth_ended_at']) && $method['type'] !== 'NA')
                    ->map(static function (array $method): array {
                        $phone = ($method['phone_number'] ?? null) ?: data_get($method, 'reference.phone_number')
                            ?: data_get($method, 'confidant_person.phones.number');

                        return [
                            'uuid' => $method['uuid'], 'type' => $method['type'], 'alias' => $method['alias'] ?? null,
                            'phone_number' => $phone ? Str::mask($phone, '*', 6, -2) : null,
                        ];
                    })->values()->all();
            } catch (EHealthConnectionException|EHealthException|ValidationException) {
                Session::flash('error', __('compositions.errors.auth_methods_failed'));
            }
        }
    }

    /**
     * Apply any type-specific defaults after encounter selection, before authentication is chosen.
     */
    protected function prepareDetails(): void {}

    /**
     * Require a new choice if the recipient no longer offers the selected method.
     *
     * @throws ValidationException
     */
    protected function validateAuthenticationChoice(): void
    {
        $form = $this->compositionForm();
        if (!$form->informWithUuid || $this->isKnownAuthMethod($form->informWithUuid)) {
            return;
        }

        $form->informWithUuid = null;
        unset($this->hasAuthenticationChoice, $this->isReadyToSave);

        throw ValidationException::withMessages([
            'form.informWithUuid' => __('compositions.errors.auth_method_not_offered'),
        ]);
    }

    /**
     * Map the validated form to the local draft with its encounter and organization.
     */
    protected function draftData(string $authorUuid): CompositionData
    {
        $draft = CompositionData::forDraft(
            $authorUuid,
            $this->selectedEncounter['episodeUuid'],
            legalEntity()->uuid,
        );

        return objectMapper()->map($this->compositionForm(), $draft);
    }

    /**
     * Build the eHealth request using the author from the verified encounter.
     *
     * @return array<string, mixed>
     */
    protected function creationPayload(string $authorUuid): array
    {
        $dto = $this->ehealthDtoClass();

        return objectMapper()->map($this->compositionForm(), new $dto($authorUuid))->toArray();
    }

    /**
     * Preserve the submitted choices so a later edit cannot change the attempt shown in review.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function creationSnapshot(array $validated): SubmissionSnapshot
    {
        $method = collect($this->authMethods)->firstWhere('uuid', $this->compositionForm()->informWithUuid);

        return new SubmissionSnapshot($validated, $this->selectedEncounter, $method);
    }

    /**
     * A job link must show the original attempt even if the draft has since been edited.
     */
    protected function openSubmission(): void
    {
        $operation = Repository::composition()->findSubmissionByRemoteJobIdOrFail(
            $this->patient(),
            $this->asyncJobId,
            $this->conclusionType(),
        );

        $this->authorize('openSubmission', [Composition::class, $operation]);
        $this->loadReview($operation->composition, $operation);
    }

    /**
     * Open an imported preliminary conclusion for review and signing.
     */
    protected function openPreliminary(): void
    {
        abort_unless(Str::isUuid($this->draft), 404);

        $patient = $this->patient();
        $record = Repository::composition()->findPreliminaryForCardOrFail($patient, $this->draft, $this->conclusionType());

        $this->authorize('view', [$record, $patient]);
        $this->authorize('sign', $record);

        $this->loadReview($record);
    }

    /**
     * Recheck the saved encounter and notification method because either may have
     * become unavailable since the last save.
     */
    protected function openDraft(): void
    {
        $record = $this->record();
        abort_unless($record->type === $this->conclusionType(), 404);
        $this->authorize('update', [$record, $this->patient()]);

        $this->getDictionary();
        $this->editing = true;
        $this->draftRevision = $record->draftRevision;
        $this->fillDraft($record);
        $this->selectEncounter($record->encounterUuid);
        if (!$this->selectedEncounter) {
            $this->loadMoreEncounters();

            return;
        }

        if ($record->informWithUuid && !$this->isKnownAuthMethod($record->informWithUuid)) {
            $this->addError('form.informWithUuid', __('compositions.errors.auth_method_not_offered'));

            return;
        }

        $this->applyAuthenticationChoice($record->informWithUuid);
    }

    /**
     * Submission locks the edit route. Continue on the read-only creation form, or use
     * the local record for recovery if eHealth did not return a job ID.
     */
    protected function redirectToReview(?string $jobId): void
    {
        if (!$jobId) {
            $this->redirectToView();

            return;
        }

        $this->redirect($this->createUrl . '?job=' . rawurlencode($jobId));
    }

    /**
     * Keep only the review context needed to reopen a signature attempt.
     */
    protected function signatureSnapshot(Composition $record): SubmissionSnapshot
    {
        return new SubmissionSnapshot(
            $this->compositionForm()->only(['subjectUuid', 'sectionFocusUuid']),
            $this->selectedEncounter,
            collect($this->authMethods)->firstWhere('uuid', $record->informWithUuid),
        );
    }

    /**
     * Require a finished encounter with an episode and a performer eligible to author the conclusion.
     *
     * @param  array<string, mixed>  $item
     */
    protected function eligibleEncounter(array $item): bool
    {
        return $item['status'] === EncounterStatus::FINISHED->value
            && filled(data_get($item, 'episode.identifier.value'))
            && $this->authors->containsStrict('uuid', data_get($item, 'performer.identifier.value'));
    }

    /**
     * Reuse an eligible encounter from the picker or fetch it for the current subject.
     * A direct lookup also needs the episode to verify the managing organization.
     *
     * @param  bool  $refresh  Always read the encounter and its episode again before submission.
     * @return array<string, mixed>|null Null when the encounter or episode fails the checks.
     * @throws EHealthConnectionException|EHealthException|ValidationException
     */
    protected function resolveEncounter(string $uuid, bool $refresh = false): ?array
    {
        if (!$refresh && isset($this->loadedEncounters[$uuid])) {
            $item = $this->loadedEncounters[$uuid];

            return $this->eligibleEncounter($item) ? $item : null;
        }

        $subject = $this->encounterSubjectUuid();
        $item = EHealth::encounter()->getById($subject, $uuid)->validate();
        if ($item['uuid'] !== $uuid || !$this->eligibleEncounter($item)) {
            return null;
        }

        // The detail endpoint lacks the organization filter used by the picker.
        $episodeUuid = data_get($item, 'episode.identifier.value');
        $episode = EHealth::episode()->getById($subject, $episodeUuid)->validate();

        return $episode['uuid'] === $episodeUuid && data_get($episode, 'managing_organization.identifier.value') === legalEntity()->uuid
            ? $item : null;
    }

    /**
     * Check the UUID against the methods loaded for the current notification recipient.
     */
    protected function isKnownAuthMethod(string $uuid): bool
    {
        return collect($this->authMethods)->containsStrict('uuid', $uuid);
    }

    /**
     * Enable saving and submission once the encounter, recipient and authentication choice are known.
     *
     * @param  string|null  $uuid  The selected method's UUID, or null to explicitly skip it.
     */
    protected function applyAuthenticationChoice(?string $uuid): void
    {
        if (!$this->selectedEncounter || $this->isReadonly || !$this->compositionForm()->sectionFocusUuid) {
            return;
        }

        $this->resetValidation('form.informWithUuid');
        $this->compositionForm()->informWithUuid = $uuid;
        $this->acknowledgedMissingAuthMethod = $uuid === null;
        if (!$this->editing) {
            $this->dispatch('scroll-to-element', selector: '#composition-actions');
        }
    }

    /**
     * An editor, a submission review and a preliminary review are mutually exclusive.
     */
    private function hasConflictingEntryPoints(): bool
    {
        return ($this->compositionId && $this->isReadonly)
            || (filled($this->asyncJobId) && filled($this->draft));
    }

    /**
     * Authorize creation or return the existing draft the user may update from this card.
     */
    private function authorizeDraftWrite(): ?Composition
    {
        if (!$this->compositionId) {
            $this->authorize('createForType', [Composition::class, $this->conclusionType()]);

            return null;
        }

        $composition = $this->record();
        $this->authorize('update', [$composition, $this->patient()]);

        return $composition;
    }

    /**
     * Require a matching encounter author and the choices needed for either draft action.
     *
     * @throws CompositionGuardException|ValidationException
     */
    private function requireDraftAuthor(): string
    {
        $author = $this->authorEmployeeUuid();
        if (!$author) {
            throw new CompositionGuardException(__('compositions.errors.encounter_not_selectable'));
        }

        if (!$this->hasAuthenticationChoice) {
            throw ValidationException::withMessages([
                'form.informWithUuid' => __('compositions.errors.auth_choice_required'),
            ]);
        }

        if (!$this->isReadyToSave) {
            throw new CompositionGuardException(__('compositions.errors.draft_incomplete'));
        }

        return $author;
    }

    /**
     * Another tab may have signed or submitted the document since the review opened.
     * Keep the document visible if the user can still read it.
     */
    private function canSign(Composition $record): bool
    {
        if (Auth::user()->cannot('sign', $record) || !$this->canIssue) {
            Session::flash('error', __('compositions.errors.sign_not_allowed'));

            return false;
        }
        if (Repository::composition()->hasPendingCreation($record, $this->storagePatient())) {
            Session::flash('info', __('compositions.async.pending'));

            return false;
        }

        return true;
    }

    /**
     * The response validator checks the requested IDs. Also match the author, encounter
     * and recipient against the review the clinician opened.
     *
     * @throws CompositionGuardException
     */
    private function assertSigningContext(Composition $record, CompositionData $data, Person|Preperson $patient): void
    {
        if ($data->status !== CompositionStatus::PRELIMINARY) {
            throw new CompositionGuardException(__('compositions.errors.status_changed'));
        }

        $form = $this->compositionForm();
        $matchesEncounter = $record->authorUuid === $this->selectedEncounter['authorUuid']
            && $record->encounterUuid === $form->encounterUuid
            && $record->episodeOfCareUuid === $this->selectedEncounter['episodeUuid'];

        if (!$matchesEncounter || $data->typeCode !== $this->conclusionType()->value
            || $data->author?->value !== $record->authorUuid) {
            throw new CompositionGuardException(__('compositions.errors.created_unreadable'));
        }

        $category = CompositionCategory::tryFrom($data->categoryCode ?? '');
        $focus = $data->sectionFocus?->value ?? $record->implicitReviewFocus($category);
        if (!$focus || $focus !== $record->reviewFocusUuid || $focus !== $form->sectionFocusUuid
            || ($category?->requiresCaregiver() && $focus === $patient->uuid)) {
            throw new CompositionGuardException(__('compositions.errors.created_unreadable'));
        }
    }

    /**
     * Check category restrictions against the selected employee and clinical subject, not the open card.
     * A draft may still be saved while the doctor corrects these details.
     */
    private function assertClinicalContext(Person|Preperson $subject, string $authorUuid): void
    {
        $form = $this->compositionForm();
        $category = CompositionCategory::from($form->category);
        $type = $category->type()->value;
        $author = $this->authors->firstWhere('uuid', $authorUuid);
        if (!$author || !in_array($author->position, $category->allowedAuthorPositions(), true)) {
            throw new CompositionGuardException(__('compositions.errors.author_position'));
        }
        // MC checks the official speciality separately. The optional secondary speciality filter is disabled.
        $specialities = $author->specialities->where('specialityOfficio', true)->pluck('speciality');
        if ($specialities->isNotEmpty() && $specialities->intersect($category->allowedAuthorSpecialities())->isEmpty()) {
            throw new CompositionGuardException(__('compositions.errors.author_speciality'));
        }

        try {
            $encounter = $this->resolveEncounter($form->encounterUuid, refresh: true);
        } catch (ValidationException) {
            throw new CompositionGuardException(__('compositions.errors.invalid_response'));
        }
        if (!$encounter || data_get($encounter, 'performer.identifier.value') !== $authorUuid
            || data_get($encounter, 'episode.identifier.value') !== $this->selectedEncounter['episodeUuid']) {
            throw new CompositionGuardException(__('compositions.errors.encounter_not_selectable'));
        }
        $date = isset($encounter['period']['start'])
            ? CarbonImmutable::parse($encounter['period']['start'], 'UTC')->setTimezone(config('app.timezone'))->startOfDay()
            : null;
        if (!$date || !in_array(data_get($encounter, 'type.coding.0.code'), config("composition.encounter_types.$type"), true)
            || blank(data_get($encounter, 'division.identifier.value'))
            || $date->lt(today()->subDays(config("composition.encounter_days.$type"))) || $date->isFuture()) {
            throw new CompositionGuardException(__('compositions.errors.encounter_restricted', ['days' => config("composition.encounter_days.$type")]));
        }

        if ($subject instanceof Person) {
            $this->assertPatientEligible($subject, $category, 'subject');
        }
        if ($form->sectionFocusUuid !== $subject->uuid) {
            $focus = Person::whereUuid($form->sectionFocusUuid)->first();
            if (!$focus) {
                throw new CompositionGuardException(__('compositions.errors.invalid_caregiver'));
            }
            $this->assertPatientEligible($focus, $category, 'focus');
        }
    }

    /** MC applies age and verification rules to identified people only. */
    private function assertPatientEligible(Person $patient, CompositionCategory $category, string $role): void
    {
        $limits = config("composition.{$role}_age.$category->value");
        $birth = $patient->getRawOriginal('birth_date');
        $age = $birth ? CarbonImmutable::parse($birth)->age : null;
        $female = $category === CompositionCategory::PREGNANCY || ($role === 'focus' && $category === CompositionCategory::LIVE_BIRTH);
        $verification = $patient->getRawOriginal('verification_status');
        if (($limits !== null && ($age === null || $age < $limits[0] || $age > ($limits[1] ?? PHP_INT_MAX)))
            || ($female && $patient->getRawOriginal('gender') !== 'FEMALE')
            || $patient->deathDate || !in_array($verification, config('composition.verification_statuses'), true)) {
            throw new CompositionGuardException(__('compositions.errors.ineligible_' . $role));
        }
    }

}
