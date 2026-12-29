<?php

declare(strict_types=1);

namespace App\Livewire\Components;

use App\Classes\eHealth\EHealth;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * TODO: Make SubmissionStatus primarily presentational. Let parent components supply
 * the status and job details and handle requests to refresh or open details.
 * Keep the shared status block and details modal here.
 *
 * The component currently chooses between three processing strategies:
 *
 * if ($this->compositionId !== null)  Read results stored by the background worker.
 * elseif ($this->carePlanId !== null) Refresh the local plan and fetch job details from eHealth.
 * else                               Fetch job details from eHealth and finalize completed submissions.
 *
 * Keeping these decisions in the parents lets each workflow change its recovery
 * and authorization rules without adding more branches to the shared component.
 *
 * @deprecated For new workflows, handle submission logic in the parent component
 *             and keep the shared status UI presentational.
 */
class SubmissionStatus extends Component
{
    /**
     * Status shown in the block: the last submission status, or the record status without one.
     *
     * @var string
     */
    #[Locked]
    public string $statusLabel;

    /**
     * Job processing the last submission of the signed record, null when the record was never submitted.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $jobId = null;

    /**
     * Last submission of the signed record, null when the record was never submitted.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $submissionId = null;

    #[Locked]
    public bool $awaitingResult = false;

    /**
     * Edit page of the record while it can still be changed, which the update button leads to.
     *
     * @var string|null
     */
    #[Reactive]
    public ?string $editUrl = null;

    /**
     * The composition worker keeps local job details. Other submissions fetch them from eHealth.
     *
     * @var array
     */
    #[Locked]
    public array $job = [];

    public bool $showDetails = false;

    #[Locked]
    public ?int $compositionId = null;

    #[Locked]
    public ?int $carePlanId = null;

    #[Locked]
    public ?string $carePlanEditUrl = null;

    /**
     * @param  string  $recordType
     * @param  int  $recordId
     * @param  string  $recordStatusLabel
     * @param  string|null  $editUrl
     * @param  int|null  $submissionId
     * @return void
     */
    public function mount(string $recordType, int $recordId, string $recordStatusLabel, ?string $editUrl = null, ?int $submissionId = null): void
    {
        if ($recordType === \App\Models\CarePlan::class) {
            $this->carePlanId = $recordId;
            $this->refreshCarePlanSubmission(notifyParent: false);

            return;
        }
        if ($recordType === Composition::class) {
            $this->compositionId = $recordId;
            $this->submissionId = $submissionId;
            $this->refreshCompositionSubmission();
            $this->editUrl = null;

            return;
        }
        $submission = EhealthLink::whereLinkableType($recordType)
            ->whereLinkableId($recordId)
            ->latest('id')
            ->first();

        $this->statusLabel = $submission !== null ? (JobStatus::tryFrom($submission->status ?? '')?->label() ?? $recordStatusLabel) : $recordStatusLabel;
        $this->editUrl = $editUrl;

        $this->submissionId = $submission?->id;
        $this->awaitingResult = $submission?->status === JobStatus::PENDING->value;
        // A submission eHealth gave no job for has no details to fetch
        if ($submission?->href !== null) {
            $this->jobId = basename($submission->href);
        }
    }

    /**
     * Show the worker's saved result for a composition or fetch the job details from eHealth.
     *
     * @return void
     */
    public function openDetails(): void
    {
        if ($this->carePlanId !== null) {
            $this->refreshCarePlanSubmission();
        }
        if ($this->jobId === null) {
            return;
        }
        if ($this->compositionId !== null) {
            $operation = $this->refreshCompositionSubmission();

            $this->job = [
                'id' => $operation->remoteJobId,
                'status' => $this->statusLabel,
                'created' => $operation->resultCompositionUuid ? [['entity' => __('compositions.medical_conclusion'), 'id' => $operation->resultCompositionUuid]] : [],
                'error' => $operation->translatedErrorMessage() ?: null,
            ];
            $this->showDetails = true;
            $this->dispatch('composition-submission-updated');

            return;
        }

        $submission = $this->carePlanId === null ? $this->currentSubmission() : null;
        if ($this->carePlanId === null && $submission === null) {
            return;
        }

        try {
            $job = EHealth::job()->getDetails($this->jobId)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting submission job details');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('errors.ehealth.messages.request_error'));

            return;
        }

        if ($submission !== null) {
            $job = $this->resolveSignedDetails($submission, $job);
            if ($job === null) {
                return;
            }
        }

        $this->job = [
            'id' => $this->jobId,
            'status' => JobStatus::tryFrom(strtoupper($job['status']))?->label() ?? $job['status'],
            'created' => array_map(static fn(array $link): array => [
                'entity' => Lang::has("encounters.submission.entities.{$link['entity']}")
                    ? __("encounters.submission.entities.{$link['entity']}")
                    : $link['entity'],
                'id' => basename($link['href']),
            ], $job['links'] ?? []),
            'error' => isset($job['error']) ? EHealth::job()->jobError($job)->getFormattedMessage() : null,
        ];

        $this->showDetails = true;
        if (in_array(strtolower($job['status']), ['pending', 'processing', 'accepted', 'queued'], true)) {
            $this->statusLabel = $this->job['status'];

            return;
        }

        if ($this->carePlanId === null) {
            return;
        }

        $result = JobStatus::signedSubmissionResult($job['status']);
        $this->statusLabel = $this->job['status'];
        RemoteEHealthLinksProcessing::finishSubmission(EhealthLink::findOrFail($this->submissionId), $job, Auth::user(), legalEntity(), session()->get(config('ehealth.api.oauth.bearer_token')));
        $this->awaitingResult = false;

        $this->dispatch($result === JobStatus::PROCESSED ? 'submission-processed' : 'submission-rejected');
    }

