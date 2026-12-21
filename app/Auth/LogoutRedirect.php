<?php

declare(strict_types=1);

namespace App\Auth;

use App\Enums\User\LogoutReason;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\App;

class LogoutRedirect
{
    protected const int LIFETIME_MINUTES = 2;

    /**
     * Clear-Site-Data can remove even the new session cookie. Send the signed reason
     * directly to the login form so a Livewire background request cannot consume it.
     *
     * @param  LogoutReason|null  $reason
     * @return RedirectResponse
     */
    public static function toLogin(?LogoutReason $reason = null): RedirectResponse
    {
        $route = App::isLocal() ? 'dev.login' : 'mis.login';

        if ($reason === null) {
            return redirect()->route($route);
        }

        return redirect()->temporarySignedRoute(
            $route,
            now()->addMinutes(self::LIFETIME_MINUTES),
            ['reason' => $reason->value]
        );
    }
}
