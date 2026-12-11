<?php

declare(strict_types=1);

namespace App\Enums\Party;

use App\Traits\EnumUtils;
use Illuminate\Support\Facades\Lang;

/**
 * Party verification statuses of the PARTY_VERIFICATION_STATUSES dictionary for the overall status and verification directions.
 *
 * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/18422661383/PARTY_VERIFICATION_STATUSES
 * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/20633980279/RC+_+DRACS2+Party+verification+status+model
 *
 * @see \App\Traits\ProcessesPartyVerificationResponses
 */
enum VerificationStatus: string
{
    use EnumUtils;

    case VERIFIED = 'VERIFIED';
    case NOT_VERIFIED = 'NOT_VERIFIED';
    case VERIFICATION_NEEDED = 'VERIFICATION_NEEDED';
    case VERIFICATION_NOT_NEEDED = 'VERIFICATION_NOT_NEEDED';
    case IN_REVIEW = 'IN_REVIEW';

    /**
     * eHealth dictionary of party verification status labels.
     */
    public const string DICTIONARY = 'PARTY_VERIFICATION_STATUSES';

    /**
     * eHealth dictionary of party verification status reason labels.
     */
    public const string REASONS_DICTIONARY = 'PARTY_VERIFICATION_STATUS_REASONS';

    /**
     * Values of the overall party verification status (parties.verification_status).
     */
    public const array OVERALL_STATUSES = [
        self::VERIFIED,
        self::NOT_VERIFIED,
        self::VERIFICATION_NEEDED,
    ];

    /**
     * Statuses offered by the DRACS death status filter of the verification list.
     */
    public const array DRACS_DEATH_FILTER_OPTIONS = [
        self::VERIFIED,
        self::NOT_VERIFIED,
        self::VERIFICATION_NEEDED,
        self::IN_REVIEW,
    ];

    /**
     * Returns the translated label for status.
     */
    public function label(): string
    {
        return Lang::get('party_verification.statuses.' . $this->value);
    }

    /**
     * Badge CSS class for list/detail views.
     */
    public function color(): string
    {
        return match ($this) {
            self::VERIFIED => 'badge-green',
            self::VERIFICATION_NEEDED, self::IN_REVIEW => 'badge-yellow',
            self::NOT_VERIFIED => 'badge-red',
            self::VERIFICATION_NOT_NEEDED => 'badge-dark',
        };
    }
}
