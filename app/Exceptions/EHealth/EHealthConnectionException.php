<?php

declare(strict_types=1);

namespace App\Exceptions\EHealth;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

class EHealthConnectionException extends ConnectionException
{
    /**
     * Whether the request may have been accepted, since only its answer was lost. A connection that was never
     * established means the request was not sent at all.
     *
     * @return bool
     */
    public function isOutcomeUnknown(): bool
    {
        return !$this->getPrevious()?->getPrevious() instanceof ConnectException;
    }

    /**
     * Log the exception and flash a user-facing error message.
     *
     * @param  string  $logMessage
     * @param  string|null  $flashMessage  Optional override for the user-facing flash message
     * @return void
     */
    public function handle(string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, [
            'message' => $this->getMessage(),
            'file' => $this->getFile(),
            'line' => $this->getLine(),
        ]);

        Session::flash('error', $flashMessage ?? __('messages.connection_exception'));
    }
}
