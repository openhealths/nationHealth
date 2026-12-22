<?php

declare(strict_types=1);

namespace App\Livewire\EncounterPackage\Concerns;

use App\Classes\eHealth\EHealth;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\MedicalEvents\ReferralQualificationException;
use App\Livewire\Referral\Forms\TakeIntoWorkForm;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Mappers\ServiceRequestMapper;
use App\Services\MedicalEvents\ReferralRequestLifecycleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use RuntimeException;
use Throwable;

/**
 * Select the incoming referral before signing an encounter package.
 * The component keeps its existing Livewire actions; repositories and the lifecycle own persistence and ESOZ mutations.
 */
trait ManagesIncomingReferralSelection
{
    /**
     * UUID of the electronic referral already taken into work at selection time.
     * Keeps qualify/process off the KEP signing path.
     */
    public ?string $preparedElectronicReferralUuid = null;

    /** Server-confirmed UUID; browser state must never authorize signing. */
    #[Locked]
    public ?string $confirmedElectronicReferralUuid = null;

    /** Accepted Use receipt that still needs a final ESOZ result. */
    #[Locked]
    public ?string $pendingElectronicReferralUuid = null;

    /** Program confirmation of the referral which is about to be taken into work. */
    public TakeIntoWorkForm $takeIntoWorkForm;

    public bool $showTakeIntoWorkModal = false;

    /**
     * Called when the doctor picks an electronic referral from the dropdown.
     * A referral not yet taken into work first opens the program window and returns "program".
     * Qualify and Use run before signing, so signing the encounter stays on Cipher only.
     */
    public function selectElectronicReferral(string $referralUuid, ReferralRequestLifecycleService $lifecycle): bool|string
    {
        if (Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return false;
        }
        $this->resetIncomingReferralSelection();

        $referralUuid = trim($referralUuid);
        if ($referralUuid === '' || !Str::isUuid($referralUuid)) {
            return false;
        }

        $referral = collect($this->availableReferrals)->firstWhere('id', $referralUuid);
        if ($referral === null) {
            Session::flash('error', __('encounters.messages.referral_not_found'));

            return false;
        }

        $this->selectedReferralUuid = $referralUuid;
        $this->form->encounter['referralType'] = 'electronic';
        $this->form->encounter['referralNumber'] = (string) ($referral['requisition'] ?? $referralUuid);

        $local = Repository::serviceRequest()->findByUuid($referralUuid);

        // The program is confirmed before Use Service Request, so a referral already sent to it needs no window
        if ($local !== null && (int) $local->personId === $this->personId
            && !Repository::serviceRequest()->canComplete($local)
            && Repository::serviceRequest()->latestCompletion($local, 'service_request:use')?->status !== JobStatus::PENDING->value) {
            $this->takeIntoWorkForm->fillFromReferral(['id' => $referralUuid, 'program' => ['identifier' => ['value' => $local->programId]]]);
            $this->showTakeIntoWorkModal = true;

            return 'program';
        }

        return $this->takeReferralIntoWork($lifecycle, $referralUuid);
    }

