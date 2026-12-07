<?php

namespace App\Services\GitHub;

use App\Services\Ops\Alert;
use Illuminate\Support\Carbon;

/**
 * GitHub tidak mengirim ulang webhook yang gagal secara otomatis (docs/04 §3.3).
 * Hanya jalan bila GitHub App sudah dikonfigurasi.
 */
class WebhookRedelivery
{
    /** Satu kiriman asli ditambah tiga kiriman ulang. */
    private const MAX_ATTEMPTS = 4;

    public function __construct(private GitHubClient $client, private Alert $alert) {}

    public function run(): ?int
    {
        if (! config('services.github_app.app_id') || ! config('services.github_app.private_key_path')) {
            return null;
        }

        $deliveries = collect($this->client->asApp()->get('/app/hook/deliveries', ['per_page' => 100])->throw()->json());
        $failed = fn (array $delivery) => $delivery['status_code'] < 200 || $delivery['status_code'] >= 300;

        $this->checkRatio($deliveries->filter(fn ($d) => Carbon::parse($d['delivered_at'])->gte(now()->subHour())), $failed);

        $redelivered = 0;
        $permanent = 0;
        foreach ($deliveries->groupBy('guid') as $attempts) {
            // Sudah pernah sukses, atau di luar jendela redelivery 3 hari.
            $latest = $attempts->sortByDesc('delivered_at')->first();
            if (! $attempts->every($failed) || Carbon::parse($latest['delivered_at'])->lt(now()->subDays(3))) {
                continue;
            }

            if ($attempts->count() >= self::MAX_ATTEMPTS) {
                $permanent++;

                continue;
            }

            $this->client->asApp()->post("/app/hook/deliveries/{$latest['id']}/attempts")->throw();
            $redelivered++;
        }

        if ($permanent > 0) {
            $this->alert->send('webhook-permanent', "{$permanent} webhook gagal permanen setelah 3 kiriman ulang.", $permanent >= 5 ? 'critical' : 'warning');
        }

        return $redelivered;
    }

    private function checkRatio($recent, callable $failed): void
    {
        if ($recent->count() < 10) {
            return;
        }

        $ratio = $recent->filter($failed)->count() / $recent->count();
        if ($ratio > 0.05) {
            $this->alert->send('webhook-ratio', round($ratio * 100).'% webhook gagal dalam 1 jam.', $ratio > 0.25 ? 'critical' : 'warning');
        }
    }
}
