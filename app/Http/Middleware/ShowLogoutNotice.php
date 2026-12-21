<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\User\LogoutReason;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ShowLogoutNotice
{
    /**
     * Show a valid temporary notice without restricting access to the login form.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->query('reason');

        if (\is_string($code) && $request->query('expires') && $request->hasValidSignature()) {
            $reason = LogoutReason::tryFrom($code);

            if ($reason !== null) {
                $request->session()->now($reason->type(), $reason->message());
            }
        }

        return $next($request);
    }
}
