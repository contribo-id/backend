<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Maintainer\MaintainerController;
use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Jobs\SyncProject;
use App\Models\Project;
use App\Models\ProjectTag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Katalog project: daftar, filter, pencarian, halaman detail, dan pendaftaran project oleh user. */
class ProjectController
{
    /**
     * User yang sudah onboarding mendaftarkan repo di org GitHub resmi. Project mulai nonaktif
     * (tidak tampil di katalog) sampai admin mengaktifkannya; pembuat otomatis menjadi maintainer.
     */
    public function store(Request $request)
    {
        $org = preg_quote(config('contribo.github_org'), '/');
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:140', "regex:/^{$org}\\/[A-Za-z0-9._-]+$/", 'unique:projects,full_name'],
            'title' => ['required', 'string', 'max:120'],
            'summary' => ['required', 'string', 'max:300'],
            'category' => ['required', Rule::in(config('contribo.categories'))],
            'difficulty' => ['required', Rule::in(config('contribo.levels'))],
            'estimated_effort_hours' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'tech_stack' => ['nullable', 'array', 'max:15'],
            'tech_stack.*' => ['string', 'max:40'],
        ]);

        $project = DB::transaction(function () use ($data, $request) {
            $base = Str::slug(Str::after($data['full_name'], '/')) ?: 'project';
            $slug = Project::where('slug', $base)->exists() ? $base.'-'.Str::lower(Str::random(4)) : $base;

            $project = Project::create([...collect($data)->except('tech_stack')->all(), 'slug' => $slug, 'is_active' => false]);
            MaintainerController::syncTags($project, $data['tech_stack'] ?? []);
            $project->maintainers()->attach($request->user()->id);

            return $project;
        });

        SyncProject::dispatch($project->id);

        return response()->json(['data' => $project->only(['id', 'slug', 'full_name', 'is_active'])], 201);
    }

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
