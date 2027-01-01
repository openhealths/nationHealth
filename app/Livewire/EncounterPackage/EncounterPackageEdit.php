<?php

declare(strict_types=1);

namespace App\Livewire\EncounterPackage;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\Episode\Status as EpisodeStatus;
use App\Enums\JobStatus;
use App\Enums\Person\EncounterStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\EncounterPackage\Concerns\ManagesEncounterEPrescription;
use App\Livewire\EncounterPackage\Concerns\ManagesEncounterReferrals;
use App\Livewire\EncounterPackage\Concerns\ManagesIncomingReferralCompletion;
use App\Livewire\EncounterPackage\Concerns\ResolvesEncounterStandaloneContext;
use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\ClinicalImpression;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DetectedIssue;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DeviceAssociation;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Immunization;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\MedicalEvents\Sql\Specimen;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use App\Services\MedicalEvents\Fhir;
use App\Traits\HandlesEncounterCancellation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

class EncounterPackageEdit extends EncounterPackageComponent
{
    use HandlesEncounterCancellation;
    use ManagesEncounterEPrescription;
    use ManagesEncounterReferrals;
    use ManagesIncomingReferralCompletion;
    use ResolvesEncounterStandaloneContext;

    #[Locked]
    public int $encounterId;

    #[Locked]
    public string $encounterUuid;

    #[Locked]
    public bool $isReadonly;

    /**
     * Episode type the draft was saved with, which stays as it is, since a new episode is stored along with the draft.
     *
     * @var string
     */
    #[Locked]
    public string $episodeType;

    /**
     * Whether the encounter may be marked as entered in error by the current user.
     *
     * @var bool
     */
    #[Locked]
    public bool $canBeCancelled;

    /**
     * Encounter status, shown in the eHealth status block while the package was never submitted.
     *
     * @var string
     */
    public string $statusLabel;

    /**
     * Whether eHealth accepted the encounter, so records referring to it, as prescriptions or referrals, can be added.
     *
     * @var bool
     */
    #[Locked]
    public bool $isFinished = false;

    /**
     * Episode opened along with the package and stored only locally, so it is created in eHealth on signing.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $draftEpisodeId = null;

    public EncounterCancellationForm $cancellationForm;

    /**
     * Where "add medical conclusion" from this encounter should send the doctor.
     *
     * Primary care always opens МВТН. Outpatient on a preperson prefers МВН when the
     * specialist may issue one, otherwise falls back to МВТН for unidentified patients.
     */
    #[Computed]
    public function createCompositionFromEncounterUrl(): ?string
    {
        if (!$this->isFinished || blank($this->encounterUuid)) {
            return null;
        }

        $query = http_build_query(['encounter' => $this->encounterId]);

        if ($this->prepersonId !== null) {
            if (Auth::user()->cannot('createMedicalEvents', $this->patient())) {
                return null;
            }

            if (Auth::user()->can('createNewborn', Composition::class)) {
                return route('prepersons.compositions.newborn.create', [
                    legalEntity(),
                    'preperson' => $this->prepersonId,
                ]) . '?' . $query;
            }

            if (Auth::user()->can('createTempDisability', Composition::class)) {
                return route('prepersons.compositions.temp-disability.create', [
                    legalEntity(),
                    'preperson' => $this->prepersonId,
                ]) . '?' . $query;
            }

            return null;
        }

        if (!Auth::user()->can('createTempDisability', Composition::class)) {
            return null;
        }

        return route('persons.compositions.temp-disability.create', [
            legalEntity(),
            'person' => $this->personId,
        ]) . '?' . $query;
    }

