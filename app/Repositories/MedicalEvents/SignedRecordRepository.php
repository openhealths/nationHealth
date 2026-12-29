<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Enums\JobStatus;
use App\Models\EhealthLink;
use Illuminate\Support\Facades\DB;

final class SignedRecordRepository
{
    public function finishSubmission(EhealthLink $link, string $signedStatus, array $jobData): bool
    {
        return DB::transaction(function () use ($link, $signedStatus, $jobData): bool {
            $record = $link->linkable;
            $pending = $record->ehealthLinks()->whereKey($link->id)
                ->whereStatus(JobStatus::PENDING->value)
                ->lockForUpdate()->first();
            if ($pending === null) {
                return false;
            }

            $result = $pending->recordSignedResult($jobData);
            if ($result === JobStatus::PROCESSED) {
                // Sync may already have stored a newer status.
                $record->newQuery()->whereKey($record->getKey())->whereStatus('draft')->update(['status' => $signedStatus]);
            }

            return $result !== null;
        });
    }
}
