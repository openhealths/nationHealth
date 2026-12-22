<?php

declare(strict_types=1);

namespace App\Livewire\Actions;

use App\Auth\LogoutRedirect;
use App\Auth\SessionBinder;
use App\Classes\eHealth\EHealth;
use App\Enums\User\LogoutReason;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Http\Middleware\ClearSiteDataOnLogout;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

class Logout
{
    /**
     * Log the current user out of the application.
     *
     * @param  bool  $redirect
     * @param  LogoutReason|null  $reason
     * @return RedirectResponse|true
     */
    public function __invoke(bool $redirect = true, ?LogoutReason $reason = null): RedirectResponse|true
    {
        $accessToken = Session::get(config('ehealth.api.oauth.bearer_token'));

        if (Auth::guard('ehealth')->check() && is_string($accessToken) && $accessToken !== '') {
            try {
                EHealth::auth()->logout($accessToken);
            } catch (EHealthException|EHealthConnectionException $exception) {
                // Log the error but don't prevent logout
                Log::channel('e_health_errors')->error("Error while logout: {$exception->getMessage()}", [
                    'exception' => $exception,
                    'user_id' => Auth::id()
                ]);
            }
        }

        $user = Auth::guard('ehealth')->user() ?? Auth::guard('web')->user();

        if ($user instanceof User) {
            new SessionBinder()->release($user);
        }

        $sessionId = request()->session()->getId();

        if (config('session.driver') === 'database') {
            Session::getHandler()->destroy($sessionId);
        }

        Auth::logout();

        Session::invalidate();
        Session::regenerateToken();

        ClearSiteDataOnLogout::mark(request());

        return $redirect ? LogoutRedirect::toLogin($reason) : true;
    }
}