    public function checkStatus(): void
    {
        if ($this->compositionId !== null) {
            $this->refreshCompositionSubmission();
            $this->dispatch('composition-submission-updated');
        } elseif ($this->carePlanId !== null) {
            $this->refreshCarePlanSubmission();
        } elseif ($this->awaitingResult) {
            $this->refreshStoredResult();
        }
    }

    protected function resolveSignedDetails(EhealthLink $submission, array $job): ?array
    {
        $result = JobStatus::signedSubmissionResult($job['status']);
        if ($result !== null) {
            RemoteEHealthLinksProcessing::finishSubmission($submission, $job, Auth::user(), legalEntity());
        }

        // A worker, sync or correction may have won while the remote request was in flight.
        $stored = $this->refreshStoredResult();
        if ($stored === null) {
            return null;
        }

        if ($this->awaitingResult) {
            return $job;
        }

        $matchingDetails = $stored->status === $result?->value ? $job : [];
        if ($stored->status === JobStatus::FAILED->value) {
            return ['status' => $stored->status, 'error' => $stored->error ?? $matchingDetails['error'] ?? null];
        }

        return ['status' => $stored->status, 'links' => $matchingDetails['links'] ?? []];
    }

    protected function refreshStoredResult(): ?EhealthLink
    {
        $link = $this->currentSubmission();
        if ($link === null) {
            return null;
        }

        $status = JobStatus::tryFrom($link->status);
        if (in_array($status, [JobStatus::PROCESSED, JobStatus::FAILED], true)) {
            $this->statusLabel = $status->label();
            if ($this->awaitingResult) {
                $this->awaitingResult = false;
                $this->dispatch($status === JobStatus::PROCESSED ? 'submission-processed' : 'submission-rejected');
            }
        }

        return $link;
    }

    protected function currentSubmission(): ?EhealthLink
    {
        $link = EhealthLink::findOrFail($this->submissionId);
        $record = $link->linkable;
        $patient = $record->person ?? $record->preperson;
        abort_unless($patient, 404);
        $this->authorize('view', [$record, $patient]);

        // A correction submitted in another tab supersedes this result.
        if ($record->ehealthLinks()->where('id', '>', $link->id)->exists()) {
            $this->awaitingResult = false;
            $this->jobId = null;
            $this->job = [];
            $this->showDetails = false;

            return null;
        }

        return $link;
    }

    protected function refreshCarePlanSubmission(bool $notifyParent = true): void
    {
        $snapshot = app(\App\Repositories\CarePlanRepository::class)->submissionForDisplay($this->carePlanId);
        $plan = $snapshot['plan'];
        abort_unless($plan !== null, 404);
        $this->authorize('view', $plan);
        $submission = $snapshot['submission'];
        $this->statusLabel = JobStatus::tryFrom($submission['status'] ?? '')?->label() ?? \App\Enums\CarePlanStatus::labelFor($plan->status);
        $this->submissionId = $submission['id'];
        $this->jobId = $snapshot['jobId'];
        $canEdit = \App\Enums\CarePlanStatus::fromStored($plan->status) === \App\Enums\CarePlanStatus::DRAFT
            && !in_array($submission['status'], [JobStatus::PENDING->value, JobStatus::PROCESSING->value, JobStatus::PROCESSED->value], true)
            && Auth::user()->can('update', $plan);
        $this->carePlanEditUrl = $canEdit ? route('care-plans.edit', [legalEntity(), $plan->id]) : null;
        if ($notifyParent) {
            $this->dispatch('care-plan-submission-status-updated');
        }
    }

    protected function refreshCompositionSubmission(): CompositionLink
    {
        $operation = Repository::composition()->findSubmissionForStatusOrFail($this->compositionId, $this->submissionId);
        $this->authorize('viewSubmission', [Composition::class, $operation]);
        $this->submissionId = $operation->id;
        $this->jobId = $operation->remoteJobId;
        $this->statusLabel = CompositionJobStatus::from($operation->resultStatus)->label();

        return $operation;
    }

    public function render(): View
    {
        return view('livewire.components.submission-status', [
            'recordEditUrl' => $this->carePlanId !== null ? $this->carePlanEditUrl : $this->editUrl,
        ]);
    }
}
