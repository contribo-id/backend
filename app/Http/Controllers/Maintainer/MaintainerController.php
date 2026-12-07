<?php

namespace App\Http\Controllers\Maintainer;

use App\Http\Resources\PullRequestResource;
use App\Jobs\SyncProject;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Portfolio\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Antrean review, verifikasi PR, dan pengelolaan project oleh maintainernya. */
class MaintainerController
{
    public function pullRequests(Request $request)
    {
        $state = $request->validate(['state' => ['nullable', Rule::in(['open', 'merged', 'closed'])]])['state'] ?? 'open';

        // Yang paling lama menunggu tampil lebih dulu.
        $pullRequests = PullRequest::with('project')
            ->whereIn('project_id', $request->user()->maintainedProjects()->pluck('projects.id'))
            ->where('state', $state)->orderBy('opened_at')->paginate(20)->withQueryString();

        return PullRequestResource::collection($pullRequests);
    }

    public function verify(Request $request, PullRequest $pullRequest, VerificationService $verification)
    {
        abort_unless($verification->canJudge($pullRequest, $request->user()), 403);
        $decision = $request->validate(['decision' => ['required', Rule::in(['valid', 'invalid', 'reset'])]])['decision'];
        abort_if($decision === 'valid' && $pullRequest->state !== 'merged', 422, 'Hanya PR yang sudah merged yang bisa diverifikasi.');

        $pullRequest->update([
            'valid_by' => $decision === 'valid' ? $request->user()->id : null,
            'invalid_by' => $decision === 'invalid' ? $request->user()->id : null,
        ]);
        $verification->refresh($pullRequest);

        return new PullRequestResource($pullRequest->load('project'));
    }

    public function updateProject(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);

        $data = $request->validate([
            'summary' => ['sometimes', 'string', 'max:300'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'difficulty' => ['sometimes', Rule::in(config('contribo.levels'))],
            'estimated_effort_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'tech_stack' => ['sometimes', 'array', 'max:15'],
            'tech_stack.*' => ['string', 'max:40'],
            'contributing_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
            'chat_platform' => ['nullable', 'required_with:chat_url', Rule::in(config('contribo.chat_platforms'))],
            'chat_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
            'contribution_steps' => ['sometimes', 'nullable', 'array', 'max:15'],
            'contribution_steps.*' => ['string', 'max:200'],
            'mentoring_hours' => ['sometimes', 'nullable', 'string', 'max:200'],
            'office_hours' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $project->update(collect($data)->except(['tech_stack', 'mentoring_hours', 'office_hours'])->all());

        if (isset($data['tech_stack'])) {
            self::syncTags($project, $data['tech_stack']);
        }

        // Jam mentoring melekat pada maintainer yang mengisinya.
        $own = collect($data)->only(['mentoring_hours', 'office_hours'])->all();
        if ($own && $project->isMaintainer($request->user())) {
            $project->maintainers()->updateExistingPivot($request->user()->id, $own);
        }

        return response()->noContent();
    }

    public function members(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);
        $data = $request->validate([
            'logins' => ['present', 'array', 'max:50'],
            'logins.*' => ['string', 'distinct', 'exists:users,github_login'],
        ]);

        $project->members()->sync(User::whereIn('github_login', $data['logins'])->pluck('id'));

        return response()->noContent();
    }

    public function sync(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);
        SyncProject::dispatch($project->id);

        return response()->json(['status' => 'queued'], 202);
    }

    public static function syncTags(Project $project, array $names): void
    {
        $names = collect($names)->map(fn ($n) => mb_strtolower(trim($n)))->filter()->unique();

        $project->tags()->delete();
        $project->tags()->createMany($names->map(fn ($name) => ['name' => $name])->all());
    }

    private function authorizeProject(Request $request, Project $project): void
    {
        abort_unless($request->user()->isAdmin() || $project->isMaintainer($request->user()), 403);
    }
}
