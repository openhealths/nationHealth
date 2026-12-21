<?php

declare(strict_types=1);

namespace App\Exceptions\MedicalEvents;

use RuntimeException;
use Throwable;

/**
 * The request may already have reached eHealth. Keep the reservation until the
 * outcome is confirmed so a retry cannot duplicate the submission.
 */
class CompositionSubmissionException extends RuntimeException
{
    /**
     * @param  string  $message  Translated user-facing message.
     * @param  Throwable|null  $previous  Original failure, if available.
     * @param  string|null  $remoteJobId  eHealth job ID used to resume polling.
     */
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        public readonly ?string $remoteJobId = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
