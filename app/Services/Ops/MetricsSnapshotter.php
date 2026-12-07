<?php

namespace App\Services\Ops;

use App\Models\Issue;
use App\Models\IssueClaim;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * KPI PRD §6.2 disimpan sekali sehari. Dihitung di PHP agar sama hasilnya di MySQL dan SQLite;
 * volume MVP (ribuan baris) masih ringan. Nilai null berarti belum ada data untuk dihitung.
 */
class MetricsSnapshotter
{
    /** @return array<string, float|int|null> */
    public function run(): array
    {
        $metrics = $this->calculate();
        $date = now()->toDateString();

        DB::table('metric_snapshots')->upsert(
            collect($metrics)->map(fn ($value, $metric) => ['date' => $date, 'metric' => $metric, 'value' => $value])->values()->all(),
            ['date', 'metric'],
            ['value'],
        );

        return $metrics;
    }

    private function calculate(): array
    {
        $monthAgo = now()->subDays(30);
        $users = User::whereNotNull('consented_at')->get(['id', 'created_at']);
        $merged = PullRequest::whereNotNull('merged_at')->whereNotNull('author_user_id')
            ->get(['author_user_id', 'merged_at', 'opened_at'])->groupBy('author_user_id');
        $claims = IssueClaim::get(['user_id', 'status', 'created_at'])->groupBy('user_id');

        // Kohort yang sudah genap 7 atau 30 hari, agar persentasenya adil.
        $claimCohort = $users->where('created_at', '<=', now()->subDays(7));
        $activationCohort = $users->whereBetween('created_at', [now()->subDays(60), $monthAgo]);

        $claimed = $claimCohort->filter(fn ($u) => ($claims[$u->id] ?? collect())->contains(fn ($c) => $c->created_at->lte($u->created_at->copy()->addDays(7))));
        $activated = $activationCohort->filter(fn ($u) => ($merged[$u->id] ?? collect())->contains(fn ($p) => $p->merged_at->lte($u->created_at->copy()->addDays(30))));
        $daysToMerge = $users->filter(fn ($u) => isset($merged[$u->id]))
            ->map(fn ($u) => max(0, $u->created_at->diffInDays($merged[$u->id]->min('merged_at'))));

        // Retensi: penulis yang merge pertamanya sudah genap 30 hari lalu membuka PR lagi dalam 30 hari.
        $firstMerges = $merged->map(fn ($prs) => $prs->min('merged_at'))->filter(fn ($first) => $first->lte($monthAgo));
        $retained = $firstMerges->filter(fn ($first, $userId) => PullRequest::where('author_user_id', $userId)
            ->whereBetween('opened_at', [$first->copy()->addSecond(), $first->copy()->addDays(30)])->exists());

        $reviewHours = PullRequest::whereNotNull('first_review_at')->where('opened_at', '>=', $monthAgo)->get(['opened_at', 'first_review_at'])
            ->map(fn ($p) => max(0, $p->opened_at->diffInHours($p->first_review_at)));

        $recentlyMerged = PullRequest::where('merged_at', '>=', $monthAgo);
        $finishedClaims = $claims->flatten()->where('status', '!=', 'active');

        $metrics = [
            'registered_users' => $users->count(),
            'vc30' => PullRequest::where('verification_status', 'verified')->where('merged_at', '>=', $monthAgo)->distinct()->count('author_user_id'),
            'claim_rate_pct' => $this->percentage($claimed->count(), $claimCohort->count()),
            'activation_rate_pct' => $this->percentage($activated->count(), $activationCohort->count()),
            'median_days_to_first_merge' => $this->median($daysToMerge),
            'active_repos' => (clone $recentlyMerged)->distinct()->count('project_id'),
            'median_first_review_hours' => $this->median($reviewHours),
            'retention_pct' => $this->percentage($retained->count(), $firstMerges->count()),
            'claim_completion_pct' => $this->percentage($finishedClaims->where('status', 'submitted')->count(), $finishedClaims->count()),
            'spam_ratio_pct' => $this->percentage((clone $recentlyMerged)->where('verification_status', 'rejected')->count(), (clone $recentlyMerged)->count()),
        ];

        foreach (config('contribo.categories') as $area) {
            $metrics["active_repos_{$area}"] = (clone $recentlyMerged)->whereHas('project', fn ($q) => $q->where('category', $area))->distinct()->count('project_id');
            $metrics["claimable_issues_{$area}"] = Issue::where('state', 'open')
                ->whereHas('project', fn ($q) => $q->where('is_active', true)->where('category', $area))
                ->whereDoesntHave('claims', fn ($q) => $q->where('status', 'active'))->count();
        }

        return $metrics;
    }

    private function percentage(int $part, int $total): ?float
    {
        return $total === 0 ? null : round(100 * $part / $total, 1);
    }

    private function median($values): ?float
    {
        $median = $values->median();

        return $median === null ? null : round($median, 1);
    }
}
