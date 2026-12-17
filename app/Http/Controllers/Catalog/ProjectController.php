<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Maintainer\MaintainerController;
use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Jobs\SyncProject;
use App\Models\Project;
use App\Models\ProjectTag;
use App\Services\GitHub\GitHubClient;
use App\Services\GitHub\UserRepositories;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Katalog project: daftar, filter, pencarian, halaman detail, dan pendaftaran project oleh user. */
class ProjectController
{
    /**
     * User mendaftarkan project: repo publik dibuat otomatis di akun GitHub user (token OAuth
     * dengan scope public_repo) dan README-nya berisi ringkasan. Project mulai nonaktif sampai
     * admin mengaktifkannya; pembuat otomatis menjadi maintainer.
     */
    public function store(Request $request, UserRepositories $repositories, GitHubClient $github)
    {
        $user = $request->user();
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:100'],
            'summary' => ['required', 'string', 'max:300'],
            'category' => ['required', Rule::in(config('contribo.categories'))],
            'difficulty' => ['required', Rule::in(config('contribo.levels'))],
            'tech_stack' => ['nullable', 'array', 'max:15'],
            'tech_stack.*' => ['string', 'max:40'],
        ]);

        if (! $user->github_token || ! $user->github_login) {
            return response()->json(['message' => 'Izinkan akses GitHub dulu agar repo bisa dibuat.', 'code' => 'github_reauth_required'], 409);
        }

        $repoName = Str::limit(Str::slug($data['title']), 90, '') ?: 'project';
        $fullName = "{$user->github_login}/{$repoName}";
        if (Project::where('full_name', $fullName)->exists()) {
            throw ValidationException::withMessages(['title' => 'Project dengan nama ini sudah terdaftar.']);
        }

        $repo = $repositories->create($user->github_token, $repoName, $data['summary']);
        if (($repo['error'] ?? null) === 'exists') {
            throw ValidationException::withMessages(['title' => 'Repo dengan nama ini sudah ada di akun GitHub Anda. Pakai nama lain.']);
        }
        if (($repo['error'] ?? null) === 'unauthorized') {
            $user->forceFill(['github_token' => null])->save();

            return response()->json(['message' => 'Izin GitHub tidak berlaku lagi. Izinkan akses GitHub ulang.', 'code' => 'github_reauth_required'], 409);
        }
        if (isset($repo['error'])) {
            return response()->json(['message' => 'GitHub gagal membuat repo. Coba lagi sebentar lagi.', 'code' => 'github_failed'], 502);
        }

        $fullName = $repo['full_name'];
        $readmeWritten = $repositories->writeReadme($user->github_token, $fullName, $data['title'], $data['summary']);

        $project = DB::transaction(function () use ($data, $user, $fullName, $repo, $repoName) {
            $slug = Project::where('slug', $repoName)->exists() ? $repoName.'-'.Str::lower(Str::random(4)) : $repoName;

            $project = Project::create([
                ...collect($data)->except('tech_stack')->all(),
                'full_name' => $fullName,
                'github_repo_id' => $repo['id'] ?? null,
                'slug' => $slug,
                'is_active' => false,
            ]);
            MaintainerController::syncTags($project, $data['tech_stack'] ?? []);
            $project->maintainers()->attach($user->id);

            return $project;
        });

        $status = $this->repoStatus($project, $repositories, $github);
        SyncProject::dispatch($project->id);

        return response()->json(['data' => [
            ...$project->only(['id', 'slug', 'full_name', 'is_active']),
            ...$status,
            'readme_written' => $readmeWritten,
        ]], 201);
    }

    /**
     * Tombol "Cek repo": memastikan repo ada di GitHub dan apakah GitHub App Contribo sudah
     * dipasang di sana (supaya issue dan PR tersinkron lewat webhook). Hanya maintainer atau admin.
     */
    public function checkRepo(Request $request, Project $project, UserRepositories $repositories, GitHubClient $github)
    {
        abort_unless($request->user()->isAdmin() || $project->isMaintainer($request->user()), 403);

        $status = $this->repoStatus($project, $repositories, $github);
        if ($status['repo_exists']) {
            SyncProject::dispatch($project->id);
        }

        return ['data' => $status];
    }

    /** Status repo + instalasi App; menyimpan id instalasi bila ditemukan. */
    private function repoStatus(Project $project, UserRepositories $repositories, GitHubClient $github): array
    {
        $exists = $repositories->exists($project->full_name);
        $installationId = null;
        $installUrl = null;

        if ($exists) {
            try {
                $installationId = $github->installationIdForRepo($project->full_name);
                $installUrl = $installationId ? null : $github->appInstallUrl();
            } catch (Throwable $e) {
                report($e);
            }
            if ($installationId && (int) $project->github_installation_id !== $installationId) {
                $project->update(['github_installation_id' => $installationId]);
            }
        }

        return [
            'repo_exists' => $exists,
            'repo_url' => $project->repoUrl(),
            'app_installed' => (bool) $installationId,
            'install_url' => $installUrl,
        ];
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
