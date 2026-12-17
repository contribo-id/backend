<?php

namespace App\Services\GitHub;

use App\Models\Activity;
use App\Models\Issue;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Notifications\Notifier;
use App\Services\Portfolio\VerificationService;
use Illuminate\Support\Carbon;

/** Menerjemahkan satu event webhook menjadi perubahan data. */
class WebhookProcessor
{
    public function __construct(
        private PullRequestRecorder $pullRequests,
        private IssueRecorder $issues,
        private VerificationService $verification,
        private Notifier $notifier,
    ) {}

    /** @return bool false bila event diabaikan */
    public function process(string $event, array $payload): bool
    {
        $repository = $payload['repository'] ?? [];
        $project = $this->project($repository);
        if (! $project) {
            return false;
        }

        $installationId = data_get($payload, 'installation.id');
        $expectedInstallationId = $project->githubInstallationId();
        if (! is_numeric($installationId) || ! $expectedInstallationId || (int) $installationId !== $expectedInstallationId) {
            return false;
        }
        $project->update(['github_repo_id' => $repository['id']]);

        return match ($event) {
            'pull_request' => $this->pullRequest($project, $payload),
            'pull_request_review' => $this->review($project, $payload),
            'issues' => $this->issue($project, $payload),
            'issue_comment' => $this->comment($project, $payload),
            'repository' => $this->repository($project, $payload),
            default => false,
        };
    }

    private function project(array $repository): ?Project
    {
        if (empty($repository['id'])) {
            return null;
        }

        return Project::where('github_repo_id', $repository['id'])->first()
            ?? Project::where('full_name', $repository['full_name'])->whereNull('github_repo_id')->first();
    }

    private function pullRequest(Project $project, array $payload): bool
    {
        [$pr, $applied] = $this->pullRequests->record($project, $payload['pull_request']);
        $action = $payload['action'] ?? null;

        if ($applied && in_array($action, ['labeled', 'unlabeled'], true)) {
            $this->label($pr, $action, $payload);
        }

        if ($action === 'opened') {
            $this->notifyMentions($payload, $project->repoUrl()."/pull/{$pr->number}");
        }

        return true;
    }

    private function label(PullRequest $pr, string $action, array $payload): void
    {
        $column = array_search($payload['label']['name'] ?? '', [
            'valid_by' => config('contribo.labels.valid'),
            'invalid_by' => config('contribo.labels.invalid'),
        ], true);

        if ($column === false) {
            return;
        }

        // Mencabut label selalu diterima; memasang label hanya sah dari maintainer yang bukan penulis.
        if ($action === 'unlabeled') {
            $pr->update([$column => null]);
        } else {
            $sender = User::where('github_id', $payload['sender']['id'] ?? 0)->first();
            if (! $sender || ! $this->verification->canJudge($pr, $sender)) {
                return;
            }
            $pr->update([$column => $sender->id]);
        }

        $this->verification->refresh($pr);
    }

    private function review(Project $project, array $payload): bool
    {
        [$pr] = $this->pullRequests->record($project, $payload['pull_request']);
        $review = $payload['review'];
        $reviewer = $review['user']['id'] ?? null;

        if (! $reviewer || $reviewer === $pr->author_github_id) {
            return true;
        }

        $submitted = Carbon::parse($review['submitted_at'])->utc();
        $state = strtolower($review['state']);

        if ($payload['action'] === 'dismissed') {
            if ($pr->review_state_at?->equalTo($submitted)) {
                $pr->update(['review_state' => 'none']);
            }

            return true;
        }

        if ($payload['action'] !== 'submitted') {
            return true;
        }

        if (! $pr->first_review_at || $submitted->lt($pr->first_review_at)) {
            $pr->update(['first_review_at' => $submitted]);
        }

        // Review terbaru menang, apa pun urutan kedatangannya. Komentar biasa tidak mengubah status.
        if (in_array($state, ['approved', 'changes_requested'], true) && (! $pr->review_state_at || $submitted->gte($pr->review_state_at))) {
            $pr->update(['review_state' => $state, 'review_state_at' => $submitted]);
        }

        Activity::firstOrCreate(['dedupe_key' => "review:{$review['id']}"], [
            'project_id' => $project->id,
            'actor_github_id' => $reviewer,
            'type' => 'pr_review',
            'occurred_at' => $submitted,
        ]);

        if ($pr->author_user_id) {
            $this->notifier->send(
                User::whereKey($pr->author_user_id)->get(),
                'pr_review',
                "{$review['user']['login']} mereview PR kamu: {$pr->title}",
                $project->repoUrl()."/pull/{$pr->number}",
            );
        }

        return true;
    }

    private function issue(Project $project, array $payload): bool
    {
        // Issue yang dihapus atau dipindah tidak boleh tetap tampil di katalog.
        if (in_array($payload['action'] ?? null, ['deleted', 'transferred'], true)) {
            Issue::where('github_issue_id', $payload['issue']['id'])->delete();

            return true;
        }

        $issue = $this->issues->record($project, $payload['issue']);

        if (($payload['action'] ?? null) === 'opened') {
            $this->notifyMentions($payload, $project->repoUrl()."/issues/{$issue->number}");
        }

        return true;
    }

    private function comment(Project $project, array $payload): bool
    {
        if (($payload['action'] ?? null) !== 'created') {
            return false;
        }

        $this->notifyMentions($payload, $project->repoUrl()."/issues/{$payload['issue']['number']}");

        return true;
    }

    private function repository(Project $project, array $payload): bool
    {
        $changes = ['full_name' => $payload['repository']['full_name']];

        // Repo yang dihapus atau dijadikan private tidak boleh tampil di katalog.
        if (in_array($payload['action'] ?? null, ['deleted', 'privatized', 'archived', 'transferred'], true)) {
            $changes['is_active'] = false;
        }

        $project->update($changes);

        return true;
    }

    private function notifyMentions(array $payload, string $url): void
    {
        $logins = $payload['mentions'] ?? [];

        if ($logins) {
            $sender = $payload['sender'] ?? [];
            $this->notifier->send(
                User::whereIn('github_login', $logins)->where('github_id', '!=', $sender['id'] ?? 0)->get(),
                'mention',
                ($sender['login'] ?? 'Seseorang').' menyebut kamu di GitHub',
                $url,
            );
        }
    }
}
