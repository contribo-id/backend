<?php

namespace App\Services\GitHub;

use App\Exceptions\RateBudgetExceeded;
use App\Models\Project;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Tarikan data dari REST API: backfill pertama dan jaring pengaman bila webhook terlewat. */
class GitHubSync
{
    private const MAX_PAGES = 10;

    public function __construct(
        private GitHubClient $client,
        private IssueRecorder $issues,
        private PullRequestRecorder $pullRequests,
    ) {}

    public function sync(Project $project): void
    {
        $startedAt = now();
        // Mundur 1 jam agar perubahan di sekitar sinkronisasi sebelumnya tidak terlewat.
        $since = $project->synced_at?->copy()->subHour();
        $base = "/repos/{$project->full_name}";
        $installationId = $project->githubInstallationId();
        // Rekonsiliasi rutin diutamakan; backfill pertama bisa menunggu saat kuota menipis.
        $critical = $since !== null;

        $project->update(['github_repo_id' => $this->client->get($base, critical: $critical, installationId: $installationId)['id']]);
        $this->detectContributingGuide($project, $installationId);

        $query = array_filter(['state' => 'all', 'since' => $since?->toIso8601ZuluString()]);
        foreach ($this->pages("{$base}/issues", $query, $critical, $installationId) as $item) {
            // Endpoint issues juga mengembalikan PR; PR diproses terpisah.
            if (! isset($item['pull_request'])) {
                DB::transaction(fn () => $this->issues->record($project, PayloadReducer::issue($item), notify: $since !== null));
            }
        }

        foreach ($this->pages("{$base}/pulls", ['state' => 'all', 'sort' => 'updated', 'direction' => 'desc'], $critical, $installationId) as $item) {
            if ($since && Carbon::parse($item['updated_at'])->lt($since)) {
                break;
            }
            $this->pullRequests->record($project, PayloadReducer::pullRequest($item));
        }

        $project->update(['synced_at' => $startedAt]);
    }

    /**
     * Isi tautan CONTRIBUTING hanya bila file-nya ada. Community profile juga mengenali lokasi
     * .github/, docs/, dan berkas bawaan organisasi. Tautan buatan maintainer tidak ditimpa.
     */
    private function detectContributingGuide(Project $project, ?int $installationId): void
    {
        [$owner, $repo] = array_map(fn (string $part) => preg_quote($part, '#'), explode('/', $project->full_name));
        $standardLocation = "#^https://github\.com/{$owner}/({$repo}|\.github)/blob/[^/]+/((\.github|docs)/)?CONTRIBUTING(\.\w+)?$#i";

        if ($project->contributing_url && ! preg_match($standardLocation, $project->contributing_url)) {
            return;
        }

        try {
            $profile = $this->client->get("/repos/{$project->full_name}/community/profile", critical: false, installationId: $installationId);
        } catch (RequestException|RateBudgetExceeded) {
            // Pemeriksaan ini pelengkap: kegagalannya tidak boleh menghentikan sinkronisasi issue dan PR.
            return;
        }

        $project->update(['contributing_url' => data_get($profile, 'files.contributing.html_url')]);
    }

    private function pages(string $path, array $query, bool $critical, ?int $installationId): iterable
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $items = $this->client->get($path, [...$query, 'per_page' => 100, 'page' => $page], $critical, installationId: $installationId);
            yield from $items;

            if (count($items) < 100) {
                return;
            }
        }
    }
}
