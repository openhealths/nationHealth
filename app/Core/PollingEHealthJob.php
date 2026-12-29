<?php

declare(strict_types=1);

namespace App\Core;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Queue\Middleware\RateLimited;

/**
 * RemoteEHealthLinksProcessing and ProcessComposition share a per-user rate limit
 * and retry schedule. Each worker decides when to call releaseForPolling() because
 * a completed Composition job can still be waiting for its document.
 */
abstract class PollingEHealthJob extends EHealthJob
{
    protected const int TIME_TO_RETRY = 5;
    protected const int MAX_TIME_TO_RETRY = 300;
    protected const int POLLING_HOURS = 24;

    // A pending response is a normal poll. Only exceptions count toward this limit.
    public int $maxExceptions = 3;

    /**
     * Laravel records this deadline when the job is queued. Releasing it does not restart the clock.
     */
    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::now()->addHours(self::POLLING_HOURS);
    }

    protected function getAdditionalMiddleware(): array
    {
        return [new RateLimited('ehealth-remote-job-get')];
    }

    /**
     * Double the delay only until it reaches the cap. A long-running job can have hundreds of attempts.
     */
    protected function releaseForPolling(): void
    {
        $delay = self::TIME_TO_RETRY;
        for ($attempt = $this->attempts(); $attempt > 1 && $delay < self::MAX_TIME_TO_RETRY; $attempt--) {
            $delay *= 2;
        }

        $this->release(min($delay, self::MAX_TIME_TO_RETRY));
    }
}
