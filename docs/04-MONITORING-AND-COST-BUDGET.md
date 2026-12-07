# 04 — Monitoring & Cost Budget

| Atribut | Nilai |
|---|---|
| Status | Draft untuk direview tim |
| Tanggal | 2026-12-07 |
| Dokumen terkait | [01 PRD](01-PRD.md) · [02 Arsitektur](02-DATA-AND-ARCHITECTURE.md) · [03 Eval & Guardrails](03-EVAL-SUITE-AND-GUARDRAILS.md) · [05 API Contract](05-API-CONTRACT.md) |

> Kuota tier gratis berubah sewaktu-waktu dan sebagian angka di sini berasal dari sumber pihak ketiga. Cek halaman resmi saat setup, lalu tiap kuartal (lihat §7).

## 1. Stack Observability

| Kebutuhan | Alat | Kuota gratis acuan | Biaya |
|---|---|---|---|
| Uptime | UptimeRobot (utama) atau Better Stack | UptimeRobot: 50 monitor, interval 5 menit. Better Stack: 10 monitor, 3 menit | Rp0 |
| Error tracking | Sentry Developer | ±5.000 error/bulan, 1 user | Rp0 |
| Log | Laravel daily log | Rotasi 7 hari | Rp0 |
| Alert | Discord atau Telegram + email | — | Rp0 |
| Resource server | cPanel Resource Usage | Bawaan | Rp0 |

Cek syarat penggunaan komersial UptimeRobot dan Better Stack sebelum memakai tier gratis; sumber publik tidak sepakat.

**Jalur alert tidak boleh hanya ke `developer@contribo.id`.** Mailbox itu berada di server yang sama dengan API. Daftarkan juga Discord/Telegram dan satu email pribadi di luar domain.

## 2. Uptime & Health

### 2.1 Monitor

| Monitor | Tipe | URL | Gagal bila |
|---|---|---|---|
| Web | Keyword | `https://contribo.id` | Bukan 200 atau teks `contribo` hilang |
| API health | Keyword | `https://api.contribo.id/api/v1/health` | Tidak ada `"status":"ok"` |
| SSL | SSL expiry | Kedua domain | <14 hari |
| Domain | Pengingat kalender | `contribo.id` | 60 dan 30 hari sebelum jatuh tempo |

Alert dikirim setelah 2 kegagalan berturut-turut.

### 2.2 Kontrak health endpoint

```json
{
  "status": "ok",
  "checks": {
    "database": "ok",
    "scheduler": "ok",
    "queue": "ok",
    "webhook": "ok"
  },
  "last_webhook_at": "2026-12-07T08:12:44Z"
}
```

| Check | `ok` bila | Bila gagal |
|---|---|---|
| `database` | `SELECT 1` berhasil | HTTP 503 |
| `scheduler` | Heartbeat <5 menit | HTTP 503 (cron mati) |
| `queue` | Job tertua <10 menit | HTTP 503 |
| `webhook` | Tidak ada delivery `failed` dalam 1 jam | `status: degraded`, HTTP 200 |

Lamanya sejak webhook terakhir **tidak** dipakai sebagai kegagalan, karena malam yang sepi akan memicu alarm palsu. Detail error, versi, dan path tidak boleh muncul di respons publik.

```php
<?php
// app/Http/Controllers/HealthController.php
namespace App\Http\Controllers;

use App\Models\WebhookDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, DB};

class HealthController
{
    public function __invoke()
    {
        try {
            DB::select('SELECT 1');

            $beat = Cache::get('heartbeat:scheduler', 0);
            $oldestJob = DB::table('jobs')->whereNull('reserved_at')
                ->where('available_at', '<=', now()->timestamp)->min('available_at');
            $failed = WebhookDelivery::where('status', 'failed')
                ->where('received_at', '>=', now()->subHour())->exists();
            $last = WebhookDelivery::max('received_at');
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['status' => 'down', 'checks' => ['database' => 'fail']], 503);
        }

        $checks = [
            'database' => 'ok',
            'scheduler' => now()->timestamp - $beat < 300 ? 'ok' : 'fail',
            'queue' => ! $oldestJob || now()->timestamp - $oldestJob < 600 ? 'ok' : 'fail',
            'webhook' => $failed ? 'degraded' : 'ok',
        ];
        $down = in_array('fail', $checks, true);

        return response()->json([
            'status' => $down ? 'down' : ($failed ? 'degraded' : 'ok'),
            'checks' => $checks,
            'last_webhook_at' => $last ? Carbon::parse($last)->toIso8601ZuluString() : null,
        ], $down ? 503 : 200);
    }
}
```

