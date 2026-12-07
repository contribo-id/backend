<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Memastikan request webhook benar-benar dari GitHub (HMAC SHA-256 atas body mentah). */
class VerifyGitHubSignature
{
    private const MAX_BYTES = 1_048_576;

    public function handle(Request $request, Closure $next)
    {
        abort_if((int) $request->header('Content-Length') > self::MAX_BYTES, 413);

        $body = $request->getContent();
        abort_if(strlen($body) > self::MAX_BYTES, 413);

        $secret = (string) config('services.github_app.webhook_secret');
        abort_if($secret === '', 503, 'Webhook belum dikonfigurasi.'); // gagal tertutup

        $expected = 'sha256='.hash_hmac('sha256', $body, $secret);
        abort_unless(hash_equals($expected, (string) $request->header('X-Hub-Signature-256')), 401);

        return $next($request);
    }
}
