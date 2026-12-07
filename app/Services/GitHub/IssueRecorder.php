<?php

namespace App\Services\GitHub;

use App\Models\Activity;
use App\Models\Issue;
use App\Models\IssueClaim;
use App\Models\Project;
use App\Services\Notifications\Notifier;
use Illuminate\Support\Carbon;

/** Menyimpan issue, membaca label bidang/level, dan memberi tahu follower soal good first issue baru. */
class IssueRecorder
{
    public function __construct(private Notifier $notifier) {}

    public function record(Project $project, array $data, bool $notify = true): ?Issue
    {
        $issue = Issue::where('github_issue_id', $data['id'])->lockForUpdate()->first();
        $incoming = Carbon::parse($data['updated_at'])->utc();

        if ($issue && $incoming->lt($issue->github_updated_at)) {
            return $issue;
        }

        $labels = array_column($data['labels'] ?? [], 'name');
        $lower = array_map('mb_strtolower', $labels);
        $goodFirst = in_array(config('contribo.labels.good_first_issue'), $lower, true);
        $level = collect(config('contribo.levels'))->first(fn ($l) => in_array("level:{$l}", $lower, true));
        $area = collect(config('contribo.categories'))->first(fn ($c) => in_array("area:{$c}", $lower, true));
        $wasGoodFirst = $issue?->is_good_first ?? false;

        $issue ??= new Issue(['github_issue_id' => $data['id']]);
        $issue->fill([
            'project_id' => $project->id,
            'number' => $data['number'],
            'title' => mb_substr($data['title'], 0, 300),
            'state' => $data['state'],
            'difficulty' => $level ?? ($goodFirst ? 'beginner' : null),
            'is_good_first' => $goodFirst,
            'area' => $area,
            'labels' => $labels,
            'github_updated_at' => $incoming,
        ])->save();

        if (! empty($data['user']['id'])) {
            Activity::firstOrCreate(['dedupe_key' => "issue_opened:{$data['id']}"], [
                'project_id' => $project->id,
                'actor_github_id' => $data['user']['id'],
                'type' => 'issue_opened',
                'occurred_at' => Carbon::parse($data['created_at'] ?? $data['updated_at'])->utc(),
            ]);
        }

        if ($issue->state === 'closed') {
            IssueClaim::where('issue_id', $issue->id)->where('status', 'active')->update(['status' => 'released']);
        }

        if ($notify && $project->is_active && $goodFirst && ! $wasGoodFirst && $issue->state === 'open') {
            $this->notifier->send(
                $project->followers()->get(),
                'good_first_issue',
                "Good first issue baru di {$project->title}: {$issue->title}",
                $project->repoUrl()."/issues/{$issue->number}",
            );
        }

        return $issue;
    }
}