Karena cache memakai database, kegagalan MySQL juga menggagalkan rate limiter. Daftarkan route health **tanpa** middleware `throttle` agar tetap mengembalikan 503 yang informatif.

Status `degraded` membuat monitor keyword ikut berbunyi; itu disengaja.

## 3. Error Tracking & Log

### 3.1 Laravel

```php
// bootstrap/app.php
->withExceptions(function (Exceptions $exceptions) {
    \Sentry\Laravel\Integration::handles($exceptions);
    $exceptions->throttle(fn (Throwable $e) => Limit::perMinute(10)->by($e::class));
})
```

```dotenv
LOG_CHANNEL=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=7
SENTRY_LARAVEL_DSN=
SENTRY_SEND_DEFAULT_PII=false
SENTRY_TRACES_SAMPLE_RATE=0
```

Format log: sertakan konteks terstruktur, tanpa email, token, cookie, atau payload mentah.

```php
Log::warning('webhook.process_failed', [
    'delivery' => $guid, 'event' => $event, 'attempt' => $attempt, 'error' => $e::class,
]);
```

### 3.2 React

```ts
// src/main.tsx
import * as Sentry from '@sentry/react';

Sentry.init({
  dsn: import.meta.env.VITE_SENTRY_DSN,
  enabled: import.meta.env.PROD,
  sendDefaultPii: false,
  tracesSampleRate: 0,
  replaysSessionSampleRate: 0,
  replaysOnErrorSampleRate: 0,
  ignoreErrors: ['ResizeObserver loop limit exceeded'],
  allowUrls: [/https:\/\/contribo\.id/],
});
```

Bungkus aplikasi dengan `Sentry.ErrorBoundary`. Pakai dua project terpisah (`api`, `web`), aktifkan spike protection bila tersedia.

### 3.3 Monitoring webhook GitHub

`github:redeliver-failed` (tiap 15 menit):

1. `GET /app/hook/deliveries` (autentikasi JWT GitHub App).
2. Ambil delivery gagal yang belum punya percobaan sukses dengan `guid` sama.
3. `POST /app/hook/deliveries/{id}/attempts`, maksimal 3 kali per `guid`.
4. Hitung rasio gagal 1 jam; kirim alert bila melewati ambang.

| Metrik | Peringatan | Kritis |
|---|---|---|
| Rasio delivery gagal (1 jam, min. 10 delivery) | >5% | >25% |
| Gagal permanen setelah 3 percobaan | ≥1 | ≥5 |
| `failed_jobs` baru per hari | >5 | >50 |

Delivery hanya bisa dikirim ulang dalam 3 hari. Setelah itu andalkan `github:reconcile`.

### 3.4 Pengiriman alert

```php
// app/Services/Ops/Alert.php
public function send(string $key, string $message, string $severity = 'warning'): void
{
    // satu alert per kunci per jam agar tidak banjir
    if (! Cache::add("alert:{$key}:{$severity}", true, 3600)) {
        return;
    }

    Http::timeout(5)->post(config('services.alerts.discord_url'), [
        'content' => strtoupper($severity)." [contribo] {$message}",
    ]);
}
```

Alert internal tidak jalan bila server mati; di situlah monitor eksternal berperan.

## 4. Anggaran

| Pos | Penyedia | Per bulan | Per tahun | Keterangan |
|---|---|---|---|---|
| Domain | Jagoan Hosting | Rp17.500 | Rp210.000 | Bayar tahunan |
| Hosting backend + email | AnymHost Elite | Rp9.167 | Rp110.000 | Bayar tahunan |
| Frontend edge | Cloudflare Pages / Vercel Hobby | Rp0 | Rp0 | Free tier |
| GitHub org + Actions | GitHub Free | Rp0 | Rp0 | Actions gratis untuk repo publik dengan runner standar |
| Monitoring | UptimeRobot / Better Stack | Rp0 | Rp0 | Free tier |
| Error tracking | Sentry | Rp0 | Rp0 | Free tier |
| **Total** | | **Rp26.667** | **Rp320.000** | **Pengeluaran tambahan: Rp0/bulan** |

