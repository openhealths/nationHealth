<?php

declare(strict_types=1);

namespace App\Livewire\Referral;

use App\Classes\eHealth\EHealth;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestProgramStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\MedicalEvents\ReferralQualificationException;
use App\Livewire\Referral\Forms\TakeIntoWorkForm;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\ReferralRequestLifecycleService;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ReferralIndex extends Component
{
    #[Locked]
    public LegalEntity $legalEntity;

    public string $requisition = '';

    #[Locked]
    public array $searchResults = [];

    #[Locked]
    public array $pendingCompletions = [];

    /**
     * Referrals taken into work while eHealth has not returned the result, keyed by referral UUID.
     *
     * @var array<string, array{jobLink: string|null, programId: string}>
     */
    #[Locked]
    public array $pendingUsages = [];

    public bool $hasSearched = false;

    public ?string $errorMessage = null;

    public TakeIntoWorkForm $takeIntoWorkForm;

    public bool $showTakeIntoWorkModal = false;

    public bool $showCompleteModal = false;

    public ?string $referralToComplete = null;

    /** @var list<array{uuid: string, label: string}> */
    public array $availableEmzResources = [];

    public string $selectedEmzType = 'encounter';

    public string $selectedEmzUuid = '';

    public bool $showCancelModal = false;

    public ?string $referralToCancel = null;

    public string $cancelExplanatoryLetter = '';

    /** @var list<string> */
    public array $emzTypes = ['encounter', 'procedure', 'diagnostic_report'];

    public function search(): void
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.search'));

            return;
        }

        $this->searchResults = [];
        $this->pendingCompletions = [];
        $this->errorMessage = null;
        $this->hasSearched = false;

        $cleanRequisition = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $this->requisition));
        $formattedRequisition = trim(preg_replace('/(.{4})/', '$1-', $cleanRequisition), '-');
        $this->requisition = $formattedRequisition;

        $this->validate([
            'requisition' => ['required', 'string', 'max:19'],
        ], [], [
            'requisition' => __('referrals.requisition'),
        ]);

        try {
            $results = [];

            foreach (['active', 'completed', 'entered_in_error', 'recalled'] as $status) {
                $page = 1;

                do {
                    $response = EHealth::serviceRequest()->searchForServiceRequestsByParams([
                        'requisition' => $this->requisition,
                        'status' => $status,
                        'page' => $page,
                        'page_size' => 100,
                    ]);
                    $referrals = $response->validate();
                    $results = [...$results, ...($referrals['data'] ?? $referrals)];
                    $totalPages = (int) ($response->getPaging()['total_pages'] ?? 1);
                    $page++;
                } while ($page <= $totalPages);
            }

            $this->searchResults = collect($results)->unique('id')->values()->all();
            $this->hasSearched = true;
            $this->pendingUsages = array_intersect_key(
                $this->pendingUsages,
                array_flip(array_column($this->searchResults, 'id')),
            );
            $this->restoreCompletionTracking();
            $this->fillProgramNames();
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException $e) {
            $this->errorMessage = __('referrals.messages.search_failed');
            $e->handle('Search referral error');
        } catch (Exception $e) {
            Log::error('Search referral error: ' . $e->getMessage());
            $this->errorMessage = __('referrals.messages.search_failed');
            Session::flash('error', $this->errorMessage);
        }
    }

    /**
     * Open the medical program selection for taking a referral into work.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openTakeIntoWorkModal(string $uuid): void
    {
        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        if (!$referral || !$this->canTakeIntoWork($referral)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->resetValidation();
        $this->takeIntoWorkForm->fillFromReferral($referral);
        $this->showTakeIntoWorkModal = true;
    }

    /**
     * Take the referral into work under the selected medical program.
     *
     * @param  ReferralRequestLifecycleService  $service
     * @return void
     */
    public function process(ReferralRequestLifecycleService $service): void
    {
        abort_unless(auth()->user()?->can('service_request:makeinprogress'), 403);
        $uuid = $this->takeIntoWorkForm->referralUuid;
        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        if (!$referral || !$this->canTakeIntoWork($referral)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->takeIntoWorkForm->validate($this->takeIntoWorkForm->rulesForTakingIntoWork());

        $employee = Auth::user()->getDiagnosticReportWriterEmployee();
        if ($employee === null) {
            Session::flash('error', __('referrals.messages.executor_missing'));

            return;
        }

        try {
            $programId = $this->takeIntoWorkForm->programId;
            $response = $service->takeIntoWork($uuid, $employee, data_get($referral, 'subject.identifier.value'), [
                'program_id' => $programId,
                'requisition' => data_get($referral, 'requisition'),
            ]);
            $this->showTakeIntoWorkModal = false;

            if ($response['submissionPending'] ?? false) {
                $this->pendingUsages[$uuid] = ['jobLink' => $this->usageJobLink($response), 'programId' => $programId];
                Session::flash('info', __('referrals.messages.usage_pending'));

                return;
            }
            $this->markTakenIntoWork($uuid, $programId);
        } catch (ReferralQualificationException $e) {
            $this->addError('takeIntoWorkForm.programId', $e->getMessage());
            $this->flashOperationError($e);
        } catch (Exception $e) {
            $this->flashOperationError($e);
        }
    }

    /**
     * Check the result of one pending usage, so that a poll sends at most one eHealth request.
     *
     * @param  ReferralRequestLifecycleService  $service
     * @return void
     */
    public function checkPendingUsage(ReferralRequestLifecycleService $service): void
    {
        $uuid = array_key_first($this->pendingUsages);
        if ($uuid === null) {
            return;
        }

        $usage = $this->pendingUsages[$uuid];
        unset($this->pendingUsages[$uuid]);

        try {
            $record = Repository::serviceRequest()->findByUuid($uuid);
            $response = $record === null
                ? $service->checkRemoteUsage((string) $usage['jobLink'])
                : $service->checkCompletion($record, 'service_request:use');

            if ($response['submissionPending']) {
                $this->pendingUsages[$uuid] = $usage;
            } else {
                $this->markTakenIntoWork($uuid, $usage['programId']);
            }
        } catch (EHealthValidationException $exception) {
            $this->flashOperationError($exception);
        } catch (Exception $exception) {
            Log::warning('ReferralIndex: usage result is unavailable', ['exception' => $exception]);
            Session::flash('warning', __('referrals.messages.usage_check_failed'));
        }
    }

    public function openCancelModal(string $uuid): void
    {
        abort_unless(auth()->user()?->can('service_request:use'), 403);
        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        if (!$referral || !$this->canManageUsage($referral)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }
        $this->resetValidation('cancelExplanatoryLetter');
        $this->referralToCancel = $uuid;
        $this->cancelExplanatoryLetter = '';
        $this->showCancelModal = true;
    }

    public function confirmCancelUsage(ReferralRequestLifecycleService $service): void
    {
        abort_unless(auth()->user()?->can('service_request:use'), 403);
        $uuid = $this->referralToCancel;

        if (empty($uuid)) {
            return;
        }

        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        if (!$referral || !$this->canManageUsage($referral)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->cancelExplanatoryLetter = trim($this->cancelExplanatoryLetter);
        $this->validate([
            'cancelExplanatoryLetter' => 'required|string',
        ], [], [
            'cancelExplanatoryLetter' => __('referrals.modals.cancel_usage.letter_label'),
        ]);

        try {
            $patientId = $referral['subject']['identifier']['value'] ?? null;

            if (!$patientId) {
                throw new Exception('Не вдалося знайти ідентифікатор пацієнта.');
            }

            $response = $service->cancelUsage($uuid, $patientId, [
                'explanatory_letter' => $this->cancelExplanatoryLetter,
            ]);

            if ($response['submissionPending'] ?? false) {
                Session::flash('info', __('care-plan.submission_pending'));
                $this->showCancelModal = false;

                return;
            }
            $this->updateSearchResult($uuid, 'active', $response);

            Session::flash('success', __('referrals.messages.cancel_usage_success'));
            $this->showCancelModal = false;
        } catch (Exception $e) {
            $this->flashOperationError($e);
        }
    }

    public function cancelUsage(string $uuid, ReferralRequestLifecycleService $service)
    {
        $this->openCancelModal($uuid);
    }

    public function updatedSelectedEmzType(string $value): void
    {
        if ($this->referralToComplete) {
            $this->loadEmzResourcesForComplete($this->referralToComplete);
        }
    }

    public function openCompleteModal(string $uuid): void
    {
        if (Auth::user()->cannot('complete', ServiceRequestRequest::class)) {
            Session::flash('error', __('referrals.messages.complete_forbidden'));

            return;
        }
        $this->referralToComplete = $uuid;
        $this->availableEmzResources = [];
        $this->selectedEmzUuid = '';
        $this->selectedEmzType = 'encounter';

        $referral = collect($this->searchResults)->firstWhere('id', $uuid);

        if (!$referral) {
            Session::flash('error', __('referrals.messages.not_found'));

            return;
        }

        if (!$this->canManageUsage($referral)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $patientId = $referral['subject']['identifier']['value'] ?? null;

        if (!$patientId) {
            Session::flash('error', __('referrals.messages.patient_identifier_missing'));

            return;
        }

        $person = Person::whereUuid($patientId)->first();

        if (!$person) {
            Session::flash('error', __('referrals.messages.patient_not_found'));

            return;
        }

        $record = Repository::serviceRequest()->findByUuid($uuid);
        $this->emzTypes = $record !== null ? Repository::serviceRequest()->completionTypes($record) : ['encounter', 'procedure', 'diagnostic_report'];
        $this->selectedEmzType = $this->emzTypes[0];
        $this->loadEmzResourcesForComplete($uuid);
        foreach (['diagnostic_report', 'procedure', 'encounter'] as $type) {
            if (Repository::serviceRequest()->completionResources($person, $uuid, $type) !== []) {
                $this->selectedEmzType = $type;
                $this->loadEmzResourcesForComplete($uuid);
                break;
            }
        }
        $this->showCompleteModal = true;
    }

    public function confirmComplete(ReferralRequestLifecycleService $service): void
    {
        if (Auth::user()->cannot('complete', ServiceRequestRequest::class)) {
            Session::flash('error', __('referrals.messages.complete_forbidden'));

            return;
        }
        $uuid = $this->referralToComplete;
        $resourceUuid = $this->selectedEmzUuid;
        $resourceType = $this->selectedEmzType;

        if (empty($uuid) || empty($resourceUuid) || empty($resourceType)) {
            Session::flash('error', __('care-plan.referral_complete_emz_required'));

            return;
        }

        if (!in_array($resourceType, $this->emzTypes, true)) {
            Session::flash('error', __('care-plan.referral_complete_invalid_emz_type'));

            return;
        }

        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        if (!$referral || !$this->canManageUsage($referral)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        if (!$this->assertEmzLinkedToReferral($uuid, $resourceType, $resourceUuid)) {
            Session::flash('error', __('care-plan.referral_complete_emz_not_linked'));

            return;
        }

        try {
            $response = $service->completeReferral($uuid, $resourceUuid, $resourceType);
            if ($response['submissionPending'] ?? false) {
                Session::flash('info', __('care-plan.submission_pending'));
                $this->pendingCompletions[$uuid] = true;
                $this->markCompletionAvailable($uuid);
                $this->showCompleteModal = false;

                return;
            }
            $this->updateSearchResult($uuid, 'completed', $response);

            Session::flash('success', __('referrals.messages.complete_success'));
            $this->showCompleteModal = false;
        } catch (Exception $e) {
            $this->flashOperationError($e);
        }
    }

    public function render()
    {
        return view('livewire.referral.referral-index');
    }

    public function checkPendingCompletions(): void
    {
        foreach (array_keys($this->pendingCompletions) as $uuid) {
            $this->checkReferralCompletion($uuid);
        }
    }

    public function checkReferralCompletion(string $uuid): void
    {
        if (Auth::user()->cannot('complete', ServiceRequestRequest::class)) {
            $this->pendingCompletions = [];
            Session::flash('error', __('referrals.messages.complete_forbidden'));

            return;
        }
        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        $record = $referral === null ? null : Repository::serviceRequest()->findByUuid($uuid);
        if ($record === null || $record->person?->uuid !== data_get($referral, 'subject.identifier.value')) {
            unset($this->pendingCompletions[$uuid]);

            return;
        }
        try {
            $response = app(ReferralRequestLifecycleService::class)->checkCompletion($record);
            if ($response['submissionPending']) {
                $this->pendingCompletions[$uuid] = true;

                return;
            }
            unset($this->pendingCompletions[$uuid]);
            $this->updateSearchResult($uuid, $response['status'], $response);
            Session::flash($response['status'] === 'completed' ? 'success' : 'warning', __($response['status'] === 'completed'
                ? 'referrals.messages.complete_success'
                : 'referrals.messages.action_unavailable'));
        } catch (Exception $exception) {
            unset($this->pendingCompletions[$uuid]);
            $this->flashOperationError($exception);
        }
    }

    private function restoreCompletionTracking(): void
    {
        $this->pendingCompletions = [];
        $states = Repository::serviceRequest()->completionStates(array_column($this->searchResults, 'id'));
        foreach ($this->searchResults as $index => $referral) {
            if (isset($states[$referral['id']])) {
                $this->searchResults[$index]['hasCompletion'] = true;
            }
            if (($states[$referral['id']] ?? null) === JobStatus::PENDING->value) {
                $this->pendingCompletions[$referral['id']] = true;
            }
        }
    }

    private function markCompletionAvailable(string $uuid): void
    {
        foreach ($this->searchResults as $index => $referral) {
            if ($referral['id'] === $uuid) {
                $this->searchResults[$index]['hasCompletion'] = true;
            }
        }
    }

    public function canTakeIntoWork(array $referral): bool
    {
        return in_array($referral['status'] ?? '', ['active', 'new'], true)
            && !isset($this->pendingUsages[$referral['id'] ?? ''])
            && !$this->canManageUsage($referral);
    }

    public function canManageUsage(array $referral): bool
    {
        if (in_array($referral['status'] ?? '', ['draft', 'completed', 'recalled', 'revoked', 'entered_in_error', 'entered-in-error'], true)) {
            return false;
        }

        return in_array($referral['status'] ?? '', ['in_progress', 'in_queue'], true)
            || ($referral['program_processing_status'] ?? '') === 'in_progress';
    }

    /**
     * Check whether the referral taken into work is completed with a diagnostic report.
     *
     * @param  array  $referral
     * @return bool
     */
    public function canCreateDiagnosticReport(array $referral): bool
    {
        return $this->canManageUsage($referral)
            && in_array(
                data_get($referral, 'category.coding.0.code'),
                ['diagnostic_procedure', 'imaging', 'laboratory_procedure'],
                true,
            );
    }

    /**
     * Open the diagnostic report form of the patient the found referral was issued to.
     *
     * @param  string  $uuid
     * @return void
     */
    public function createDiagnosticReport(string $uuid): void
    {
        $referral = collect($this->searchResults)->firstWhere('id', $uuid);
        $patientUuid = data_get($referral, 'subject.identifier.value');
        $person = $patientUuid !== null ? Person::whereUuid($patientUuid)->first(['id']) : null;

        if ($person === null) {
            Session::flash('error', __('referrals.messages.patient_not_found'));
        } else {
            $this->redirectRoute('diagnostic-report.create', [legalEntity(), 'person' => $person->id]);
        }
    }

    private function updateSearchResult(string $uuid, string $status, array $response): void
    {
        foreach ($this->searchResults as $key => $result) {
            if (($result['id'] ?? '') !== $uuid) {
                continue;
            }

            $this->searchResults[$key]['status'] = $status;
            unset($this->searchResults[$key]['program_processing_status']);
            if (isset($response['program_processing_status'])) {
                $this->searchResults[$key]['program_processing_status'] = $response['program_processing_status'];
            }
        }
    }

    /**
     * Show the confirmed usage in the search results.
     *
     * @param  string  $uuid
     * @param  string  $programId
     * @return void
     */
    private function markTakenIntoWork(string $uuid, string $programId): void
    {
        $this->updateSearchResult($uuid, ServiceRequestStatus::ACTIVE->value, [
            'program_processing_status' => ServiceRequestProgramStatus::IN_PROGRESS->value,
        ]);
        $this->updateSearchResultProgram($uuid, $programId);

        Session::flash('success', __('referrals.messages.taken_into_work'));
    }

    /**
     * Get the eHealth job link of the accepted usage request.
     *
     * @param  array  $response
     * @return string|null
     */
    private function usageJobLink(array $response): ?string
    {
        $jobLink = collect($response['links'] ?? [])
            ->pluck('href')
            ->first(static fn(?string $href): bool => str_contains(strtolower((string) $href), '/jobs/'));

        return $jobLink ?? (isset($response['job_id']) ? "/api/jobs/{$response['job_id']}" : null);
    }

    /**
     * Set the program under which the referral was taken into work.
     *
     * @param  string  $uuid
     * @param  string  $programId
     * @return void
     */
    private function updateSearchResultProgram(string $uuid, string $programId): void
    {
        foreach ($this->searchResults as $key => $result) {
            if ($result['id'] === $uuid) {
                data_set($this->searchResults[$key], 'program.identifier.value', $programId);
            }
        }

        $this->fillProgramNames();
    }

    /**
     * Add program names from the dictionary, the search response contains only program UUIDs.
     *
     * @return void
     */
    private function fillProgramNames(): void
    {
        if (collect($this->searchResults)->pluck('program.identifier.value')->filter()->isEmpty()) {
            return;
        }

        $names = dictionary()->medicalPrograms()->pluck('name', 'id');

        foreach ($this->searchResults as $key => $result) {
            $this->searchResults[$key]['programName'] = $names->get(data_get($result, 'program.identifier.value'));
        }
    }

    private function flashOperationError(Exception $exception): void
    {
        $cause = $exception->getPrevious() ?? $exception;
        if ($cause instanceof EHealthConnectionException || $cause instanceof EHealthResponseException) {
            $cause->handle('ReferralIndex: operation failed');

            return;
        }

        Log::error('ReferralIndex: operation failed', ['exception' => $exception]);
        Session::flash('error', match (true) {
            $exception instanceof EHealthValidationException => $exception->getFormattedMessage(),
            $exception instanceof ValidationException => $exception->validator->errors()->first(),
            $exception instanceof ReferralQualificationException => $exception->getMessage(),
            default => __('referrals.messages.operation_failed'),
        });
    }

    private function loadEmzResourcesForComplete(string $referralUuid): void
    {
        $this->availableEmzResources = [];
        $this->selectedEmzUuid = '';

        $referral = collect($this->searchResults)->firstWhere('id', $referralUuid);
        $patientId = $referral['subject']['identifier']['value'] ?? null;
        if (!$patientId) {
            return;
        }

        $person = Person::where('uuid', $patientId)->first();
        if (!$person) {
            return;
        }

        $this->availableEmzResources = Repository::serviceRequest()->completionResources($person, $referralUuid, $this->selectedEmzType);
    }

    private function assertEmzLinkedToReferral(string $referralUuid, string $resourceType, string $resourceUuid): bool
    {
        $referral = collect($this->searchResults)->firstWhere('id', $referralUuid);
        $person = Person::whereUuid(data_get($referral, 'subject.identifier.value'))->first();

        return $person !== null && in_array($resourceUuid, array_column(
            Repository::serviceRequest()->completionResources($person, $referralUuid, $resourceType),
            'uuid',
        ), true);
    }
}
