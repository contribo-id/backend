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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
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

// Admin masuk dengan email + password. Argumen boleh email atau username GitHub (admin lama).
Artisan::command('contribo:set-admin-password {identity : email admin atau username GitHub}', function () {
    $identity = mb_strtolower($this->argument('identity'));
    $admins = User::query()
        ->where('role', 'admin')
        ->where(fn ($query) => $query
            ->whereRaw('LOWER(email) = ?', [$identity])
            ->orWhereRaw('LOWER(github_login) = ?', [$identity]))
        ->limit(2)
        ->get();
    $user = $admins->count() === 1 ? $admins->first() : null;

    if (! $user) {
        $this->error('Admin tidak ditemukan atau email/username tidak unik.');

        return 1;
    }

    $password = $this->secret('Password baru (minimal 12 karakter)');
    $confirmation = $this->secret('Ulangi password');

    if (! is_string($password) || mb_strlen($password) < 12) {
        $this->error('Password harus minimal 12 karakter.');

        return 1;
    }

    if (! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
        $this->error('Konfirmasi password tidak cocok.');

        return 1;
    }

    $user->forceFill(['password' => Hash::make($password)])->save();
    DB::table('sessions')->where('user_id', $user->id)->delete();
    $this->info('Password login admin untuk '.($user->email ?? $user->github_login).' berhasil diperbarui.');

    return 0;
})->purpose('Atur atau reset password admin tanpa menampilkan password di terminal');

// Membuat akun admin baru yang tidak terhubung ke GitHub (lingkungan lokal/dev dengan terminal).
// Di hosting tanpa SSH, admin pertama dibuat lewat phpMyAdmin (lihat docs/02-DATA-AND-ARCHITECTURE.md).
Artisan::command('contribo:create-admin {email : email admin} {--name=Admin : nama tampilan}', function () {
    $email = mb_strtolower(trim($this->argument('email')));

    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        $this->error('Email tidak valid.');

        return 1;
    }

    if (User::where('role', 'admin')->whereRaw('LOWER(email) = ?', [$email])->exists()) {
        $this->error('Admin dengan email ini sudah ada. Gunakan contribo:set-admin-password.');

        return 1;
    }

    $password = $this->secret('Password admin (minimal 12 karakter)');
    $confirmation = $this->secret('Ulangi password');

    if (! is_string($password) || mb_strlen($password) < 12) {
        $this->error('Password harus minimal 12 karakter.');

        return 1;
    }

    if (! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
        $this->error('Konfirmasi password tidak cocok.');

        return 1;
    }

    // role, password, dan consented_at tidak fillable (sengaja), jadi diisi lewat forceFill.
    // consented_at + areas membuat akun dianggap sudah onboarding, sama seperti admin di factory.
    (new User)->forceFill([
        'name' => $this->option('name'),
        'email' => $email,
        'role' => 'admin',
        'password' => Hash::make($password),
        'areas' => ['web'],
        'consented_at' => now(),
    ])->save();

    $this->info("Admin {$email} dibuat. Masuk lewat halaman /admin/login.");

    return 0;
})->purpose('Buat akun admin baru (email + password) tanpa akun GitHub');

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

// Pengganti SSH di shared hosting: workflow deploy mengunggah storage/app/deploy.flag,
// lalu cron menjalankan migrasi dan membangun ulang cache. Tidak ada endpoint publik untuk ini.
Artisan::command('deploy:finalize', function () {
    $flag = storage_path('app/deploy.flag');

    if (! File::exists($flag)) {
        return 0;
    }

    // Lock berbasis file: pada deploy pertama tabel cache di database belum ada.
    return Cache::store('file')->lock('deploy-finalize', 600)->get(function () use ($flag) {
        foreach (['migrate' => ['--force' => true], 'config:cache' => [], 'route:cache' => []] as $command => $options) {
            // Flag dibiarkan bila gagal, sehingga dicoba lagi pada menit berikutnya.
            if ($this->call($command, $options) !== 0) {
                Log::error("deploy:finalize gagal pada {$command}");

                return 1;
            }
        }

        File::delete($flag);

        return 0;
    }) ?: 0;
})->purpose('Selesaikan deploy: migrasi dan cache bila ada deploy.flag');

// schedule:run membaca tabel cache untuk status pause/interrupt, padahal pada deploy pertama tabel itu
// belum ada dan migrasinya justru dijalankan scheduler. Tanpa SSH, schedule:pause juga tidak terpakai.
Schedule::withoutInterruptionPolling();

// Schedule::call dipakai (bukan Schedule::command) karena proc_open sering dimatikan di shared hosting.
Schedule::call(fn () => Artisan::call('deploy:finalize'))->name('deploy-finalize')->everyMinute();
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
