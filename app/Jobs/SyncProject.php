<?php

namespace App\Jobs;

use App\Models\Project;
use App\Services\GitHub\GitHubSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncProject implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(public int $projectId) {}

    public function uniqueId(): string
    {
        return (string) $this->projectId;
    }

    public function handle(GitHubSync $sync): void
    {
        if ($project = Project::find($this->projectId)) {
            $sync->sync($project);
        }
    }
}
