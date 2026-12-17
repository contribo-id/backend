<?php

namespace App\Http\Controllers\Auth;

use App\Http\Middleware\EnsureAdminPasswordSession;
use App\Models\User;
use App\Services\Portfolio\AccountLinker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/** Login user lewat OAuth GitHub. Admin memakai autentikasi password lokal Laravel. */
class GitHubAuthController
{
    private const FRONTEND_URL_SESSION_KEY = 'contribo.oauth.frontend_url';

    public function redirect(Request $request)
    {
        $requestedFrontendUrl = $request->query('frontend_url');
        $frontendUrl = is_string($requestedFrontendUrl)
            ? rtrim($requestedFrontendUrl, '/')
            : null;

        if (! $frontendUrl || ! in_array($frontendUrl, config('contribo.frontend_redirect_urls', []), true)) {
            $frontendUrl = rtrim(config('contribo.frontend_url'), '/');
        }

        $request->session()->put(self::FRONTEND_URL_SESSION_KEY, $frontendUrl);

        return Socialite::driver('github')->scopes(['read:user', 'user:email', 'public_repo'])->redirect();
    }

    public function callback(Request $request, AccountLinker $linker)
    {
        if ($request->has('error')) {
            return $this->backToFrontend($request, 'error', 'denied');
        }

        try {
            $github = Socialite::driver('github')->user();
        } catch (Throwable $e) {
            report($e);

            return $this->backToFrontend($request, 'error', 'failed');
        }

        $user = User::firstOrNew(['github_id' => $github->getId()]);
        $user->fill([
            'github_login' => $github->getNickname(),
            'name' => $github->getName() ?: $github->getNickname(),
            'email' => $github->getEmail(),
            'avatar_url' => $github->getAvatar(),
        ]);
        // Token (scope public_repo) dipakai membuatkan repo project atas nama user; tersimpan terenkripsi.
        $user->github_token = $github->token;
        $user->save();

        if ($user->suspended_at) {
            return $this->backToFrontend($request, 'error', 'suspended');
        }

        if ($user->isAdmin()) {
            return $this->backToFrontend($request, 'error', 'admin_password_required');
        }

        // PR yang dikirim sebelum mendaftar ditautkan ke akun ini.
        $linker->link($user);

        $request->session()->forget(EnsureAdminPasswordSession::SESSION_KEY);
        Auth::login($user);
        $request->session()->regenerate();

        return $this->backToFrontend($request, 'ok');
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    private function backToFrontend(Request $request, string $status, ?string $reason = null)
    {
        $frontendUrl = $request->session()->pull(self::FRONTEND_URL_SESSION_KEY);
        $allowedUrls = config('contribo.frontend_redirect_urls', []);

        if (! is_string($frontendUrl) || ! in_array($frontendUrl, $allowedUrls, true)) {
            $frontendUrl = rtrim(config('contribo.frontend_url'), '/');
        }

        if (in_array($frontendUrl, config('contribo.local_frontend_origins', []), true)) {
            config(['session.same_site' => 'none']);
        }

        $query = http_build_query(array_filter(['status' => $status, 'reason' => $reason]));

        return redirect()->away($frontendUrl."/auth/callback?{$query}");
    }
}
