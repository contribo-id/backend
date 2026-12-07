<?php

namespace App\Services\GitHub;

use App\Jobs\AnalyzePullRequest;
use App\Models\Activity;
use App\Models\IssueClaim;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Portfolio\VerificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Menyimpan keadaan PR dari webhook maupun sinkronisasi, aman terhadap event tidak berurutan. */
class PullRequestRecorder
{
    public function __construct(private VerificationService $verification) {}

    /** @return array{0: PullRequest, 1: bool} PR dan apakah data masuk ini diterapkan */
    public function record(Project $project, array $data): array
    {
        return DB::transaction(function () use ($project, $data) {
            $pr = PullRequest::where('github_pr_id', $data['id'])->lockForUpdate()->first();
            $incoming = Carbon::parse($data['updated_at'])->utc();
            $merged = ($data['merged'] ?? false) || ! empty($data['merged_at']);
            $state = $merged ? 'merged' : $data['state'];

            // "merged" bersifat final dan selalu diterapkan; selain itu data yang lebih tua diabaikan.
            $stale = $pr && $incoming->lt($pr->github_updated_at);
            if (! $merged && ($stale || $pr?->state === 'merged')) {
                return [$pr, false];
            }

            $pr ??= new PullRequest(['github_pr_id' => $data['id']]);
            $pr->fill([
                'project_id' => $project->id,
                'number' => $data['number'],
                'author_github_id' => $data['user']['id'],
                'author_login' => $data['user']['login'],
                'author_user_id' => User::where('github_id', $data['user']['id'])->value('id'),
                'title' => mb_substr($data['title'], 0, 300),
                'state' => $state,
                'opened_at' => Carbon::parse($data['created_at'])->utc(),
                'merged_at' => $merged ? Carbon::parse($data['merged_at'] ?? $data['updated_at'])->utc() : null,
            ]);

            if (! $stale) {
                $pr->head_sha = $data['head']['sha'];
                $pr->github_updated_at = $incoming;
            }
            $pr->linked_issue_number = $data['linked_issue_number'] ?? $pr->linked_issue_number;

            // Endpoint daftar PR tidak mengirim ukuran perubahan, jadi nilai lama dipertahankan.
            if (isset($data['additions'], $data['deletions'])) {
                $pr->additions = $data['additions'];
                $pr->deletions = $data['deletions'];
            }
            // Setelah isi file dianalisis, hasil itu tidak ditimpa tebakan dari ukuran perubahan.
            if ($pr->files_analyzed_at === null) {
                $pr->quality_flags = $this->flags($pr);
            }
            $pr->save();

            $this->recordActivities($pr);
            $this->submitClaim($pr);
            $this->verification->refresh($pr);

            if ($merged && $pr->files_analyzed_at === null) {
                AnalyzePullRequest::dispatch($pr->id)->afterCommit();
            }

            return [$pr, true];
        });
    }

    /** Hanya peringatan untuk maintainer; tidak pernah memverifikasi atau menolak otomatis. */
    private function flags(PullRequest $pr): array
    {
        $flags = $pr->linked_issue_number ? [] : ['no_linked_issue'];

        if ($pr->additions !== null) {
            $size = $pr->additions + $pr->deletions;
            if ($size < 5) {
                $flags[] = 'tiny_change';
            }
            if ($pr->additions > 2000) {
                $flags[] = 'bulk_import';
            }
        }

        return $flags;
    }

    private function recordActivities(PullRequest $pr): void
    {
        foreach (['pr_opened' => $pr->opened_at, 'pr_merged' => $pr->merged_at] as $type => $time) {
            if ($time) {
                Activity::firstOrCreate(['dedupe_key' => "{$type}:{$pr->github_pr_id}"], [
                    'project_id' => $pr->project_id,
                    'actor_github_id' => $pr->author_github_id,
                    'type' => $type,
                    'occurred_at' => $time,
                ]);
            }
        }
    }

    private function submitClaim(PullRequest $pr): void
    {
        if ($pr->author_user_id && $pr->linked_issue_number) {
            IssueClaim::where('user_id', $pr->author_user_id)->where('status', 'active')
                ->whereHas('issue', fn ($q) => $q->where('project_id', $pr->project_id)->where('number', $pr->linked_issue_number))
                ->update(['status' => 'submitted']);
        }
    }
}
