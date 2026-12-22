<?php

declare(strict_types=1);

namespace App\Enums\Person;

use App\Traits\EnumUtils;

/**
 * Action a confidant person relationship request was created with. It comes back with the request itself and
 * tells apart what a signed request means: a relationship that starts, one whose documents change and one that ends.
 *
 * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/persons/sign-confidant-person-relationship-request
 */
enum ConfidantPersonRelationshipRequestAction: string
{
    use EnumUtils;

    case INSERT = 'INSERT';
    case UPDATE = 'UPDATE';
    case DEACTIVATE = 'DEACTIVATE';

    public function label(): string
    {
        return match ($this) {
            self::INSERT => __('patients.activate_relationship'),
            self::UPDATE => __('patients.update_relationship_documents'),
            self::DEACTIVATE => __('patients.deactivate_relationship'),
        };
    }
}
