<?php

declare(strict_types=1);

namespace App\Enums\Composition;

/**
 * Operations tracked by the Composition worker. The queue references a submission whose
 * request data stores the backing value, including when a worker resumes an older attempt.
 */
enum CompositionAction: string
{
    case CREATE = 'CREATE';
    case SIGN = 'SIGN';
    case CANCEL = 'CANCEL';
    case ERLN_RETRY = 'ERLN_RETRY';

    /**
     * Recovery checks the document status as well as its identity. An ERLN retry leaves
     * the conclusion signed, so the worker also checks the integration result.
     */
    public function expectedStatus(): CompositionStatus
    {
        return match ($this) {
            self::CREATE => CompositionStatus::PRELIMINARY,
            self::SIGN, self::ERLN_RETRY => CompositionStatus::FINAL,
            self::CANCEL => CompositionStatus::ENTERED_IN_ERROR,
        };
    }
}
