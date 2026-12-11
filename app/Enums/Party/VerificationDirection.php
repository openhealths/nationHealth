<?php

declare(strict_types=1);

namespace App\Enums\Party;

use App\Traits\EnumUtils;
use Illuminate\Support\Facades\Lang;

/**
 * Party verification directions returned in details of the Get Party Verification Details and Statuses List operations.
 *
 * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/GET/api/parties/{id}/verification
 */
enum VerificationDirection: string
{
    use EnumUtils;

    case DRFO = 'drfo';
    case DRACS_DEATH = 'dracs_death';
    case MVS_PASSPORT = 'mvs_passport';
    case DMS_PASSPORT = 'dms_passport';
    case DRACS_NAME_CHANGE = 'dracs_name_change';

    /**
     * Returns the translated label of the direction.
     */
    public function label(): string
    {
        return Lang::get('party_verification.types.' . $this->value);
    }
}