    public function openDeviceRequest(): void
    {
        abort_unless($this->personId !== null, 403);
        if (Auth::user()->cannot('create', DeviceRequestRequest::class)) {
            Session::flash('error', __('device-requests.policy.perform'));

            return;
        }
        try {
            $service = app(DeviceRequestLifecycleService::class);
            $person = $this->patient();
            $encounter = Repository::deviceRequest()->encounterForPerson($person, $this->encounterUuid);
            $employee = $service->authorizeAction(legalEntity(), 'device_request:write', $encounter->performer?->value);
            $service->encounter($person, $employee, $this->encounterUuid);
            $this->redirectRoute('persons.device-requests.create', ['legalEntity' => legalEntity(), 'person' => $person, 'encounter' => $this->encounterId]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
        }
    }

    public function mount(LegalEntity $legalEntity, Encounter $encounter, ?Person $person = null, ?Preperson $preperson = null): void
    {
        if ($preperson !== null) {
            $this->prepersonId = $preperson->id;
        } else {
            $this->personId = $person->id;
        }

        $this->encounterId = $encounter->id;

        $encounterModel = Encounter::withRelationships()->whereId($this->encounterId)->firstOrFail();
        $this->encounterUuid = $encounterModel->uuid;
        $this->canBeCancelled = Auth::user()->can('cancel', $encounterModel);
        $this->cancelledRecords = Repository::encounter()->cancelledRecordIds($encounterModel->uuid);

        $this->statusLabel = $encounterModel->status->label();
        $this->isFinished = $encounterModel->status === EncounterStatus::FINISHED;

        $referralId = $encounterModel->incomingReferral?->value;

        $incomingReferral = Repository::serviceRequest()->incomingForEncounter($encounterModel);
        if ($encounterModel->status === EncounterStatus::FINISHED && $incomingReferral !== null) {
            $this->referralToRedeemId = $referralId;
            $this->referralSubmissionPending = Repository::serviceRequest()->latestCompletion($incomingReferral)?->status === JobStatus::PENDING->value;
        }

        $this->isReadonly = Auth::user()->cannot('update', $encounterModel);

        $episodeId = $encounterModel->episode?->value ?? '';
        $draftEpisode = Episode::whereUuid($episodeId)->whereStatus(EpisodeStatus::DRAFT)->with('type')->first();

        if ($draftEpisode !== null) {
            $this->draftEpisodeId = $draftEpisode->uuid;
            $this->episodeType = 'new';
            $this->form->episode = array_merge(
                $this->form->episode,
                ['typeCode' => $draftEpisode->type->code, 'name' => $draftEpisode->name],
            );
        } else {
            $this->episodeType = 'existing';
            $this->form->episode = array_merge($this->form->episode, ['id' => $episodeId]);
        }

        $this->initializeComponent(loadEpisodes: !$this->isReadonly);

        $package = Fhir::encounterPackageLoader()->load($encounterModel->toArray());

        $reactionIds = collect($package['observations'])->pluck('reactionOn')->filter()->unique();
        $packageImmunizationIds = collect($package['immunizations'])->pluck('uuid')->filter()->unique();

        if ($reactionIds->diff($packageImmunizationIds)->isNotEmpty()) {
            $this->searchReactionImmunizations();
        }

        $this->form->encounter = $package['encounter'];
        $this->isDischarge = ($package['encounter']['typeCode'] ?? null) === 'discharge';
        $this->conditionForm->conditions = $package['conditions'];
        $this->immunizationForm->immunizations = $package['immunizations'];
        $this->diagnosticReportForm->diagnosticReports = $package['diagnosticReports'];
        $this->observationForm->observations = $package['observations'];
        $this->loadReferencedReactionImmunizations($package['observations']);
        $this->procedureForm->procedures = $package['procedures'];
        $this->deviceDispenseForm->deviceDispenses = $package['deviceDispenses'];
        $this->specimenForm->specimens = $package['specimens'];
        $this->deviceForm->devices = $package['devices'];
        $this->detectedIssueForm->detectedIssues = $package['detectedIssues'];
        $this->deviceAssociationForm->deviceAssociations = $package['deviceAssociations'];
        $this->clinicalImpressionForm->clinicalImpressions = $package['clinicalImpressions'];

        if ($this->isReadonly) {
            $this->loadSelectedReferralsForView([
                ...$package['procedures'],
                ...$package['diagnosticReports'],
            ]);

            $this->loadSelectedDeviceRequestsForView($package['deviceDispenses']);

            $basedOnIds = collect($package['detectedIssues'])
                ->pluck('basedOnId')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $this->previousDetectedIssues = Repository::detectedIssue()
                ->getByUuidsForSelect($this->patient(), $basedOnIds);
        }

        $this->loadIcd10Descriptions(
            collect([...$package['procedures'], ...$package['clinicalImpressions'], ...$package['conditions']])
                ->flatMap(static fn(array $record) => array_merge(
                    $record['reasonReferences'] ?? [],
                    $record['complicationDetails'] ?? [],
                    $record['problems'] ?? [],
                    $record['findings'] ?? [],
                    $record['evidenceDetails'] ?? [],
                ))
                ->concat(
                    collect($package['diagnosticReports'])
                        ->filter(static fn(array $report): bool => !empty($report['conclusionCode']))
                        ->map(static fn(array $report): array => [
                            'codeSystem' => 'eHealth/ICD10_AM/condition_codes',
                            'codeCode' => $report['conclusionCode'],
                        ])
                        ->all(),
                )
                ->concat(
                    collect($package['encounter']['supportingInfo'])
                        ->concat(collect($package['clinicalImpressions'])->flatMap(
                            static fn(array $impression): array => $impression['supportingInfo'] ?? [],
                        )->all())
                        ->map(static fn(array $reference): array => [
                            'codeSystem' => $reference['codeSystem'],
                            'codeCode' => $reference['code'],
                        ])
                        ->all(),
                )
                ->toArray(),
        );

        $this->promptReferralCompletion();
    }

    /**
     * Validate and store the package as a draft.
     *
     * @return void
     */
    public function save(): void
    {
        if ($this->storeDraft() !== null) {
            Session::flash('success', __('encounters.messages.updated'));
        }
    }

    /**
     * Submit encrypted data about person encounter.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if ($this->actionType === 'sign_eprescription') {
            $this->signEncounterEPrescription();

            return;
        }

        if ($this->actionType === 'sign_referral') {
            $this->signEncounterReferral();

            return;
        }

        if ($this->isReadonly) {
            return;
        }

        // The package may have been submitted from another page since this one was opened
        if (Auth::user()->cannot('update', Encounter::findOrFail($this->encounterId))) {
            Session::flash('error', __('encounters.policy.update'));
            $this->showSignatureModal = false;

            return;
        }

        try {
            $validated = $this->form->validate($this->form->signingRules());
        } catch (ValidationException $exception) {
            // The KEP errors render inside the signature modal, so it stays open to show them
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        // Stored without the "draft updated" message, the user is told only how signing and sending ended
        $formattedData = $this->storeDraft();
        if (is_null($formattedData)) {
            return;
        }

        $formattedData['encounter']['status'] = EncounterStatus::FINISHED->value;

        $signedPackage = $this->signPackageContent($formattedData, $validated);
        if ($signedPackage === null) {
            return;
        }

        [$packageContent, $signedContent] = $signedPackage;

        if (isset($formattedData['episode'])) {
            $formattedData['episode']['status'] = EpisodeStatus::ACTIVE->value;

            try {
                EHealth::episode()->create($this->patientUuid, Arr::toSnakeCase($formattedData['episode']));
            } catch (EHealthException|EHealthConnectionException $exception) {
                $exception->handle('Error when create episode');
                $this->showSignatureModal = false;

                return;
            }

            // eHealth accepted the episode; only now promote the local draft
            try {
                Repository::episode()->updateDraft(
                    Episode::whereUuid($this->draftEpisodeId)->firstOrFail(),
                    $formattedData['episode'],
                );
            } catch (Throwable $exception) {
                $this->handleDatabaseErrors($exception, 'Failed to store created episode');
                $this->showSignatureModal = false;

                return;
            }

            // The episode exists in eHealth now, so a retry after a failure below refers to it instead of creating it again
            $this->episodeType = 'existing';
            $this->form->episode = array_merge(
                $this->form->episode,
                ['id' => $this->draftEpisodeId, 'typeCode' => '', 'name' => ''],
            );
            $this->draftEpisodeId = null;
        }

        $this->showSignatureModal = false;

        try {
            $this->submitPackage(Encounter::findOrFail($this->encounterId), $packageContent, $signedContent);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while submitting encounter');

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while tracking encounter submission');

            return;
        }

        $this->redirectRoute(
            $this->prepersonId !== null ? 'prepersons.encounters.package.show' : 'persons.encounters.package.show',
            $this->prepersonId !== null
                ? [legalEntity(), 'preperson' => $this->prepersonId, 'encounter' => $this->encounterId]
                : [legalEntity(), 'person' => $this->personId, 'encounter' => $this->encounterId],
            navigate: true,
        );
    }

    /**
     * Ask for the reason the whole package is being marked as entered in error, dropping whatever records
     * were picked before, so that the encounter itself is the one being cancelled.
     *
     * @return void
     */
    public function openPackageCancellation(): void
    {
        $this->selectedRecords = self::NO_RECORDS_SELECTED;

        $this->openEncounterCancellation($this->encounterUuid);
    }

    /**
     * Ask for the reason the picked records are being marked as entered in error.
     *
     * @return void
     */
    public function openRecordsCancellation(): void
    {
        if ($this->selectedCancellationRecords() === []) {
            Session::flash('error', __('encounters.messages.cancel_records_not_picked'));

            return;
        }

        $this->openEncounterCancellation($this->encounterUuid);
    }

    /**
     * Validate the package and store it as a draft. Returns the package to sign, or null when it was not stored.
     *
     * @return array|null
     */
    protected function storeDraft(): ?array
    {
        if ($this->isReadonly) {
            return null;
        }

        // The package may have been submitted from another page since this one was opened
        if (Auth::user()->cannot('update', Encounter::findOrFail($this->encounterId))) {
            Session::flash('error', __('encounters.policy.update'));

            return null;
        }

        try {
            $this->syncEncounterParticipants();
            $this->refreshDeviceRequestQuantities();
            // Validating from the component runs every form of the package and collects their errors in one pass
            $validated = $this->validate();
            $this->resolveAllReferrals($validated);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());
            $this->dispatch('scroll-to-error');

            return null;
        }

        try {
            $this->syncReferencedRecords();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting the records the package refers to');

            return null;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store the records the package refers to');

            return null;
        }

        try {
            $this->syncSelectedEpisode($validated['episode']['id'] ?? null);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting the selected episode');

            return null;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store the selected episode');

            return null;
        }

        $encounter = Encounter::withRelationships()->whereId($this->encounterId)->firstOrFail()->toArray();
        $uuids = [
            'encounter' => $encounter['uuid'],
            'visit' => data_get($encounter, 'visit.identifier.value'),
            'employee' => Auth::user()->getEncounterWriterEmployee($validated['encounter']['classCode'])->uuid,
            'episode' => $this->episodeType === 'new' ? $this->draftEpisodeId : $validated['episode']['id'],
        ];

        $fhirEpisode = $this->episodeType === 'new' && $this->draftEpisodeId !== null
            ? Fhir::episode()->toFhir(
                $validated['episode'],
                $uuids,
                $validated['encounter']['periodDate'],
                $validated['encounter']['periodStart'],
                EpisodeStatus::DRAFT,
            )
            : null;

        $fhir = Fhir::encounterPackage()->toFhir($validated, $uuids);
        $fhirEncounter = $fhir['encounter'];
        $fhirEncounter['status'] = EncounterStatus::DRAFT->value;
        $fhirConditions = $fhir['conditions'];
        $fhirImmunizations = $fhir['immunizations'];
        $fhirDiagnosticReports = $fhir['diagnosticReports'];
        $fhirObservations = $fhir['observations'];
        $fhirProcedures = $fhir['procedures'];
        $fhirDeviceDispenses = $fhir['deviceDispenses'];
        $fhirDevices = $fhir['devices'];
        $fhirDeviceAssociations = $fhir['deviceAssociations'];
        $fhirDetectedIssues = $fhir['detectedIssues'];
        $fhirClinicalImpressions = $fhir['clinicalImpressions'];

        try {
            // The package is stored as a whole, so a failing section leaves none of the others changed
            DB::transaction(function () use ($fhir, $fhirEpisode, $fhirEncounter, $uuids): void {
                $this->storePackageElectronicReferralsIfMissing();
                $this->deleteRemovedDraftRecords($uuids['encounter'], $fhir);

                if ($fhirEpisode !== null) {
                    Repository::episode()->updateDraft(Episode::whereUuid($this->draftEpisodeId)->firstOrFail(), $fhirEpisode);
                }

                Repository::encounter()->sync($this->patient(), [$this->fhirToSync($fhirEncounter)]);
                Repository::condition()->sync($this->patient(), array_map($this->fhirToSync(...), $fhir['conditions']));
                Repository::immunization()->sync($this->patient(), array_map($this->fhirToSync(...), $fhir['immunizations']));
                Repository::diagnosticReport()->sync(
                    $this->patient(),
                    array_map($this->fhirToSync(...), $fhir['diagnosticReports']),
                );
                Repository::observation()->sync(
                    $this->patient(),
                    array_map($this->fhirToSync(...), $fhir['observations']),
                    $uuids['encounter'],
                );
                Repository::procedure()->sync($this->patient(), array_map($this->fhirToSync(...), $fhir['procedures']));
                Repository::device()->sync($this->patient(), array_map($this->fhirToSync(...), $fhir['devices']));
                Repository::deviceAssociation()->sync(
                    $this->patient(),
                    array_map($this->fhirToSync(...), $fhir['deviceAssociations']),
                );
                Repository::detectedIssue()->sync(
                    $this->patient(),
                    array_map($this->fhirToSync(...), $fhir['detectedIssues']),
                );
                Repository::deviceDispense()->sync(
                    $this->patient(),
                    array_map(
                        fn(array $deviceDispense): array => array_merge(
                            [
                                'report_origin' => null,
                                'external_provider' => null,
                            ],
                            $this->fhirToSync($deviceDispense),
                        ),
                        $fhir['deviceDispenses'],
                    ),
                );
                Repository::specimen()->sync($this->patient(), array_map($this->fhirToSync(...), $fhir['specimens']));
                Repository::clinicalImpression()->sync(
                    $this->patient(),
                    array_map($this->fhirToSync(...), $fhir['clinicalImpressions']),
                );
            });
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to sync encounter package data');

            return null;
        }

        // Sections with no records stay out of the package, the same way the creation flow signs it
        return array_filter([
            'encounter' => $fhirEncounter,
            'episode' => $fhirEpisode,
            'conditions' => $fhirConditions,
            'immunizations' => $fhirImmunizations,
            'diagnosticReports' => $fhirDiagnosticReports,
            'observations' => $fhirObservations,
            'procedures' => $fhirProcedures,
            'deviceDispenses' => $fhirDeviceDispenses,
            'specimens' => $fhir['specimens'],
            'devices' => $fhirDevices,
            'deviceAssociations' => $fhirDeviceAssociations,
            'detectedIssues' => $fhirDetectedIssues,
            'clinicalImpressions' => $fhirClinicalImpressions,
        ]);
    }

