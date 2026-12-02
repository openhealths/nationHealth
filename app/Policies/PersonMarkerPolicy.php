<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class PersonMarkerPolicy
{
    /**
     * Determine whether the user can view the markers of the patient.
     */
    public function view(User $user): Response
    {
        if ($user->cannot('person_marker:read')) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can set and cancel the markers of the patient.
     */
    public function update(User $user): Response
    {
        if ($user->cannot('person_marker:write')) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }
}
