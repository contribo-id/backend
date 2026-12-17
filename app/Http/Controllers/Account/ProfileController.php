<?php

namespace App\Http\Controllers\Account;

use App\Models\User;
use App\Services\GitHub\GitHubClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/** Profil milik pengguna sendiri: onboarding, pengaturan, data GitHub, ekspor, dan hapus akun. */
class ProfileController
{
    public function show(Request $request)
    {
        return ['data' => $this->present($request->user())];
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'consent' => ['sometimes', 'accepted'],
            'areas' => ['sometimes', 'array', 'min:1', 'max:2'],
            'areas.*' => [Rule::in(config('contribo.categories')), 'distinct'],
            'level' => ['sometimes', Rule::in(config('contribo.levels'))],
            'profile_public' => ['sometimes', 'boolean'],
            'cv_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
        ]);

        $user = $request->user();
        $user->fill($data);
        if (isset($data['consent'])) {
            $user->consented_at ??= now();
        }
        $user->save();
        Cache::forget("portfolio:{$user->id}");

        return ['data' => $this->present($user)];
    }

    /** Statistik publik dari GitHub, di-cache agar hemat rate limit. */
    public function github(Request $request, GitHubClient $client)
    {
        $login = $request->user()->github_login;

        try {
            $profile = Cache::remember("github-profile:{$login}", 3600, fn () => $client->get('/users/'.rawurlencode($login), critical: false));
        } catch (Throwable $e) {
            report($e);
            abort(503, 'Data GitHub sedang tidak bisa diambil.');
        }

        return ['data' => collect($profile)->only(['login', 'html_url', 'bio', 'company', 'location', 'public_repos', 'followers', 'following', 'created_at'])];
    }

    public function export(Request $request)
    {
        $user = $request->user();

        return response()->json(['data' => [
            'user' => $this->present($user),
            'claims' => $user->claims()->get(),
            'pull_requests' => $user->pullRequests()->get(),
            'testimonials' => $user->testimonials()->get(),
            'badges' => $user->badges()->get(),
            'threads' => DB::table('threads')->where('user_id', $user->id)->get(),
            'replies' => DB::table('replies')->where('user_id', $user->id)->get(),
        ]])->header('Content-Disposition', 'attachment; filename="contribo-data.json"');
    }

    public function destroy(Request $request)
    {
        $user = $request->user();
        $request->validate(['confirm_login' => ['required', Rule::in([$user->github_login])]]);

        // Logout dulu agar framework tidak menyimpan ulang user yang sudah dihapus.
        Auth::guard('web')->logout();

        DB::transaction(function () use ($user) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->notifications()->delete();
            // Klaim, follow, badge, dan keanggotaan ikut terhapus lewat foreign key.
            User::whereKey($user->id)->delete();
        });
        Cache::forget("portfolio:{$user->id}");

        if ($request->hasSession()) {
            $request->session()->invalidate();
        }

        return response()->noContent();
    }

    private function present(User $user): array
    {
        return [
            ...$user->only(['id', 'github_login', 'name', 'email', 'avatar_url', 'cv_url', 'role', 'level', 'profile_public']),
            'areas' => $user->areas ?? [],
            'onboarded' => $user->isOnboarded(),
            // false untuk user lama yang belum memberi izin membuat repo; frontend meminta login GitHub ulang.
            'github_repo_access' => ! empty($user->github_token),
            'maintained_project_ids' => $user->maintainedProjects()->pluck('projects.id'),
        ];
    }
}