    /**
     * @inheritDoc
     */
    protected function encounterCancellationForm(): EncounterCancellationForm
    {
        return $this->cancellationForm;
    }

    /**
     * @inheritDoc
     */
    protected function selectedCancellationRecords(): array
    {
        // The picks arrive from the browser, so only known sections holding record ids survive
        return collect($this->selectedRecords)
            ->intersectByKeys(self::NO_RECORDS_SELECTED)
            ->map(static fn(mixed $recordIds): array => array_filter((array) $recordIds, 'is_string'))
            ->filter()
            ->all();
    }

    /**
     * @inheritDoc
     */
    protected function afterEncounterCancelled(): void
    {
        // Cancelled records leave the encounter itself alive, so the page reloads to show them as they now are
        if ($this->selectedCancellationRecords() !== []) {
            $this->redirectRoute(
                $this->prepersonId !== null ? 'prepersons.encounters.package.show' : 'persons.encounters.package.show',
                $this->prepersonId !== null
                    ? [legalEntity(), 'preperson' => $this->prepersonId, 'encounter' => $this->encounterId]
                    : [legalEntity(), $this->personId, $this->encounterId],
                navigate: true,
            );

            return;
        }

        if ($this->prepersonId !== null) {
            $this->redirectRoute(
                'prepersons.encounters.index',
                [legalEntity(), 'preperson' => $this->prepersonId],
                navigate: true,
            );

            return;
        }

        $this->redirectRoute('persons.encounters.index', [legalEntity(), $this->personId], navigate: true);
    }

