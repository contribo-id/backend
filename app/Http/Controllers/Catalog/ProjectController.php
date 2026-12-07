<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\ProjectTag;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Katalog project: daftar, filter, pencarian, dan halaman detail. */
class ProjectController
{
    public function filters()
    {
        return ['data' => [
            'categories' => config('contribo.categories'),
            'difficulties' => config('contribo.levels'),
            'tags' => ProjectTag::whereIn('project_id', Project::active()->select('id'))->distinct()->orderBy('name')->pluck('name'),
        ]];
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in(config('contribo.categories'))],
            'difficulty' => ['nullable', Rule::in(config('contribo.levels'))],
            'tags' => ['nullable', 'array', 'max:5'],
            'tags.*' => ['string', 'max:40'],
            'good_first_issue' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = $this->withCounts(Project::active()->with('tags'))
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($filters['difficulty'] ?? null, fn ($q, $v) => $q->where('difficulty', $v))
            ->when($filters['q'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('summary', 'like', $like));
            })
            ->when($request->boolean('good_first_issue'), fn ($q) => $q->whereHas('issues', fn ($i) => $i->where('state', 'open')->where('is_good_first', true)));

        // Setiap tag yang dipilih harus dimiliki project (AND).
        foreach ($filters['tags'] ?? [] as $tag) {
            $query->whereHas('tags', fn ($t) => $t->where('name', mb_strtolower($tag)));
        }

        return ProjectResource::collection($query->orderBy('title')->paginate($filters['per_page'] ?? 20)->withQueryString());
    }

    public function show(Request $request, Project $project)
    {
        $project = $this->withCounts(Project::with(['tags', 'maintainers']))->findOrFail($project->id);
        $user = $request->user('sanctum');

        return ['data' => [
            ...(new ProjectResource($project))->toArray($request),
            'description' => $project->description,
            'contribution_steps' => $project->steps(),
            'chat' => $project->chat_url ? ['platform' => $project->chat_platform, 'url' => $project->chat_url] : null,
            'maintainers' => $project->maintainers->map(fn ($m) => [
                'github_login' => $m->github_login,
                'name' => $m->name,
                'avatar_url' => $m->avatar_url,
                'mentoring_hours' => $m->pivot->mentoring_hours,
                'office_hours' => $m->pivot->office_hours,
            ]),
            'follower_count' => $project->followers()->count(),
            'is_following' => $user ? $project->followers()->whereKey($user->id)->exists() : false,
            'synced_at' => $project->synced_at,
        ]];
    }

    public function issues(Request $request, Project $project)
    {
        $issues = $project->issues()->with('project')->where('state', 'open')
            ->when($request->boolean('good_first_issue'), fn ($q) => $q->where('is_good_first', true))
            ->withExists(['claims as is_claimed' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('is_good_first')->orderByDesc('github_updated_at')
            ->paginate(20)->withQueryString();

        return IssueResource::collection($issues);
    }

    private function withCounts($query)
    {
        return $query->withCount([
            'issues as open_issue_count' => fn ($q) => $q->where('state', 'open'),
            'issues as good_first_issue_count' => fn ($q) => $q->where('state', 'open')->where('is_good_first', true),
        ]);
    }
}
