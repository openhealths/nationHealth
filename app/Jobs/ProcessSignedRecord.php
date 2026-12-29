<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Repositories\MedicalEvents\Repository;

final class ProcessSignedRecord extends AbstractSignedSubmission
{
    protected function storeSubmissionResult(array $jobData): bool
    {
        $link = $this->eHealthLink;
        $data = $link->job->request_data;
        $signedStatus = match ($link->linkableType) {
            Encounter::class => $data['encounter']['status'],
            Procedure::class => $data['status'],
            DiagnosticReport::class => $data['diagnostic_report']['status'],
        };

        return Repository::signedRecord()->finishSubmission($link, $signedStatus, $jobData);
    }

    protected function submissionMessage(bool $processed): string
    {
        return match ($this->eHealthLink->linkableType) {
            Encounter::class => $processed ? 'encounters.messages.package_processed' : 'encounters.messages.package_rejected',
            Procedure::class => $processed ? 'procedures.messages.create_processed' : 'procedures.messages.create_rejected',
            DiagnosticReport::class => $processed ? 'diagnostic-reports.messages.create_processed' : 'diagnostic-reports.messages.create_rejected',
        };
    }
}
