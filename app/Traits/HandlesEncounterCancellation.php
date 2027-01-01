<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Fhir;
use App\Services\MedicalEvents\FhirResource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

use Throwable;

/**
 * Marking an encounter and everything recorded alongside it as entered in error. The reason and the explanation
 * are collected by the cancellation form, while the signing credentials are taken from the form the page signs
 * with, since that is the one the signature modal is bound to.
 */
trait HandlesEncounterCancellation
{
    public bool $showCancellationModal = false;

    public bool $showSignatureModal = false;

    public ?string $actionType = null;

    /**
     * Package section and eHealth ID of the single record being marked as entered in error, set when the
     * cancellation was opened for one record rather than for the encounter as a whole.
     *
     * @var string
     */
    #[Locked]
    public string $cancellingRecordSection = '';

    #[Locked]
    public string $cancellingRecordId = '';

    /**
     * The form holding the reason and the explanation of the cancellation.
     *
     * @return EncounterCancellationForm
     */
    abstract protected function encounterCancellationForm(): EncounterCancellationForm;

    /**
     * Where the page goes once the cancellation has been sent.
     *
     * @return void
     */
    abstract protected function afterEncounterCancelled(): void;

    /**
     * Records picked for cancellation, keyed by package section. While it stays empty the whole package,
     * with the encounter itself, is the one being marked as entered in error.
     *
     * @return array
     */
    protected function selectedCancellationRecords(): array
    {
        return $this->cancellingRecordId === ''
            ? []
            : [$this->cancellingRecordSection => [$this->cancellingRecordId]];
    }

    /**
     * Status reasons for individual records, keyed by the encounter package section.
     *
     * @return array
     */
    protected function selectedCancellationStatusReasons(): array
    {
        return [];
    }

    /**
     * Ask for the reason a single record of an encounter package is being marked as entered in error. Most of
     * these records have no method of their own in eHealth, so they travel as part of the package of the
     * encounter they were recorded in, which is the one the cancellation is opened for.
     *
     * @param  string  $section  Package section the record belongs to, e.g. `observations`
     * @param  string  $recordId  eHealth ID of the record
     * @return void
     */
    public function openRecordCancellation(string $section, string $recordId): void
    {
        $encounterId = Repository::encounter()->encounterIdOfRecord($section, $recordId, $this->patient());

        if ($encounterId === null) {
            Session::flash('error', __('encounters.messages.record_not_found_in_db'));

            return;
        }

        $this->openEncounterCancellation($encounterId);

        // The encounter may turn out to be missing or out of reach, and then there is no cancellation to scope
        if (!$this->showCancellationModal) {
            return;
        }

        $this->cancellingRecordSection = $section;
        $this->cancellingRecordId = $recordId;
    }

    /**
     * Ask for the reason the encounter and everything recorded alongside it are being marked as entered in error.
     *
     * @param  string  $id  eHealth ID of the encounter
     * @return void
     */
    public function openEncounterCancellation(string $id): void
    {
        $encounter = $this->findEncounter($id);

        if ($encounter === null) {
            return;
        }

        if (Auth::user()->cannot('cancel', $encounter)) {
            Session::flash('error', __('encounters.policy.cancel'));

            return;
        }

        if (!$this->isReadyForCancellation($encounter)) {
            return;
        }

        $this->resetCancellationState();

        // Opening the cancellation of an encounter drops the scope of whatever single record was opened before
        $this->cancellingRecordSection = '';
        $this->cancellingRecordId = '';

        $this->encounterCancellationForm()->cancellingId = $encounter->uuid;
        $this->showCancellationModal = true;
    }

    /**
     * Drop the reason collected so far and leave the cancellation behind.
     *
     * @return void
     */
    public function closeEncounterCancellationModal(): void
    {
        $this->resetCancellationState();
    }

