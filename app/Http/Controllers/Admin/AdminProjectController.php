<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Maintainer\MaintainerController;
use App\Jobs\SyncProject;
use App\Models\Project;
use App\Models\ProjectProposal;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Portfolio\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Pendaftaran project, penetapan maintainer, dan keputusan atas usulan. */
class AdminProjectController
{
    public function index()
    {
        // Maintainer ikut dimuat agar panel admin menampilkan siapa yang sekarang mengelola project.
        return Project::with(['tags', 'maintainers:id,github_login,name'])->orderBy('title')->paginate(50);
    }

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

        $project = DB::transaction(function () use ($data) {
            $base = Str::slug(Str::after($data['full_name'], '/')) ?: 'project';
            $slug = Project::where('slug', $base)->exists() ? $base.'-'.Str::lower(Str::random(4)) : $base;

            // Belum aktif sampai admin menetapkan maintainer dan mengaktifkannya.
            $project = Project::create([...collect($data)->except('tech_stack')->all(), 'slug' => $slug, 'is_active' => false]);
            MaintainerController::syncTags($project, $data['tech_stack'] ?? []);

            return $project;
        });

        SyncProject::dispatch($project->id);

        return response()->json(['data' => $project->only(['id', 'slug', 'full_name', 'is_active'])], 201);
    }

    public function update(Request $request, Project $project)
    {
        $project->update($request->validate([
            'title' => ['sometimes', 'string', 'max:120'],
            'category' => ['sometimes', Rule::in(config('contribo.categories'))],
            'is_active' => ['sometimes', 'boolean'],
        ]));

        // PR yang sudah disahkan saat project belum aktif dievaluasi ulang.
        if ($project->wasChanged('is_active') && $project->is_active) {
            PullRequest::where('project_id', $project->id)->whereNotNull('valid_by')->where('verification_status', 'pending')
                ->get()->each(fn (PullRequest $pr) => app(VerificationService::class)->refresh($pr));
        }

        return ['data' => $project->only(['id', 'slug', 'title', 'category', 'is_active'])];
    }

    public function maintainers(Request $request, Project $project)
    {
        $data = $request->validate([
            'logins' => ['present', 'array', 'max:20'],
            'logins.*' => ['string', 'distinct', 'exists:users,github_login'],
        ]);

        $project->maintainers()->sync(User::whereIn('github_login', $data['logins'])->pluck('id'));

        return response()->noContent();
    }

    public function proposals(Request $request)
    {
        return ProjectProposal::with('user:id,github_login')->where('status', $request->query('status', 'pending'))->oldest()->paginate(20);
    }

    public function decide(Request $request, ProjectProposal $proposal)
    {
        $proposal->update($request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]));

        return ['data' => $proposal];
    }
}
