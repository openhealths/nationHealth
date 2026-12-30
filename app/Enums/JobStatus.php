<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumUtils;

enum JobStatus: string
{
    use EnumUtils;

    case PENDING = 'PENDING';
    case SUSPENDED = 'SUSPENDED';
    case PARTIAL = 'PARTIAL';
    case PROCESSING = 'PROCESSING';
    case PROCESSED = 'PROCESSED';
    case PAUSED = 'PAUSED';
    case COMPLETED = 'COMPLETED';
    case FAILED = 'FAILED';

    // An unfamiliar status does not prove rejection and must not unlock a second signature.
    public static function signedSubmissionResult(string $status): ?self
    {
        return match (strtolower($status)) {
            'processed' => self::PROCESSED,
            'failed', 'rejected', 'error' => self::FAILED,
            default => null,
        };
    }

    public function label(): string
    {
        return match($this) {
            self::PENDING => 'Очікується',
            self::SUSPENDED => 'Призупинено',
            self::PROCESSING => 'Обробляється',
            self::PROCESSED => 'Оброблено',
            self::PARTIAL => 'Частково виконано',
            self::PAUSED => 'На паузі',
            self::COMPLETED => 'Виконано',
            self::FAILED => 'Помилка'
        };
    }

    /**
     * Determine whether this status blocks starting or resuming synchronization.
     *
     * @return bool True unless the status is completed, paused, or failed.
     */
    public function blocksSync(): bool
    {
        return !\in_array($this, [self::COMPLETED, self::PAUSED, self::FAILED], true);
    }
}
