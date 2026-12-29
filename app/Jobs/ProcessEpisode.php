<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Episode\Status;
use App\Repositories\MedicalEvents\Repository;
use InvalidArgumentException;

final class ProcessEpisode extends AbstractSignedSubmission
{
    protected function storeSubmissionResult(array $jobData): bool
    {
        return Repository::episode()->finishSubmission($this->eHealthLink, $jobData);
    }

    protected function submissionMessage(bool $processed): string
    {
        return match (Status::from($this->eHealthLink->job->request_data['status'])) {
            Status::ACTIVE => $processed ? 'episodes.messages.create_processed' : 'episodes.messages.create_rejected',
            Status::CLOSED => $processed ? 'episodes.messages.close_processed' : 'episodes.messages.close_rejected',
            Status::ENTERED_IN_ERROR => $processed ? 'episodes.messages.cancel_processed' : 'episodes.messages.cancel_rejected',
            Status::DRAFT => throw new InvalidArgumentException('A draft is not a submitted episode status.'),
        };
    }
}
