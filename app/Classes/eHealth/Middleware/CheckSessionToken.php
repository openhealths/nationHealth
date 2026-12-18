<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Middleware;

use App\Auth\LogoutRedirect;
use App\Auth\SessionBinder;
use App\Classes\eHealth\EHealth;
use App\Enums\User\LogoutReason;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Http\Middleware\ClearSiteDataOnLogout;
use App\Models\User;
use Closure;
use App\Auth\EHealth\Services\TokenStorage;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class CheckSessionToken
{
    /**
     * Number of minutes of inactivity before automatic logout
     */
    private const int INACTIVITY_LIMIT_MINUTES = 60;

    public function __construct(protected TokenStorage $tokenStorage)
    {
    }

    /**
     * Check the session and redirect to login or respond with a JSON error when it ends.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // Preserve the selected role in sessions created before the key was renamed.
        if (!Session::exists('single_role_login') && Session::exists('first_login_role')) {
            Session::put('single_role_login', Session::get('first_login_role'));
        }
        Session::forget('first_login_role');

        // Skip check
        if ($request->routeIs(['login', 'dev.login', 'logout'])) {
            return $next($request);
        }

        // Guards are checked explicitly: Livewire requests run this middleware before the route's auth middleware
        // switches the default guard, so Auth::check() would only see the web guard there
        $isEHealthSession = Auth::guard('ehealth')->check();

        // Tokens are dropped when eHealth answers 401, leaving the user signed in with nothing to call eHealth with
        if ($isEHealthSession && !$this->tokenStorage->hasBearerToken()) {
            $this->terminateSession();

            return $this->sessionEndedResponse($request, LogoutReason::INVALID_SESSION);
        }

        if ($isEHealthSession || Auth::guard('web')->check()) {
            $lastActivityKey = 'last_activity';
            $lastActivityTime = Session::get($lastActivityKey);
            $now = now()->timestamp;

            // Log out after more than 60 minutes of inactivity; the first request of a session has nothing to compare with
            if ($lastActivityTime !== null && $now - $lastActivityTime > self::INACTIVITY_LIMIT_MINUTES * 60) {
                if ($isEHealthSession) {
                    try {
                        EHealth::auth()->logout($this->tokenStorage->getBearerToken());
                    } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException $exception) {
                        Log::channel('e_health_errors')->error("Error while logout: {$exception->getMessage()}", [
                            'exception' => $exception
                        ]);
                    }
                }

                $this->terminateSession();

                return $this->sessionEndedResponse($request, LogoutReason::SESSION_EXPIRED);
            }

            // Extend the token lifetime if the lifetime is 20 minutes or less
            if ($isEHealthSession && now()->addMinutes(20)->greaterThanOrEqualTo($this->tokenStorage->getExpiresAt())) {
                $refreshed = $this->tokenStorage->refreshBearerToken();

                if (!$refreshed) {
                    $this->terminateSession();

                    return $this->sessionEndedResponse($request, LogoutReason::SESSION_REFRESH_FAILED);
                }
            }

            // Update last activity time after every request
            Session::put($lastActivityKey, $now);
        }

        return $next($request);
    }

    /**
     * Tell the client its session has ended. API calls get a 401 and pages go to the login form.
     *
     * @param  Request  $request
     * @param  LogoutReason  $reason
     * @return Response
     */
    protected function sessionEndedResponse(Request $request, LogoutReason $reason): Response
    {
        ClearSiteDataOnLogout::mark($request);

        if ($request->is('api/*')) {
            return response()->json(['message' => $reason->message()], Response::HTTP_UNAUTHORIZED);
        }

        return LogoutRedirect::toLogin($reason);
    }

    /**
     * End the current session, dropping the binding that ties it to the user so no stale session is left behind on the user record.
     *
     * @return void
     */
    private function terminateSession(): void
    {
        $user = Auth::guard('ehealth')->user() ?? Auth::guard('web')->user();

        if ($user instanceof User) {
            new SessionBinder()->release($user);
        }

        Auth::logout();
        Session::flush();
    }
}
