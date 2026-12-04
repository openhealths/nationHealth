<?php

declare(strict_types=1);

namespace App\Enums\HealthcareService;

use App\Traits\EnumUtils;
use Illuminate\Support\Arr;

enum Status: string
{
    use EnumUtils;

    case DRAFT = 'DRAFT';
    case ACTIVE = 'ACTIVE';
    case INACTIVE = 'INACTIVE';

    /**
     * Human-readable label for the status.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::DRAFT => __('forms.status.draft'),
            self::ACTIVE => __('forms.status.active'),
            self::INACTIVE => __('forms.status.non_active'),
        };
    }

    /**
     * Badge class for the status.
     *
     * @return string
     */
    public function color(): string
    {
        return match ($this) {
            self::DRAFT => 'badge-dark',
            self::ACTIVE => 'badge-green',
            self::INACTIVE => 'badge-red',
        };
    }

    /**
     * Statuses to search healthcare services by in eHealth. A draft exists only locally, so it isn't offered.
     *
     * @return array
     */
    public static function searchableOptions(): array
    {
        return Arr::except(self::options(), self::DRAFT->value);
    }
}
