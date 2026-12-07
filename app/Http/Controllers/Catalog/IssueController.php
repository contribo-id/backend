<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Resources\IssueResource;
use App\Models\Issue;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Kumpulan issue lintas project, termasuk daftar good first issue untuk pemula. */
class IssueController
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'category' => ['nullable', Rule::in(config('contribo.categories'))],
            'difficulty' => ['nullable', Rule::in(config('contribo.levels'))],
            'tag' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:100'],
            'good_first_issue' => ['nullable', 'boolean'],
            'available' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $issues = $this->visible()
            ->where('state', 'open')
            ->when($filters['difficulty'] ?? null, fn ($q, $v) => $q->where('difficulty', $v))
            ->when($request->boolean('good_first_issue'), fn ($q) => $q->where('is_good_first', true))
            ->when($request->boolean('available', true), fn ($q) => $q->whereDoesntHave('claims', fn ($c) => $c->where('status', 'active')))
            ->when($filters['category'] ?? null, fn ($q, $v) => $this->whereArea($q, [$v]))
            ->when($filters['tag'] ?? null, fn ($q, $v) => $q->whereHas('project.tags', fn ($t) => $t->where('name', mb_strtolower($v))))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('title', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->orderByDesc('github_updated_at')
            ->paginate($filters['per_page'] ?? 20)->withQueryString();

        return IssueResource::collection($issues);
    }

    /**
     * Pencocokan deterministik (docs/03 §2.4): bidang pengguna, level paling tinggi satu tingkat
     * di atasnya, terbuka, dan belum diklaim. Issue tanpa level tidak direkomendasikan.
     */
    public function recommended(Request $request)
    {
        $user = $request->user();
        $levels = config('contribo.levels');
        $allowed = array_slice($levels, 0, array_search($user->level, $levels, true) + 2);

        $issues = $this->whereArea($this->visible(), $user->areas ?? [])
            ->where('state', 'open')
            ->whereIn('difficulty', $allowed)
            ->whereDoesntHave('claims', fn ($c) => $c->where('status', 'active'))
            ->orderByDesc('github_updated_at')
            ->paginate(20);

        return IssueResource::collection($issues);
    }

    public function show(int $issue)
    {
        return new IssueResource($this->visible()->findOrFail($issue));
    }

    private function whereArea($query, array $areas)
    {
        return $query->where(fn ($q) => $q->whereIn('area', $areas)
            ->orWhere(fn ($fallback) => $fallback->whereNull('area')->whereHas('project', fn ($p) => $p->whereIn('category', $areas))));
    }

    private function visible()
    {
        return Issue::query()->with('project')
            ->whereHas('project', fn ($q) => $q->where('is_active', true))
            ->withExists(['claims as is_claimed' => fn ($q) => $q->where('status', 'active')]);
    }
}
