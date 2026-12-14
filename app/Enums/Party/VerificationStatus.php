<?php

declare(strict_types=1);

namespace App\Enums\Party;

use App\Traits\EnumUtils;
use Illuminate\Support\Facades\Lang;

/**
 * Displays the general (cumulative) verification status of Party.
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
    case CHANGES_NEEDED = 'CHANGES_NEEDED';

    /**
     * eHealth dictionary of party verification status labels.
     */
    public const string DICTIONARY = 'PARTY_VERIFICATION_STATUSES';

    /**
     * eHealth dictionary of party verification status reason labels.
     */
    public const string REASONS_DICTIONARY = 'PARTY_VERIFICATION_STATUS_REASONS';

    /**
     * Values of the verification_status filter of the Get Party Verification Statuses List operation.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/GET/api/parties/verifications
     */
    public const array LIST_FILTER_STATUSES = [
        self::VERIFIED,
        self::NOT_VERIFIED,
        self::VERIFICATION_NEEDED,
        self::CHANGES_NEEDED,
    ];

    /**
     * Statuses offered by the DRACS death status filter of the verification list.
     */
    public const array DRACS_DEATH_FILTER_OPTIONS = [
        self::VERIFIED,
        self::NOT_VERIFIED,
        self::VERIFICATION_NEEDED,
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
            self::VERIFICATION_NEEDED, self::IN_REVIEW, self::CHANGES_NEEDED => 'badge-yellow',
            self::NOT_VERIFIED => 'badge-red',
            self::VERIFICATION_NOT_NEEDED => 'badge-dark',
        };
    }
}
