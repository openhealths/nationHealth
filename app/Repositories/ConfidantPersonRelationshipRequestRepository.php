<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\Person\ConfidantPersonRelationshipRequestStatus;
use App\Models\ConfidantPersonRelationshipRequest;
use App\Models\Person\Person;

class ConfidantPersonRelationshipRequestRepository
{
    /**
     * Save the confidant person relationship requests of the person as the registry lists them.
     *
     * The list is read whole, so a request still awaiting the user that is missing from it is unknown to the registry:
     * it can no longer be approved or signed and is removed. The finished ones are kept as they are.
     *
     * @param  Person  $person
     * @param  array  $requests
     * @return void
     */
    public function sync(Person $person, array $requests): void
    {
        $person->confidantPersonRelationshipRequests()
            ->whereIn('status', ConfidantPersonRelationshipRequestStatus::awaitingUser())
            ->whereNotIn('uuid', array_column($requests, 'uuid'))
            ->delete();

        foreach ($requests as $requestData) {
            ConfidantPersonRelationshipRequest::updateOrCreate(
                [
                    'person_id' => $person->id,
                    'uuid' => $requestData['uuid'],
                ],
                $requestData,
            );
        }
    }
}
