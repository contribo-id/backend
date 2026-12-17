<?php

namespace App\Http\Controllers\Portfolio;

use App\Http\Resources\PullRequestResource;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Portofolio publik dan daftar PR milik pengguna. */
class PortfolioController
{
    public function show(string $login)
    {
        $user = self::publicUser($login);

        return ['data' => Cache::remember("portfolio:{$user->id}", 300, fn () => $this->build($user))];
    }

    public function mine(Request $request)
    {
        return PullRequestResource::collection(
            $request->user()->pullRequests()->with('project')->orderByDesc('opened_at')->paginate(20),
        );
    }

    public function updatePullRequest(Request $request, PullRequest $pullRequest)
    {
        // 404 (bukan 403) agar keberadaan PR orang lain tidak terungkap.
        abort_unless($pullRequest->author_user_id === $request->user()->id, 404);
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        $pullRequest->update(['hidden_at' => $data['hidden'] ? now() : null]);
        Cache::forget("portfolio:{$request->user()->id}");

        return new PullRequestResource($pullRequest->load('project'));
    }

    public static function publicUser(string $login): User
    {
        return User::where('github_login', $login)->where('profile_public', true)->whereNull('suspended_at')->firstOrFail();
    }

    private function build(User $user): array
    {
        $contributions = $user->pullRequests()
            ->where('verification_status', 'verified')->whereNull('hidden_at')
            ->with(['project', 'verifier'])->orderByDesc('merged_at')->get();

        return [
            'user' => [
                ...$user->only(['id', 'github_login', 'name', 'avatar_url', 'cv_url']),
                'areas' => $user->areas ?? [],
                'github_url' => "https://github.com/{$user->github_login}",
            ],
            'summary' => [
                'verified_count' => $contributions->count(),
                'by_category' => $contributions->countBy('project.category'),
            ],
            'contributions' => $contributions->map(fn (PullRequest $pr) => [
                'title' => $pr->title,
                'url' => $pr->url(),
                'project' => $pr->project->title,
                'project_slug' => $pr->project->slug,
                'category' => $pr->project->category,
                'merged_at' => $pr->merged_at,
                'verified_by' => $pr->verifier?->github_login,
            ])->all(),
            'badges' => $user->badges()->get()->map(fn ($b) => [
                'key' => $b->badge,
                ...config("contribo.badges.{$b->badge}", []),
                'awarded_at' => $b->awarded_at,
            ])->all(),
            'testimonials' => $user->testimonials()->whereNull('hidden_at')->with(['mentor', 'project'])->latest()->get()->map(fn ($t) => [
                'id' => $t->id,
                'body' => $t->body,
                'is_recommendation' => $t->is_recommendation,
                'mentor' => $t->mentor?->github_login,
                'project' => $t->project->title,
                'project_slug' => $t->project->slug,
                'created_at' => $t->created_at,
            ])->all(),
        ];
    }
}
