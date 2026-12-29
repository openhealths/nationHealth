<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\JobStatus;
use App\Events\EHealthSubmissionUpdated;
use App\Models\User;
use App\Notifications\RemoteEHealthLinksNotification;
use Illuminate\Support\Facades\Log;

abstract class AbstractSignedSubmission extends RemoteEHealthLinksProcessing
{
    public const string SCOPE_REQUIRED = 'job:read';

    abstract protected function storeSubmissionResult(array $jobData): bool;

    abstract protected function submissionMessage(bool $processed): string;

    final protected function completeSignedSubmission(array $jobData, User $user): void
    {
        $link = $this->eHealthLink;
        $result = JobStatus::signedSubmissionResult($jobData['status']);
        if ($link->status !== JobStatus::PENDING->value || $result === null) {
            return;
        }

        $processed = $result === JobStatus::PROCESSED;
        $message = $this->submissionMessage($processed);
        if (!$this->storeSubmissionResult($jobData)) {
            return;
        }

        if ($link->href) {
            EHealthSubmissionUpdated::dispatchFor($link, $link->job);
        }

        if (!$processed) {
            Log::error('EHealthLink: eHealth rejected a signed record', [
                'eHealthLinkId' => $link->id,
                'linkableType' => $link->linkableType,
                'statusCode' => $jobData['status_code'] ?? null,
            ]);
        }

        $link->job->submitter($user)?->notify(new RemoteEHealthLinksNotification(
            __($message),
            $processed ? 'success' : 'error',
            broadcast: true,
        ));
    }
}