    /**
     * Hand the collected reason over to the signing step.
     *
     * @return void
     */
    public function proceedToSignature(): void
    {
        $encounter = $this->findEncounter($this->encounterCancellationForm()->cancellingId);

        if ($encounter === null) {
            return;
        }

        if (Auth::user()->cannot('cancel', $encounter)) {
            Session::flash('error', __('encounters.policy.cancel'));

            return;
        }

        try {
            $this->encounterCancellationForm()->validate($this->encounterCancellationForm()->cancellationRules());
        } catch (ValidationException $exception) {
            $this->showCancellationModal = true;
            $this->showSignatureModal = false;

            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->showCancellationModal = false;
        $this->actionType = 'cancel_encounter';
        $this->showSignatureModal = true;
    }

    /**
     * Sign the encounter package, send it to eHealth as entered in error and follow the job it is processed with.
     * The records keep their statuses until the job is processed, so a rejected cancellation leaves them as they were.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function cancelSelectedEncounter(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if ($this->actionType !== 'cancel_encounter') {
            return;
        }

        try {
            $validated = [
                ...$this->encounterCancellationForm()->validate(
                    $this->encounterCancellationForm()->cancellationRules(),
                ),
                ...$this->form->validate($this->form->signingRules()),
            ];
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $encounter = $this->findEncounter($this->encounterCancellationForm()->cancellingId);

        if ($encounter === null) {
            return;
        }

        if (Auth::user()->cannot('cancel', $encounter)) {
            Session::flash('error', __('encounters.policy.cancel'));

            return;
        }

        if (!$this->isReadyForCancellation($encounter)) {
            return;
        }

        $selectedRecords = Repository::encounter()->withWholeDeviceGroup(
            $encounter->uuid,
            $this->selectedCancellationRecords(),
        );

        $isDeviceGroupPicked = !empty($selectedRecords['devices'])
            || !empty($selectedRecords['deviceAssociations'])
            || !empty($selectedRecords['detectedIssues']);

        if ($isDeviceGroupPicked && Auth::user()->cannot('cancel', Device::class)) {
            Session::flash('error', __('devices.policy.cancel'));

            return;
        }

        try {
            $package = $selectedRecords === []
                ? $this->buildCancellationPackage(
                    $encounter,
                    $validated['cancellationReason'],
                    $validated['explanatoryLetter'],
                )
                : $this->buildRecordCancellationPackage(
                    $encounter,
                    $selectedRecords,
                    $validated['cancellationReason'],
                    $validated['explanatoryLetter'],
                );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while building encounter cancellation package',
                __('encounters.messages.cancel_package_prepare_error'),
            );

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                $package,
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            // Signing fields are kept, so after a failed signature the KNEDP and key do not have to be chosen again
            $exception->handle('Error while signing encounter cancellation package');

            return;
        }

        try {
            // Stored with everything the records get once the job is processed, since the form is gone by then
            $submission = RemoteEHealthLinksProcessing::startSubmission($encounter, [
                'cancellation' => [
                    'reason' => FhirResource::make()
                        ->coding('eHealth/cancellation_reasons', $validated['cancellationReason'])
                        ->toCodeableConcept(
                            data_get(
                                $this->dictionaries,
                                'eHealth/cancellation_reasons.' . $validated['cancellationReason'],
                                '',
                            ),
                        ),
                    'explanatoryLetter' => $validated['explanatoryLetter'],
                    'records' => $selectedRecords,
                    'statusReasons' => $this->selectedCancellationStatusReasons(),
                ],
            ]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while starting encounter cancellation');

            return;
        }

        try {
            $response = EHealth::encounter()->cancel($this->patient()->uuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64',
            ]);
        } catch (EHealthException|EHealthConnectionException $exception) {
            if ($exception->isOutcomeUnknown()) {
                // The request may have been accepted, so the encounter stays locked until a sync shows the result
                $exception->handle('Error while sending encounter cancellation package', __('encounters.messages.cancel_unconfirmed'));
                $this->resetCancellationState();

                return;
            }

            $exception->handle('Error while sending encounter cancellation package');
            $submission->markAsFailed();

            return;
        }

        // The request is received already, so the encounter stays locked against another cancellation until its result is known
        try {
            RemoteEHealthLinksProcessing::track($submission, $response->validate());

            Session::flash('success', __($selectedRecords === []
                ? 'encounters.messages.cancel_request_sent'
                : 'encounters.messages.records_cancel_request_sent'));
        } catch (Throwable $exception) {
            Log::channel('e_health_errors')->error('Encounter cancellation is not tracked', [
                'encounterId' => $encounter->id,
                'statusCode' => $response->getStatusCode(),
                'exception' => $exception->getMessage(),
            ]);
            Session::flash('warning', __('encounters.messages.cancel_unconfirmed'));
        }

        $this->resetCancellationState();

        $this->afterEncounterCancelled();
    }

    /**
     * Get the locally stored encounter by its eHealth ID.
     *
     * @param  string  $id  eHealth ID of the encounter
     * @return Encounter|null
     */
    private function findEncounter(string $id): ?Encounter
    {
        $encounter = Encounter::forPatient($this->patient())->whereUuid($id)->first();

        if ($encounter === null) {
            Session::flash('error', __('encounters.messages.not_found_in_db'));
        }

        return $encounter;
    }

    /**
     * Tell why the cancellation would be refused before the user fills it in and signs it: the previous one is still
     * being processed, or the patient has died and the encounter started too long ago.
     *
     * @param  Encounter  $encounter
     * @return bool
     */
    private function isReadyForCancellation(Encounter $encounter): bool
    {
        if (Repository::encounter()->hasPendingCancellation($encounter)) {
            Session::flash('warning', __('encounters.messages.cancel_pending'));

            return false;
        }

        $startDate = $encounter->period?->start;

        if ($this->patient()->deathDate === null || $startDate === null) {
            return true;
        }

        $minStartDate = CarbonImmutable::today()->subDays(config('ehealth.encounter.max_days_passed'));

        if (CarbonImmutable::parse($startDate)->isBefore($minStartDate)) {
            Session::flash('error', __('medical-events.api_errors.encounter_cancel_period_expired'));

            return false;
        }

        return true;
    }

    /**
     * Rebuild the encounter package out of the local database and turn it into the one that cancels every
     * record in it. Going back through the builder that created the package is what keeps the signed content
     * equal to the content eHealth stored, which it compares the signature against.
     *
     * @param  Encounter  $encounter
     * @param  string  $cancellationReason
     * @param  string  $explanatoryLetter
     * @return array
     */
    private function buildCancellationPackage(
        Encounter $encounter,
        string $cancellationReason,
        string $explanatoryLetter,
    ): array {
        return Fhir::encounter()->toCancellationPackage(
            $this->rebuildEncounterPackage($encounter),
            $cancellationReason,
            $explanatoryLetter,
            data_get($this->dictionaries, 'eHealth/cancellation_reasons.' . $cancellationReason),
        );
    }

    /**
     * Rebuild the encounter package and turn it into the one that marks the given records of it as entered in
     * error, leaving the encounter itself and every record left out as they are.
     *
     * @param  Encounter  $encounter
     * @param  array  $recordIds  eHealth IDs of the records to mark, keyed by package section
     * @param  string  $cancellationReason
     * @param  string  $explanatoryLetter
     * @return array
     */
    private function buildRecordCancellationPackage(
        Encounter $encounter,
        array $recordIds,
        string $cancellationReason,
        string $explanatoryLetter,
    ): array {
        return Fhir::encounter()->toRecordCancellationPackage(
            $this->rebuildEncounterPackage($encounter),
            $encounter->status->value,
            $recordIds,
            $cancellationReason,
            $explanatoryLetter,
            data_get($this->dictionaries, 'eHealth/cancellation_reasons.' . $cancellationReason),
            $this->selectedCancellationStatusReasons(),
        );
    }

    /**
     * Rebuild the package out of the local database. Going back through the builder that created it is what
     * keeps the signed content equal to the content eHealth stored, which it compares the signature against.
     *
     * @param  Encounter  $encounter
     * @return array
     */
    private function rebuildEncounterPackage(Encounter $encounter): array
    {
        $storedEncounter = Encounter::withRelationships()->whereId($encounter->id)->firstOrFail()->toArray();

        // The employee comes from the record, not from whoever is cancelling, so that the performer stays as signed
        $uuids = [
            'encounter' => $encounter->uuid,
            'visit' => data_get($storedEncounter, 'visit.identifier.value'),
            'employee' => data_get($storedEncounter, 'performer.identifier.value'),
            'episode' => data_get($storedEncounter, 'episode.identifier.value'),
        ];

        return Fhir::encounterPackage()->toFhir(
            Fhir::encounterPackageLoader()->load($storedEncounter),
            $uuids,
        );
    }

    /**
     * Close both steps of the cancellation and forget everything collected along the way.
     *
     * @return void
     */
    private function resetCancellationState(): void
    {
        $this->showCancellationModal = false;
        $this->showSignatureModal = false;
        $this->actionType = null;
        $this->encounterCancellationForm()->resetCancellationFields();

        $this->resetErrorBag();
        $this->resetValidation();
    }
}
