<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ClearSiteDataOnLogout
{
    /**
     * Mark the request so the middleware adds the Clear-Site-Data header to the final response.
     *
     * @param  Request  $request
     * @return void
     */
    public static function mark(Request $request): void
    {
        $request->attributes->set(self::class, true);
    }

    /**
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Livewire returns its own JSON response, even when the action returns a redirect.
        if ($request->attributes->getBoolean(self::class)) {
            $response->headers->set('Clear-Site-Data', '"cache", "cookies", "storage"');
        }

        return $response;
    }
}
