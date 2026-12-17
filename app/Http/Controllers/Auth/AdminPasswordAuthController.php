<?php

namespace App\Http\Controllers\Auth;

use App\Http\Middleware\EnsureAdminPasswordSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * Login admin dengan email + password (autentikasi lokal Laravel). User biasa tidak lewat sini:
 * mereka masuk lewat GitHub (GitHubAuthController).
 */
class AdminPasswordAuthController
{
    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        abort_unless($request->hasSession(), 419, 'Cookie sesi dan CSRF tidak tersedia.');

        // limit(2): bila email kembar (tidak seharusnya), login ditolak daripada memilih salah satu.
        $admins = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($credentials['email'])])
            ->where('role', 'admin')
            ->whereNull('suspended_at')
            ->limit(2)
            ->get();

        $admin = $admins->count() === 1 ? $admins->first() : null;

        if (! $admin?->password || ! Hash::check($credentials['password'], $admin->password)) {
            return response()->json(['message' => 'Email atau password admin salah.'], 401);
        }

        Auth::guard('web')->login($admin);
        $request->session()->regenerate();
        $request->session()->put(EnsureAdminPasswordSession::SESSION_KEY, true);

        return response()->noContent();
    }
}
