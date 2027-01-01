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

        if (isset($data['cancellation'])) {
            return match ($link->linkableType) {
                Encounter::class => Repository::encounter()->finishCancellation($link, $jobData),
                DiagnosticReport::class => Repository::diagnosticReport()->finishCancellation($link, $jobData),
            };
        }

        $signedStatus = match ($link->linkableType) {
            Encounter::class => $data['encounter']['status'],
            Procedure::class => $data['status'],
            DiagnosticReport::class => $data['diagnostic_report']['status'],
        };

        return Repository::signedRecord()->finishSubmission($link, $signedStatus, $jobData);
    }

    protected function submissionMessage(bool $processed): string
    {
        $cancellation = $this->eHealthLink->job->request_data['cancellation'] ?? null;

        if ($cancellation !== null) {
            return $this->cancellationMessage($cancellation, $processed);
        }

        return match ($this->eHealthLink->linkableType) {
            Encounter::class => $processed ? 'encounters.messages.package_processed' : 'encounters.messages.package_rejected',
            Procedure::class => $processed ? 'procedures.messages.create_processed' : 'procedures.messages.create_rejected',
            DiagnosticReport::class => $processed ? 'diagnostic-reports.messages.create_processed' : 'diagnostic-reports.messages.create_rejected',
        };
    }

    /**
     * Get the message about a cancellation. An encounter is cancelled either as a whole or by some of its records.
     *
     * @param  array  $cancellation
     * @param  bool  $processed
     * @return string
     */
    private function cancellationMessage(array $cancellation, bool $processed): string
    {
        if ($this->eHealthLink->linkableType === DiagnosticReport::class) {
            return $processed ? 'diagnostic-reports.messages.cancel_processed' : 'diagnostic-reports.messages.cancel_rejected';
        }

        if ($cancellation['records'] === []) {
            return $processed ? 'encounters.messages.cancel_processed' : 'encounters.messages.cancel_rejected';
        }

        return $processed ? 'encounters.messages.records_cancel_processed' : 'encounters.messages.records_cancel_rejected';
    }
}
