<?php

namespace App\Jobs;

use App\Exceptions\RateBudgetExceeded;
use App\Models\PullRequest;
use App\Services\GitHub\GitHubClient;
use App\Services\Portfolio\QualityAnalyzer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Membaca daftar file sebuah PR sekali setelah merge. Isi patch tidak disimpan. */
class AnalyzePullRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $pullRequestId) {}

    public function handle(GitHubClient $client, QualityAnalyzer $analyzer): void
    {
        $pr = PullRequest::with('project')->find($this->pullRequestId);
        if (! $pr || $pr->files_analyzed_at) {
            return;
        }

        try {
            $files = $client->get(
                "/repos/{$pr->project->full_name}/pulls/{$pr->number}/files",
                ['per_page' => 100],
                critical: false,
                cache: false,
                installationId: $pr->project->githubInstallationId(),
            );
        } catch (RateBudgetExceeded) {
            $this->release(3600);

            return;
        }

        $files = array_values(array_filter($files, fn ($file) => isset($file['filename'])));
        if ($files === []) {
            return;
        }

        $flags = $analyzer->flags($files, $pr->linked_issue_number !== null);
        $signature = $analyzer->signature($files);

        $similar = PullRequest::where('author_github_id', $pr->author_github_id)
            ->where('files_signature', $signature)->whereKeyNot($pr->id)
            ->where('opened_at', '>=', $pr->opened_at->copy()->subDays(7))->count();
        if ($similar >= 2) {
            $flags[] = 'duplicate_pattern';
        }

        $pr->update(['quality_flags' => $flags, 'files_signature' => $signature, 'files_analyzed_at' => now()]);
    }
}
