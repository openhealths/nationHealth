<?php

declare(strict_types=1);

namespace App\Exceptions\MedicalEvents;

use RuntimeException;
use Throwable;

/**
 * Negative Qualify Service Request result for the selected medical program. The message is user-facing.
 */
class ReferralQualificationException extends RuntimeException
{
    /**
     * @param  string  $reason  Refusal reason returned by eHealth
     * @param  Throwable|null  $previous
     */
    public function __construct(string $reason, ?Throwable $previous = null)
    {
        parent::__construct(__('care-plan.referral_qualify_blocked', ['reason' => $reason]), previous: $previous);
    }
}
