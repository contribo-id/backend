<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Header keamanan dasar untuk semua respons API (docs/03 §4.4). CSP diatur di SPA. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // HSTS hanya bermakna lewat HTTPS; di localhost akan mengganggu pengembangan.
        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