    /**
     * Rename 'id' to 'uuid' and convert keys to snake_case for sync methods.
     *
     * @param  array  $fhirItem
     * @return array
     */
    private function fhirToSync(array $fhirItem): array
    {
        return Arr::toSnakeCase(
            collect($fhirItem)->put('uuid', $fhirItem['id'])->forget(['id'])->all(),
        );
    }

    private function loadSelectedDeviceRequestsForView(array $records): void
    {
        if ($this->personId === null) {
            return;
        }

        $uuids = collect($records)
            ->pluck('basedOnId')
            ->filter(static fn(mixed $uuid): bool => is_string($uuid) && Str::isUuid($uuid))
            ->unique()
            ->values()
            ->all();

        if ($uuids === []) {
            return;
        }

        $this->savedDeviceRequestNumbers = Repository::deviceRequest()
            ->requestNumbersByUuids($this->personId, $uuids);

        if ($this->patientUuid === null) {
            return;
        }

        foreach ($uuids as $uuid) {
            if (filled($this->savedDeviceRequestNumbers[$uuid] ?? null)) {
                continue;
            }

            try {
                $request = EHealth::deviceRequest()
                    ->getById($this->patientUuid, $uuid)
                    ->getData();

                if (filled($request['requisition'] ?? null)) {
                    $this->savedDeviceRequestNumbers[$uuid] = $request['requisition'];
                }
            } catch (EHealthException|EHealthConnectionException $exception) {
                Log::warning('Unable to load saved Device Request number', [
                    'exceptionType' => $exception::class,
                ]);
            }
        }
    }

