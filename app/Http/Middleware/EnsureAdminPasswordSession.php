<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;

class EnsureAdminPasswordSession
{
    public const SESSION_KEY = 'admin_password_authenticated';

    public function handle(Request $request, Closure $next)
    {
        if (
            $request->user()?->isAdmin()
            && (! $request->hasSession() || $request->session()->get(self::SESSION_KEY) !== true)
        ) {
            throw new ApiException(
                'admin_password_required',
                'Akun admin perlu masuk menggunakan username dan password.',
                403,
            );
        }

        return $next($request);
    }
}
