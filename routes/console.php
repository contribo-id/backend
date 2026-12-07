<?php

use App\Models\IssueClaim;
use App\Models\Project;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\GitHub\GitHubSync;
use App\Services\GitHub\WebhookRedelivery;
use App\Services\Mail\Reminders;
use App\Services\Ops\MetricsSnapshotter;
use App\Services\Ops\QuotaCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('github:sync {project? : slug project}', function (GitHubSync $sync) {
    $projects = $this->argument('project')
        ? Project::where('slug', $this->argument('project'))->get()
        : Project::active()->get();

    foreach ($projects as $project) {
        try {
            $sync->sync($project);
            $this->info("Tersinkron: {$project->full_name}");
        } catch (Throwable $e) {
            report($e);
            $this->error("Gagal: {$project->full_name} ({$e->getMessage()})");
        }
    }
})->purpose('Ambil issue dan pull request dari GitHub');

Artisan::command('claims:expire', function () {
    $count = IssueClaim::where('status', 'active')->where('expires_at', '<', now())->update(['status' => 'expired']);
    $this->info("{$count} klaim kedaluwarsa.");
})->purpose('Lepas klaim issue yang melewati batas waktu');

Artisan::command('contribo:prune', function () {
    WebhookDelivery::where('received_at', '<', now()->subDays(14))->delete();
})->purpose('Hapus data operasional yang sudah lewat masa retensi');

Artisan::command('contribo:make-admin {login : username GitHub}', function () {
    $user = User::where('github_login', $this->argument('login'))->first();

    if (! $user) {
        $this->error('User belum pernah login.');

        return 1;
    }

    $user->forceFill(['role' => 'admin'])->save();
    $this->info("{$user->github_login} sekarang admin.");
})->purpose('Jadikan user sebagai admin');

Artisan::command('mail:claim-reminders', function (Reminders $reminders) {
    $this->info($reminders->claims().' pengingat klaim.');
})->purpose('Ingatkan klaim yang berakhir dalam dua hari');

Artisan::command('mail:maintainer-digest', function (Reminders $reminders) {
    $this->info($reminders->maintainerDigest().' ringkasan maintainer.');
})->purpose('Kirim daftar PR yang belum direview ke maintainer');

Artisan::command('github:redeliver-failed', function (WebhookRedelivery $redelivery) {
    $count = $redelivery->run();
    $this->info($count === null ? 'GitHub App belum dikonfigurasi, dilewati.' : "{$count} webhook dikirim ulang.");
})->purpose('Minta GitHub mengirim ulang webhook yang gagal');

Artisan::command('ops:check-quotas', function (QuotaCheck $check) {
    $check->run();
    $this->info('Kuota diperiksa.');
})->purpose('Periksa disk, log, email, job gagal, dan stok issue');

Artisan::command('metrics:snapshot', function (MetricsSnapshotter $snapshotter) {
    $this->info(count($snapshotter->run()).' metrik disimpan.');
})->purpose('Simpan KPI harian ke metric_snapshots');

// Schedule::call dipakai (bukan Schedule::command) karena proc_open sering dimatikan di shared hosting.
Schedule::call(fn () => Cache::forever('heartbeat:scheduler', now()->timestamp))->everyMinute();

if (config('contribo.drain_queue_via_scheduler')) {
    Schedule::call(fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => 50, '--tries' => 3]))
        ->name('queue-drain')->everyMinute()->withoutOverlapping(5);
}

Schedule::call(fn () => Artisan::call('github:sync'))->name('github-sync')->hourly()->withoutOverlapping(30);
Schedule::call(fn () => Artisan::call('claims:expire'))->name('claims-expire')->hourly();
Schedule::call(fn () => Artisan::call('mail:claim-reminders'))->name('claim-reminders')->hourly()->withoutOverlapping(30);
// Mulai 01.00 UTC (08.00 WIB); yang tertahan kuota dicoba lagi pada jam berikutnya.
Schedule::call(fn () => Artisan::call('mail:maintainer-digest'))->name('maintainer-digest')->hourly()->between('1:00', '12:00')->withoutOverlapping(30);
Schedule::call(fn () => Artisan::call('github:redeliver-failed'))->name('redeliver')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::call(fn () => Artisan::call('ops:check-quotas'))->name('quotas')->hourly()->withoutOverlapping(30);
Schedule::call(fn () => Artisan::call('metrics:snapshot'))->name('metrics-snapshot')->dailyAt('02:30');
Schedule::call(fn () => Artisan::call('contribo:prune'))->name('prune')->dailyAt('02:00');
