<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;

/** Aksi yang menulis data publik butuh persetujuan privasi dan bidang minat lebih dulu. */
class EnsureOnboarded
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->user()->isOnboarded()) {
            throw new ApiException('consent_required', 'Selesaikan onboarding terlebih dahulu.', 403);
        }

        return $next($request);
    }
}