Aturan anggaran:

- Jangan memasang metode pembayaran di layanan free tier; bila terpaksa, set spending limit Rp0.
- Layanan berbayar baru butuh persetujuan tertulis pemilik proyek.
- Sisihkan dana perpanjangan 60 hari sebelum jatuh tempo.
- Cadangan opsional untuk migrasi VPS: lihat [02 §8.4](02-DATA-AND-ARCHITECTURE.md#84-trigger-migrasi-ke-vps).

## 5. Hard Caps & Alert Rules

### 5.1 Ringkasan

| Sumber daya | Batas | Peringatan (80%) | Darurat (90%+) |
|---|---|---|---|
| Storage cPanel | 3 GB | 2,4 GB | 2,7 GB |
| Build Cloudflare Pages | 500/bulan | 400 | 450 |
| Vercel Hobby, data transfer | 100 GB/bulan | 80 GB | 90 GB |
| GitHub API | 5.000/jam | sisa ≤1.000 | sisa ≤200 |
| Email (batas **internal**) | 200/hari, 40/jam | 160/hari | 180/hari |
| Sentry | 5.000 error/bulan | 4.000 | 4.500 |

Batas kirim email AnymHost **tidak ditemukan** di sumber publik. Tanyakan ke support, lalu set `MAIL_HOURLY_CAP` dan `MAIL_DAILY_CAP` di bawah 80% dari angka resmi.

### 5.2 Storage cPanel

`disk_free_space()` di shared hosting melaporkan partisi server, **bukan** kuota akun. Hitung pemakaian sendiri dan cocokkan seminggu sekali dengan cPanel › Disk Usage.

```php
// app/Services/Ops/DiskUsage.php
public function bytes(): int
{
    $total = 0;
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
        config('ops.account_home'), \FilesystemIterator::SKIP_DOTS,
    ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

    foreach ($files as $file) {
        $total += $file->isFile() && ! $file->isLink() ? $file->getSize() : 0;
    }

    $db = DB::selectOne(
        'SELECT COALESCE(SUM(data_length + index_length), 0) AS b
         FROM information_schema.tables WHERE table_schema = DATABASE()'
    );

    return $total + (int) $db->b;
}
```

`ACCOUNT_HOME` menunjuk ke `/home/CPANEL_USER`. Pemindaian dijalankan per jam; bila terlalu berat untuk limit IO, turunkan menjadi harian.

| Level | Tindakan |
|---|---|
| 2,4 GB | Alert. Hapus backup lokal lama, log >3 hari, cache view; bersihkan Trash dan Spam mailbox |
| 2,7 GB | **Mode hemat**: `LOG_LEVEL=error`, simpan 1 backup lokal, `webhook_deliveries` 3 hari, tunda deploy non-darurat |
| 2,9 GB | Mode maintenance untuk operasi tulis, bersihkan manual, eskalasi upgrade paket |

### 5.3 Frontend

| Level | Tindakan |
|---|---|
| 80% | Matikan preview deployment untuk branch non-utama; gabungkan commit kecil |
| 90% | Bekukan deploy kecuali hotfix |
| Bandwidth (Vercel) | Kompres gambar, set cache header; pindah ke Cloudflare Pages bila berulang |

Hobby Vercel hanya untuk non-komersial. Bila contribo.id mulai menerima uang (sponsor, iklan, layanan berbayar), pindah sebelum itu terjadi.

```text
# public/_headers (Cloudflare Pages)
/assets/*
  Cache-Control: public, max-age=31536000, immutable
/*
  X-Content-Type-Options: nosniff
  Referrer-Policy: strict-origin-when-cross-origin
```

### 5.4 GitHub API

| Level | Tindakan |
|---|---|
| Sisa ≤1.000 | Hentikan backfill dan sinkron non-kritis sampai `x-ratelimit-reset` |
| Sisa ≤200 | Hanya login dan pemrosesan webhook tanpa panggilan API; flag kualitas ditunda |
| `403`/`429` secondary | Hormati `retry-after`, kirim alert, audit loop job |

### 5.5 Email

| Level | Tindakan |
|---|---|
| 160/hari | Alert; ubah pengingat individual menjadi digest |
| 180/hari | Hanya email keamanan dan akun |
| 200/hari | Berhenti kirim, antrekan ke hari berikutnya |
| Bounce >5% | Hentikan kampanye, periksa daftar dan SPF/DKIM/DMARC |

Alert operasional dikirim lewat Discord/Telegram sehingga tidak menghabiskan kuota email.

## 6. Operasional

### 6.1 Severity

| Level | Contoh | Target respons |
|---|---|---|
| SEV1 | Situs/API mati, kebocoran data atau secret | ≤1 jam |
| SEV2 | Webhook atau queue macet, login gagal | ≤8 jam |
| SEV3 | Kuota 80%, error sporadis | ≤3 hari |

Ini target tim relawan, bukan SLA kontraktual. Tetapkan jadwal jaga mingguan.

### 6.2 Runbook singkat

| Gejala | Cek | Perbaikan |
|---|---|---|
| `scheduler: fail` | cPanel Cron Jobs, path PHP | Perbaiki cron; lock tersangkut akan lepas sendiri setelah masa `withoutOverlapping` |
| `queue: fail` | `failed_jobs`, log | Perbaiki penyebab, redeploy |
| `database: fail` | Status MySQL di cPanel, kuota disk | Bebaskan disk atau hubungi AnymHost |
| Error 508 | Resource Usage | Naikkan cache, cari query lambat atau bot |
| Webhook 401 massal | Secret di GitHub App vs `.env` | Samakan, lalu redeliver |
| Email masuk spam | Header SPF/DKIM/DMARC | Perbaiki record DNS |

### 6.3 Rutinitas

| Frekuensi | Kegiatan |
|---|---|
| Harian | Lihat alert dan issue Sentry baru |
| Mingguan | Disk Usage, Resource Usage, p95, KPI PRD |
| Bulanan | Uji restore backup, update dependency, laporan biaya |
| Kuartalan | Cek perubahan kuota free tier, rotasi secret, evaluasi trigger VPS |

### 6.4 Checklist setup

- [ ] Cron `schedule:run` aktif dan heartbeat terbaca
- [ ] Monitor Web, API health, dan SSL dibuat
- [ ] Discord/Telegram dan email luar domain terdaftar sebagai penerima
- [ ] Uji alert dengan mematikan cron 10 menit
- [ ] Sentry `api` dan `web` menerima error uji
- [ ] `ops:check-quotas` diuji dengan ambang diturunkan
- [ ] Batas email resmi AnymHost sudah ditanyakan
- [ ] Pengingat perpanjangan domain dan hosting dibuat

## 7. Referensi Eksternal (diakses 2026-12-07)

Sumber resmi:

- [Menangani delivery webhook gagal — GitHub Docs](https://docs.github.com/en/webhooks/using-webhooks/handling-failed-webhook-deliveries)
- [Rate limit OAuth app — GitHub Docs](https://docs.github.com/en/apps/oauth-apps/building-oauth-apps/rate-limits-for-oauth-apps)
- [Default `pull_request_target` lebih aman — GitHub Changelog](https://blog.github.com/changelog/2026-06-18-safer-pull_request_target-defaults-for-github-actions-checkout/)
- [Release notes Laravel](https://laravel.com/docs/13.x/releases)
- [Limit resource hosting — AnymHost](https://anymhost.id/blog/limit-resource-hosting-anymhost/)

Sumber pihak ketiga (verifikasi ulang di situs penyedia):

- [Batas Cloudflare Pages free](https://freecloudzone.com/articles/cloudflare-pages-free-tier-limits-2026/)
- [Batas Vercel Hobby](https://costbench.com/software/developer-tools/vercel/free-plan/)
- [Better Stack vs UptimeRobot](https://betterstack.com/community/comparisons/better-stack-vs-uptimerobot/)
- [Harga Sentry](https://last9.io/blog/sentry-pricing/)
