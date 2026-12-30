<?php

declare(strict_types=1);

use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

Broadcast::channel('App.Models.User.{id}', static function (User $user, string $id): bool {
    return (string) $user->getKey() === $id;
});

Broadcast::channel('sync.{entity}', static function (User $user, LegalEntity $entity): bool {
    return $user->can('access', $entity);
}, ['guards' => ['ehealth']]);
