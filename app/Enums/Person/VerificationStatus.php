<?php

declare(strict_types=1);

namespace App\Enums\Person;

use App\Traits\EnumUtils;

/**
 * see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/18422661631/PERSON_VERIFICATION_STATUSES
 */
enum VerificationStatus: string
{
    use EnumUtils;

    case CHANGES_NEEDED = 'CHANGES_NEEDED';
    case IN_REVIEW = 'IN_REVIEW';
    case NOT_VERIFIED = 'NOT_VERIFIED';
    case VERIFICATION_NEEDED = 'VERIFICATION_NEEDED';
    case VERIFICATION_NOT_NEEDED = 'VERIFICATION_NOT_NEEDED';
    case VERIFIED = 'VERIFIED';

    public function color(): string
    {
        return match ($this) {
            self::VERIFIED => 'badge-green',

            self::CHANGES_NEEDED,
            self::IN_REVIEW,
            self::VERIFICATION_NEEDED => 'badge-yellow',

            self::NOT_VERIFIED => 'badge-red',

            self::VERIFICATION_NOT_NEEDED => 'badge-dark',
        };
    }
}
