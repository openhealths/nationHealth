<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Exceptions;

use Exception;

class ApiException extends Exception
{
    public const string ACCESS_DENIED = 'access_denied';

    public function __construct(string $message, int $code = 0, ?Exception $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Identify a refusal by its HTTP status or OAuth error code.
     *
     * @return bool
     */
    public function isAccessDenied(): bool
    {
        return $this->getCode() === 403 || $this->getMessage() === self::ACCESS_DENIED;
    }

    public function render(): string
    {
        return "API Exception: $this->message";
    }
}