    /**
     * Drop the records of the draft package the user removed from the form, together with every row they refer to,
     * so that only the submitted ones stay stored. The draft never reached eHealth, so none of these records exists there.
     *
     * @param  string  $encounterUuid
     * @param  array  $fhir  Package sections keyed as Fhir::encounterPackage()->toFhir() returns them
     * @return void
     */
    private function deleteRemovedDraftRecords(string $encounterUuid, array $fhir): void
    {
        $patient = $this->patient();

        $queries = [
            'conditions' => Condition::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'immunizations' => Immunization::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'diagnosticReports' => DiagnosticReport::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'observations' => Observation::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'procedures' => Procedure::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'devices' => Device::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'deviceAssociations' => DeviceAssociation::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'detectedIssues' => DetectedIssue::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'deviceDispenses' => DeviceDispense::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'specimens' => Specimen::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
            'clinicalImpressions' => ClinicalImpression::forPatient($patient)->forEncounter($encounterUuid)->withAllRelations(),
        ];

        $removedRecords = collect($queries)
            ->map(static fn(Builder $query, string $section): Collection => $query
                ->whereNotIn('uuid', array_column($fhir[$section], 'id'))
                ->get())
            ->collapse();

        Repository::encounter()->deleteWithLoadedRows($removedRecords);
    }
}