    /**
     * Resolve a pasted requisition in ESOZ, then select its only matching patient referral.
     * A requisition can identify several documents, so ambiguous matches remain available for an explicit choice.
     */
    public function selectElectronicReferralByNumber(string $number, ReferralRequestLifecycleService $lifecycle): bool|string
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)
            || Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return false;
        }

        $this->resetIncomingReferralSelection();
        $cleanNumber = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $number) ?? '');
        $this->form->encounter['referralType'] = 'electronic';
        $this->form->encounter['referralNumber'] = implode('-', str_split($cleanNumber, 4));

        if ($cleanNumber === '' || strlen($cleanNumber) > 16 || $this->personId === null) {
            $this->addError('form.encounter.referralNumber', __('encounters.messages.referral_number_invalid'));

            return false;
        }

        try {
            $patient = Repository::serviceRequest()->person($this->personId);
            if ($patient === null || $patient->uuid !== $this->patientUuid) {
                throw new RuntimeException(__('encounters.messages.referral_not_found'));
            }
            $results = $this->searchIncomingReferralMatches($cleanNumber);
            $this->importIncomingReferralMatches($results, $patient);
            $this->refreshIncomingReferralOptions($results);

            if (count($this->availableReferrals) === 1) {
                return $this->selectElectronicReferral($this->availableReferrals[0]['id'], $lifecycle);
            }
            if ($this->availableReferrals !== []) {
                Session::flash('info', __('encounters.messages.referral_number_multiple'));

                return false;
            }
            $this->addError('form.encounter.referralNumber', __('encounters.messages.referral_not_found'));
            Session::flash('error', __('encounters.messages.referral_not_found'));
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('form.encounter.referralNumber', __('errors.ehealth.messages.electronic_referral_search_failed'));
            Session::flash('error', __('errors.ehealth.messages.electronic_referral_search_failed'));
        }

        return false;
    }

    /** Confirm an accepted Use request without submitting the mutation a second time. */
    public function checkElectronicReferralPreparation(ReferralRequestLifecycleService $lifecycle): bool|string
    {
        if (Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return false;
        }

        $uuid = $this->pendingElectronicReferralUuid;
        if ($uuid === null) {
            return false;
        }

        try {
            $record = Repository::serviceRequest()->findByUuid($uuid);
            if ($record === null || (int) $record->personId !== $this->personId) {
                throw new RuntimeException(__('encounters.messages.referral_not_found'));
            }
            $result = $lifecycle->checkCompletion($record, 'service_request:use');
            if ($result['submissionPending'] ?? false) {
                return 'pending';
            }
            if (!Repository::serviceRequest()->canComplete($record->fresh())) {
                throw new RuntimeException(__('encounters.messages.referral_selection_required'));
            }
            $this->confirmedElectronicReferralUuid = $uuid;
            $this->preparedElectronicReferralUuid = $uuid;
            $this->pendingElectronicReferralUuid = null;
            $this->resetValidation('form.encounter.referralNumber');
            Session::flash('success', __('encounters.referral_selected'));

            return true;
        } catch (Throwable $exception) {
            $this->pendingElectronicReferralUuid = null;
            $this->selectedReferralUuid = null;
            report($exception);
            $message = $exception instanceof EHealthValidationException
                ? $exception->getFormattedMessage()
                : $exception->getMessage();
            $this->addError('form.encounter.referralNumber', $message);
            Session::flash('error', __('encounters.messages.referral_use_failed', ['message' => $message]));

            return false;
        }
    }

    /**
     * Take the picked referral into work under the program confirmed in the window.
     *
     * @param  ReferralRequestLifecycleService  $lifecycle
     * @return void
     */
    public function takeSelectedReferralIntoWork(ReferralRequestLifecycleService $lifecycle): void
    {
        if (Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return;
        }

        $referralUuid = $this->takeIntoWorkForm->referralUuid;

        if ($referralUuid === null) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->takeIntoWorkForm->validate($this->takeIntoWorkForm->rulesForTakingIntoWork());

        $result = $this->takeReferralIntoWork($lifecycle, $referralUuid, $this->takeIntoWorkForm->programId);

        // A refused program keeps the window open
        if ($result !== 'program') {
            $this->showTakeIntoWorkModal = false;
        }

        if ($result === true) {
            Session::flash('success', __('referrals.messages.taken_into_work'));
        }
    }

    /**
     * Send the picked referral to eHealth and record the outcome of the selection.
     *
     * @param  ReferralRequestLifecycleService  $lifecycle
     * @param  string  $referralUuid
     * @param  string  $programId  Program confirmed in the window, empty to keep the program of the referral
     * @return bool|string
     */
    protected function takeReferralIntoWork(ReferralRequestLifecycleService $lifecycle, string $referralUuid, string $programId = ''): bool|string
    {
        try {
            if (!$this->ensureReferralTakenIntoWork($lifecycle, $referralUuid, $programId)) {
                $this->pendingElectronicReferralUuid = $referralUuid;
                Session::flash('info', __('encounters.messages.referral_use_pending'));

                return 'pending';
            }
            $this->preparedElectronicReferralUuid = $referralUuid;
            $this->confirmedElectronicReferralUuid = $referralUuid;

            return true;
        } catch (Throwable $exception) {
            report($exception);

            // eHealth refused the chosen program, another one can be chosen in the open window
            if ($exception instanceof ReferralQualificationException && $this->showTakeIntoWorkModal) {
                $this->addError('takeIntoWorkForm.programId', $exception->getMessage());
                Session::flash('error', $exception->getMessage());

                return 'program';
            }

            $this->preparedElectronicReferralUuid = null;
            $this->selectedReferralUuid = null;
            $message = $exception instanceof EHealthValidationException
                ? $exception->getFormattedMessage()
                : $exception->getMessage();
            $this->addError('form.encounter.referralNumber', $message);
            Session::flash(
                'error',
                __('encounters.messages.referral_use_failed', ['message' => $message]),
            );

            return false;
        }
    }

    /** Clear the previous choice before resolving a different referral, including its pending receipt. */
    private function resetIncomingReferralSelection(): void
    {
        $this->preparedElectronicReferralUuid = null;
        $this->confirmedElectronicReferralUuid = null;
        $this->pendingElectronicReferralUuid = null;
        $this->selectedReferralUuid = null;
        $this->showTakeIntoWorkModal = false;
        $this->resetValidation(['form.encounter.referralNumber', 'takeIntoWorkForm.programId']);
    }

    /** Read every requisition page and keep only usable matches for the locked patient context. */
    private function searchIncomingReferralMatches(string $cleanNumber): array
    {
        $results = [];
        $page = 1;
        do {
            $response = EHealth::serviceRequest()->searchForServiceRequestsByParams([
                'requisition' => $this->form->encounter['referralNumber'],
                'status' => 'active', 'page' => $page, 'page_size' => 100,
            ]);
            foreach ($response->validate() as $referral) {
                if (data_get($referral, 'subject.identifier.value') === $this->patientUuid
                    && ($referral['status'] ?? '') === 'active'
                    && ($referral['program_processing_status'] ?? '') !== 'completed'
                    && strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $referral['requisition'] ?? '') ?? '') === $cleanNumber) {
                    $results[$referral['id']] = $referral;
                }
            }
            $page++;
        } while ($response->isNotLast());

        return $results;
    }

    /** Validate complete snapshots before import; the repository preserves any pending local operation. */
    private function importIncomingReferralMatches(array $results, Person $patient): void
    {
        foreach (array_keys($results) as $uuid) {
            $details = EHealth::serviceRequest()->getById($this->patientUuid, $uuid)->validate();
            $resource = (new ServiceRequestMapper())->normalize($details);
            if (($resource['id'] ?? '') !== $uuid
                || data_get($resource, 'subject.identifier.value') !== $this->patientUuid) {
                throw new RuntimeException(__('encounters.messages.referral_not_found'));
            }
            Repository::serviceRequest()->importPatientResource($resource, $patient);
        }
    }

    /** Refresh the dropdown while retaining ESOZ initials and full age for the requisition's matches. */
    private function refreshIncomingReferralOptions(array $results): void
    {
        $this->referralsLoaded = false;
        $this->loadAvailableReferrals();
        $this->availableReferrals = collect($this->availableReferrals)
            ->filter(static fn(array $referral): bool => isset($results[$referral['id']]))
            ->map(static function (array $referral) use ($results): array {
                $identity = $results[$referral['id']]['identity'] ?? [];
                $referral['identity'] = trim(implode(' ', array_filter([
                    $identity['last_name'] ?? '',
                    filled($identity['first_name'] ?? null) ? Str::substr($identity['first_name'], 0, 1) . '.' : '',
                    filled($identity['second_name'] ?? null) ? Str::substr($identity['second_name'], 0, 1) . '.' : '',
                    isset($identity['age']) ? __('encounters.referral_patient_age', ['age' => $identity['age']]) : '',
                ])));

                return $referral;
            })->values()->all();
    }

    /**
     * Take an active electronic referral into work (eHealth use / qualify).
     * The lifecycle verifies current eHealth processing status and executor.
     */
    private function ensureReferralTakenIntoWork(ReferralRequestLifecycleService $service, string $referralUuid, string $programId): bool
    {
        $local = Repository::serviceRequest()->findByUuid($referralUuid);
        if ($local === null || (int) $local->personId !== $this->personId) {
            throw new RuntimeException(__('Направлення не належить поточному пацієнту.'));
        }

        if (Repository::serviceRequest()->latestCompletion($local, 'service_request:use')?->status === JobStatus::PENDING->value) {
            return false;
        }

        $employee = Auth::user()?->employees()
            ->where('legal_entity_id', legalEntity()->id)
            ->first();

        if ($employee === null) {
            throw new RuntimeException(__('Не знайдено співробітника для взяття направлення в роботу.'));
        }

        $payload = $programId !== '' ? ['program_id' => $programId] : [];
        $response = $service->takeIntoWork($referralUuid, $employee, $this->patientUuid ?: null, $payload);

        return !($response['submissionPending'] ?? false);
    }

    /** Resolve package references through the parent and require confirmed Use before KEP signing. */
    protected function resolveAllReferrals(array &$validated, bool $requirePreparation = false): void
    {
        parent::resolveAllReferrals($validated);

        if (
            $requirePreparation
            && ($validated['encounter']['referralType'] ?? '') === 'electronic'
            && !empty($validated['encounter']['referralNumber'])
            && $this->confirmedElectronicReferralUuid !== $validated['encounter']['referralNumber']
        ) {
            throw ValidationException::withMessages([
                'form.encounter.referralNumber' => __('encounters.messages.referral_selection_required'),
            ]);
        }
    }
}
