<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocalFrontendSessionCookiePolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        if (self::isLocalFrontendRequest($request)) {
            config(['session.same_site' => 'none']);
        }

        return $next($request);
    }

    public static function isLocalFrontendRequest(Request $request): bool
    {
        $origin = $request->headers->get('origin');

        return is_string($origin)
            && in_array($origin, config('contribo.local_frontend_origins', []), true);
    }
}
