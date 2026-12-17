<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Resources\IssueResource;
use App\Models\Issue;
use Illuminate\Http\Request;

/** Kumpulan issue lintas project, termasuk daftar good first issue untuk pemula. */
class IssueController
{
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
