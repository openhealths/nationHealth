<?php

declare(strict_types=1);

namespace App\Enums\DeviceDispense;

use App\Traits\EnumUtils;

enum Status: string
{
    use EnumUtils;

    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case DECLINED = 'declined';
    case STOPPED = 'stopped';
    case ENTERED_IN_ERROR = 'entered_in_error';
    case UNKNOWN = 'unknown';
    case PREPARATION = 'preparation';
    case CANCELED = 'canceled';

    public function label(): string
    {
        return __('device-dispenses.status.' . $this->value);
    }

    /**
     * Get badge color for the device dispense status.
     *
     * @return string
     */
    public function color(): string
    {
        return match ($this) {
            self::COMPLETED => 'badge-green',
            self::IN_PROGRESS, self::PREPARATION => 'badge-yellow',
            self::DECLINED, self::CANCELED, self::ENTERED_IN_ERROR => 'badge-red',
            self::STOPPED, self::UNKNOWN => 'badge-dark',
        };
    }
}
