<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Portfolio\PortfolioController;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\Project;
use App\Models\PullRequest;
use Illuminate\Support\Facades\Cache;

/** Angka ringkas dan activity heatmap (hitungan per hari selama 365 hari). */
class MetricsController
{
    public function platform()
    {
        return ['data' => Cache::remember('metrics:platform', 300, function () {
            $projects = Project::active()->select('id');

            return [
                'projects' => Project::active()->count(),
                ...$this->counts(
                    PullRequest::whereIn('project_id', $projects),
                    Issue::whereIn('project_id', $projects),
                ),
                'heatmap' => $this->heatmap(Activity::whereIn('project_id', $projects)),
            ];
        })];
    }

    public function project(Project $project)
    {
        return ['data' => Cache::remember("metrics:project:{$project->id}", 300, fn () => [
            ...$this->counts(PullRequest::where('project_id', $project->id), Issue::where('project_id', $project->id)),
            'followers' => $project->followers()->count(),
            'heatmap' => $this->heatmap(Activity::where('project_id', $project->id)),
        ])];
    }

    public function user(string $login)
    {
        $user = PortfolioController::publicUser($login);
        $visible = Activity::where('actor_github_id', $user->github_id)->whereIn('project_id', Project::active()->select('id'));

        return ['data' => ['heatmap' => $this->heatmap($visible)]];
    }

    private function counts($pullRequests, $issues): array
    {
        return [
            'contributors' => (clone $pullRequests)->where('state', 'merged')->distinct()->count('author_github_id'),
            'merged_pull_requests' => (clone $pullRequests)->where('state', 'merged')->count(),
            'open_pull_requests' => (clone $pullRequests)->where('state', 'open')->count(),
            'open_issues' => $issues->where('state', 'open')->count(),
        ];
    }

    private function heatmap($activities)
    {
        return $activities->where('occurred_at', '>=', now()->subDays(365))
            ->selectRaw('date(occurred_at) as day, count(*) as total')
            ->groupByRaw('date(occurred_at)')->orderBy('day')->toBase()->get()
            ->map(fn ($row) => ['date' => $row->day, 'count' => (int) $row->total])->all();
    }
}
