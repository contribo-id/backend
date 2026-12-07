<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\Portfolio\AccountLinker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/** Login lewat OAuth GitHub. Token pengguna hanya dipakai sekali untuk membaca profil. */
class GitHubAuthController
{
    public function redirect()
    {
        return Socialite::driver('github')->scopes(['read:user', 'user:email'])->redirect();
    }

    public function callback(Request $request, AccountLinker $linker)
    {
        if ($request->has('error')) {
            return $this->backToFrontend('error', 'denied');
        }

        try {
            $github = Socialite::driver('github')->user();
        } catch (Throwable $e) {
            report($e);

            return $this->backToFrontend('error', 'failed');
        }

        $user = User::firstOrNew(['github_id' => $github->getId()]);
        $user->fill([
            'github_login' => $github->getNickname(),
            'name' => $github->getName() ?: $github->getNickname(),
            'email' => $github->getEmail(),
            'avatar_url' => $github->getAvatar(),
        ])->save();

        if ($user->suspended_at) {
            return $this->backToFrontend('error', 'suspended');
        }

        // PR yang dikirim sebelum mendaftar ditautkan ke akun ini.
        $linker->link($user);

        Auth::login($user);
        $request->session()->regenerate();

        return $this->backToFrontend('ok');
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    // Tujuan redirect selalu dari konfigurasi, tidak pernah dari parameter request.
    private function backToFrontend(string $status, ?string $reason = null)
    {
        $query = http_build_query(array_filter(['status' => $status, 'reason' => $reason]));

        return redirect()->away(rtrim(config('contribo.frontend_url'), '/')."/auth/callback?{$query}");
    }
}
