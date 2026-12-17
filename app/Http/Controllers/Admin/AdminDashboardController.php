<?php

namespace App\Http\Controllers\Admin;

use App\Models\Activity;
use App\Models\Issue;
use App\Models\IssueClaim;
use App\Models\Project;
use App\Models\ProjectProposal;
use App\Models\PullRequest;
use App\Models\Reply;
use App\Models\Report;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Data untuk dashboard admin: berapa banyak user, project open source yang sedang berjalan,
 * dan seberapa aktif platform. Hanya membaca; tidak mengubah data apa pun.
 *
 * "Berjalan" berarti project aktif (is_active). "Aktif" untuk user berarti dalam 30 hari terakhir
 * ia mengklaim issue, membuat PR, atau menulis thread/balasan di forum.
 */
class AdminDashboardController
{
    /** Jumlah hari untuk peta aktivitas dan jendela "aktif" (lihat docblock kelas). */
    private const WINDOW_DAYS = 30;

    private const HEATMAP_DAYS = 90;

    public function __invoke()
    {
        $since = now()->subDays(self::WINDOW_DAYS);

        return ['data' => [
            'generated_at' => now()->toIso8601String(),
            'window_days' => self::WINDOW_DAYS,
            'users' => $this->users($since),
            'projects' => $this->projects($since),
            'activity' => $this->activity($since),
            'moderation' => [
                'open_reports' => Report::where('status', 'open')->count(),
                'pending_proposals' => ProjectProposal::where('status', 'pending')->count(),
            ],
            'running_projects' => $this->runningProjects($since),
        ]];
    }

    private function users(Carbon $since): array
    {
        return [
            'total' => User::count(),
            'regular' => User::where('role', 'user')->count(),
            'admins' => User::where('role', 'admin')->count(),
            'onboarded' => User::whereNotNull('consented_at')->whereNotNull('areas')->count(),
            'suspended' => User::whereNotNull('suspended_at')->count(),
            'new_7_days' => User::where('created_at', '>=', now()->subDays(7))->count(),
            'new_30_days' => User::where('created_at', '>=', $since)->count(),
            'active_30_days' => $this->activeUserCount($since),
        ];
    }

    /** Gabungan user unik dari empat sumber aktivitas; cukup untuk skala MVP shared hosting. */
    private function activeUserCount(Carbon $since): int
    {
        return collect([
            IssueClaim::where('created_at', '>=', $since)->distinct()->pluck('user_id'),
            PullRequest::where('opened_at', '>=', $since)->whereNotNull('author_user_id')->distinct()->pluck('author_user_id'),
            Thread::where('created_at', '>=', $since)->whereNotNull('user_id')->distinct()->pluck('user_id'),
            Reply::where('created_at', '>=', $since)->whereNotNull('user_id')->distinct()->pluck('user_id'),
        ])->flatten()->unique()->count();
    }

    private function projects(Carbon $since): array
    {
        $activeIds = Activity::where('occurred_at', '>=', $since)->distinct()->pluck('project_id');

        return [
            'total' => Project::count(),
            'running' => Project::active()->count(),
            'inactive' => Project::where('is_active', false)->count(),
            // Project berjalan yang punya aktivitas GitHub dalam jendela waktu.
            'with_activity_30_days' => Project::active()->whereIn('id', $activeIds)->count(),
        ];
    }

    private function activity(Carbon $since): array
    {
        $runningProjects = Project::active()->select('id');

        return [
            'open_issues' => Issue::whereIn('project_id', $runningProjects)->where('state', 'open')->count(),
            'open_pull_requests' => PullRequest::whereIn('project_id', $runningProjects)->where('state', 'open')->count(),
            'opened_pull_requests_30_days' => PullRequest::whereIn('project_id', $runningProjects)->where('opened_at', '>=', $since)->count(),
            'merged_pull_requests_30_days' => PullRequest::whereIn('project_id', $runningProjects)
                ->where('state', 'merged')->where('merged_at', '>=', $since)->count(),
            'contributors_30_days' => PullRequest::whereIn('project_id', $runningProjects)
                ->where('state', 'merged')->where('merged_at', '>=', $since)->distinct()->count('author_github_id'),
            'active_claims' => IssueClaim::where('status', 'active')->count(),
            'new_threads_30_days' => Thread::where('created_at', '>=', $since)->count(),
            'new_replies_30_days' => Reply::where('created_at', '>=', $since)->count(),
            'heatmap' => $this->heatmap(),
        ];
    }

    /** Jumlah aktivitas GitHub per hari (project berjalan saja), untuk grafik batang. */
    private function heatmap(): array
    {
        return Activity::whereIn('project_id', Project::active()->select('id'))
            ->where('occurred_at', '>=', now()->subDays(self::HEATMAP_DAYS))
            ->selectRaw('date(occurred_at) as day, count(*) as total')
            ->groupByRaw('date(occurred_at)')
            ->orderBy('day')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['date' => $row->day, 'count' => (int) $row->total])
            ->all();
    }

    /** Project berjalan, yang paling aktif di atas. */
    private function runningProjects(Carbon $since): array
    {
        $recent = Activity::where('occurred_at', '>=', $since)
            ->selectRaw('project_id, count(*) as total')
            ->groupBy('project_id')
            ->toBase()->get()->pluck('total', 'project_id');

        $last = Activity::selectRaw('project_id, max(occurred_at) as last_at')
            ->groupBy('project_id')
            ->toBase()->get()->pluck('last_at', 'project_id');

        return Project::active()
            ->withCount([
                'issues as open_issues_count' => fn ($q) => $q->where('state', 'open'),
                'pullRequests as open_pull_requests_count' => fn ($q) => $q->where('state', 'open'),
                'pullRequests as merged_30_days_count' => fn ($q) => $q->where('state', 'merged')->where('merged_at', '>=', $since),
                'followers',
            ])
            ->get()
            ->map(fn (Project $project) => [
                'slug' => $project->slug,
                'title' => $project->title,
                'full_name' => $project->full_name,
                'category' => $project->category,
                'difficulty' => $project->difficulty,
                'open_issues' => $project->open_issues_count,
                'open_pull_requests' => $project->open_pull_requests_count,
                'merged_pull_requests_30_days' => $project->merged_30_days_count,
                'followers' => $project->followers_count,
                'activities_30_days' => (int) ($recent[$project->id] ?? 0),
                'last_activity_at' => isset($last[$project->id]) ? Carbon::parse($last[$project->id])->toIso8601String() : null,
            ])
            ->sortByDesc('activities_30_days')
            ->values()
            ->all();
    }
}
