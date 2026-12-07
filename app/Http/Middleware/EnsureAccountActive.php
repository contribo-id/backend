<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;

class EnsureAccountActive
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()?->suspended_at) {
            throw new ApiException('account_suspended', 'Akun kamu sedang disuspend.', 403);
        }

        return $next($request);
    }
}
