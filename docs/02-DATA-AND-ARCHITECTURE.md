# 02 — Data & Architecture

| Atribut | Nilai |
|---|---|
| Status | Draft untuk direview tim |
| Tanggal | 2026-12-07 |
| Stack | Laravel 13 (PHP ≥8.3), MySQL/MariaDB, React + TypeScript + Vite + Tailwind |
| Dokumen terkait | [01 PRD](01-PRD.md) · [03 Eval & Guardrails](03-EVAL-SUITE-AND-GUARDRAILS.md) · [04 Monitoring & Biaya](04-MONITORING-AND-COST-BUDGET.md) · [05 API Contract](05-API-CONTRACT.md) |

> **Cek sebelum coding:** pastikan cPanel AnymHost menyediakan PHP 8.3+ (MultiPHP Manager) dengan ekstensi `pdo_mysql`, `mbstring`, `openssl`, `curl`, `intl`, serta Cron Jobs per menit. Bila hanya PHP 8.2, gunakan Laravel 12 dan jadwalkan upgrade sebelum dukungan keamanannya berakhir (24 Februari 2027).

## 1. Prinsip Arsitektur

1. **Webhook dulu, polling sebagai jaring pengaman.** Request pengguna tidak pernah memanggil GitHub API secara sinkron, kecuali saat login.
2. **Terima cepat, proses belakangan.** Endpoint webhook hanya verifikasi, simpan, balas `202`.
3. **GitHub adalah sumber kebenaran** untuk kode dan PR; MySQL adalah proyeksi baca ditambah data milik platform (klaim, verifikasi, profil).
4. **Tanpa daemon.** Semua pekerjaan latar digerakkan cron.

## 2. Diagram Arsitektur

### 2.1 C4 Level 1 — Konteks

```mermaid
flowchart LR
    K["Kontributor"]
    M["Maintainer"]
    R["Rekruter"]
    C["contribo.id platform"]
    GH["GitHub: repositori project di katalog"]
    MAIL["Email developer@contribo.id"]
    MON["Monitoring eksternal"]

    K -->|"cari & klaim issue"| C
    M -->|"verifikasi & pantau review"| C
    R -->|"baca profil publik"| C
    K -->|"fork & PR"| GH
    M -->|"review, merge, label"| GH
    GH -->|"webhook & API"| C
    C -->|"notifikasi"| MAIL
    MON -->|"health check"| C
```

### 2.2 C4 Level 2 — Container

```mermaid
flowchart TB
    U["Browser"]

    subgraph EDGE["Edge CDN gratis"]
        WEB["contribo-web<br/>React SPA statis<br/>contribo.id"]
    end

    subgraph CP["AnymHost cPanel (163.223.227.8)"]
        API["contribo-api<br/>Laravel REST<br/>api.contribo.id"]
        CRON["cPanel Cron<br/>schedule:run tiap menit"]
        WORK["Queue worker singkat<br/>queue:work --stop-when-empty"]
        DB[("MySQL<br/>data, jobs, cache, sessions")]
        FS["storage/<br/>log harian 7 hari"]
        SMTP["SMTP cPanel"]
    end

    subgraph GHX["GitHub"]
        OAUTH["OAuth App<br/>login user"]
        APP["GitHub App<br/>webhook + token instalasi"]
        REST["REST / GraphQL API"]
        GHA["GitHub Actions"]
    end

    U -->|"HTTPS aset statis"| WEB
    U -->|"HTTPS JSON + cookie Sanctum"| API
    U -->|"redirect login user"| OAUTH
    U -->|"email/password admin"| API
    OAUTH -->|"callback code"| API
    APP -->|"POST webhook bertanda tangan"| API
    API --> DB
    API --> FS
    CRON --> WORK
    WORK --> DB
    WORK -->|"sinkron & rekonsiliasi"| REST
    WORK --> SMTP
    GHA -->|"FTPS deploy"| API
    GHA -->|"build & publish"| WEB
```

### 2.3 Alur webhook

```mermaid
sequenceDiagram
    participant GH as GitHub
    participant API as Laravel API
    participant DB as MySQL
    participant Q as Worker (cron)

    GH->>API: POST /api/v1/webhooks/github
    API->>API: cek ukuran dan X-Hub-Signature-256
    alt signature salah
        API-->>GH: 401
    else valid
        API->>DB: INSERT webhook_deliveries (delivery_guid UNIQUE)
        alt duplikat dan sudah diproses
            API-->>GH: 200 duplicate
        else baru atau pernah gagal
            API->>DB: INSERT jobs
            API-->>GH: 202 (target p95 < 300 ms, batas GitHub 10 detik)
        end
    end
    Q->>DB: ambil job
    Q->>DB: SELECT pull_request FOR UPDATE
    Q->>Q: abaikan bila event lebih lama dari data tersimpan
    Q->>DB: upsert PR dan catat event
```

## 3. Ketersediaan & Sumber Data

### 3.1 Integrasi GitHub

| Komponen | Fungsi | Izin |
|---|---|---|
| **OAuth App** (Socialite) | Login user biasa | `read:user`, `user:email`, `public_repo` (membuat repo project atas nama user; token disimpan terenkripsi di `users.github_token`) |
| **Laravel Auth** | Login admin memakai email dan password yang di-hash (admin tidak perlu akun GitHub); sesi memakai cookie Sanctum | Tidak ada credential yang dikirim ke layanan pihak ketiga |
| **GitHub App** (dipasang di organisasi contribo-id) | Webhook, sinkronisasi, redelivery | Repository: Metadata (read), Issues (read), Pull requests (read). Organization: Members (read) |

Token OAuth pengguna **tidak disimpan**. Password admin disimpan sebagai hash Laravel dan hanya dapat diatur lewat prompt tersembunyi Artisan (`contribo:create-admin`, `contribo:set-admin-password`).

Hanya admin yang boleh membuat project (`POST /admin/projects`); user biasa mengusulkan lewat `project-proposals`. Di hosting tanpa SSH, **admin pertama dibuat lewat phpMyAdmin**: buat hash di komputer sendiri (password diketik sendiri, jangan dikirim ke siapa pun), lalu sisipkan satu baris.

```bash
docker compose exec app php -r "echo password_hash(readline('Password: '), PASSWORD_BCRYPT, ['cost' => 12]), PHP_EOL;"
```

```sql
INSERT INTO users (name, email, role, password, areas, consented_at, created_at, updated_at)
VALUES ('Admin Contribo', 'admin@contoh.id', 'admin', 'HASH_DARI_LANGKAH_DI_ATAS', '["web"]', NOW(), NOW(), NOW());
```

Migrasi `allow_admin_accounts_without_github` harus sudah berjalan (kolom `github_id` dan `github_login` boleh kosong). Sinkronisasi memakai token installation GitHub App yang diatur lewat `GITHUB_APP_INSTALLATION_ID` (berumur 1 jam, di-cache 50 menit).

Event yang dilanggan: `pull_request`, `pull_request_review`, `issues`, `repository`. Jangan melanggan `push` atau `*`.

### 3.2 Pemetaan data

| Data | Sumber | Cara ambil | Kesegaran | Disimpan |
|---|---|---|---|---|
| Profil user | `GET /user`, `GET /user/emails` | **Real-time** saat login | Saat login | `users` |
| Repositori | `GET /installation/repositories` | Webhook `repository` + sinkron harian | ≤24 jam | `repositories` |
| Issues & label | `GET /repos/{o}/{r}/issues` | Webhook `issues` + rekonsiliasi per jam (`since`, ETag) | ≤2 menit | `issues` |
| Pull requests | `GET /repos/{o}/{r}/pulls` | Webhook `pull_request` + rekonsiliasi per jam | ≤2 menit | `pull_requests` |
| Review | Webhook `pull_request_review` | Webhook | ≤2 menit | `pull_requests.first_review_at`, `review_state` |
| Daftar file PR | `GET /repos/{o}/{r}/pulls/{n}/files` | Sekali saat merge | Sekali | Ringkasan di `pull_requests.quality_flags` |
| Riwayat awal repo | GraphQL | Backfill sekali saat proyek disetujui | Sekali | `issues`, `pull_requests` |

Catatan: `merged` **bukan** nilai `action`. Merge dikirim sebagai `action=closed` dengan `pull_request.merged=true`.

### 3.3 Endpoint API v1

Daftar endpoint, bentuk request dan response, serta format error ada di [05 API Contract](05-API-CONTRACT.md).

## 4. Skema Database

Sumber kebenaran skema adalah `database/migrations/`.

| Domain | Tabel |
|---|---|
| Akun | `users`, `sessions` |
| Katalog | `projects`, `project_tags`, `project_maintainers`, `project_members`, `project_proposals`, `checklist_progress` |
| Data GitHub | `issues`, `issue_claims`, `pull_requests`, `activities`, `webhook_deliveries` |
| Komunitas | `project_follows`, `notifications`, `threads`, `replies`, `board_tasks` |
| Moderasi & reward | `reports`, `user_badges`, `testimonials` |
| Belajar | `learning_modules`, `learning_progress` |
| Operasional | `email_logs`, `metric_snapshots` |

```mermaid
erDiagram
    users ||--o{ issue_claims : membuat
    users ||--o{ pull_requests : menulis
    projects ||--o{ issues : memiliki
    projects ||--o{ pull_requests : memiliki
    projects ||--o{ threads : memiliki
    projects ||--o{ board_tasks : memiliki
    issues ||--o{ issue_claims : diklaim
    threads ||--o{ replies : berisi
    users ||--o{ testimonials : menerima
```

Retensi: `webhook_deliveries` dihapus setelah 14 hari (`contribo:prune`).

## 5. Rate Limit & Idempotency

### 5.1 Anggaran GitHub API (5.000 request/jam)

| Pekerjaan | Frekuensi | Estimasi pada 25 repo |
|---|---|---|
| Rekonsiliasi issues + PR | Per jam | ≤50 |
| Daftar file PR yang di-merge | Per merge | ≤30 |
| Cek delivery webhook gagal | Tiap 15 menit | ≤8 |
| Sinkron daftar repo | Harian | <5 |
| **Total jam puncak** | | **<100 (≈2% kuota)** |

Backfill GraphQL memakai kuota poin terpisah.

Aturan wajib:

1. **Conditional request:** simpan `ETag` per URL; respons `304` pada request terautentikasi tidak mengurangi kuota utama.
2. **Baca header** `x-ratelimit-remaining` dan `x-ratelimit-reset` di setiap respons.
3. **Ambang:** sisa <1.000 → hentikan pekerjaan non-kritis; sisa <200 → hentikan semua kecuali login.
4. **`403`/`429`:** hormati `retry-after`; tanpa header itu, tunggu minimal 60 detik lalu backoff eksponensial.
5. **Serial, bukan paralel** untuk menghindari secondary rate limit.
6. **Hindari Search API** (limit jauh lebih kecil).

```php
// app/Services/GitHub/GitHubClient.php
public function get(string $path, array $query = [], bool $critical = false): ?array
{
    $remaining = Cache::get('gh:remaining', 5000);
    if (! $critical && $remaining < 1000) {
        throw new RateBudgetExceeded(Cache::get('gh:reset'));
    }

    $key = 'gh:etag:'.sha1($path.'?'.http_build_query($query));
    $cached = Cache::get($key);

    $res = Http::baseUrl('https://api.github.com')
        ->withToken($this->tokens->installationToken())
        ->withHeaders(array_filter([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => config('services.github_app.api_version'),
            'User-Agent' => 'contribo-api',
            'If-None-Match' => $cached['etag'] ?? null,
        ]))
        ->timeout(10)
        ->get($path, $query);

    if ($res->header('x-ratelimit-remaining') !== '') {
        Cache::put('gh:remaining', (int) $res->header('x-ratelimit-remaining'), 3600);
        Cache::put('gh:reset', (int) $res->header('x-ratelimit-reset'), 3600);
    }

    if ($res->status() === 304) {
        return $cached['body'];
    }

    $res->throw();
    Cache::put($key, ['etag' => $res->header('ETag'), 'body' => $res->json()], now()->addDay());

    return $res->json();
}
```

### 5.2 Idempotency dan event tidak berurutan

| Masalah | Solusi |
|---|---|
| Delivery sama dikirim ulang | `delivery_guid` UNIQUE dari header `X-GitHub-Delivery` |
| Redelivery atas event yang dulu gagal (GUID sama) | Bila status `failed`, proses ulang, jangan ditolak sebagai duplikat |
| Event lama tiba setelah event baru | Bandingkan `pull_request.updated_at` dengan `github_updated_at` |
| `merged` tertimpa `open` | `merged` adalah status terminal |
| Dua worker memproses PR sama | `lockForUpdate()` dalam transaksi |
| Event hilang saat server mati | GitHub tidak mengirim ulang otomatis dan jendela redelivery hanya 3 hari: cek delivery gagal tiap 15 menit, rekonsiliasi per jam |

```php
// app/Services/GitHub/ApplyPullRequestEvent.php
DB::transaction(function () use ($repo, $data, $action) {
    $pr = PullRequest::where('github_pr_id', $data['id'])->lockForUpdate()->first();
    $incoming = Carbon::parse($data['updated_at']);

    $state = ($data['merged'] ?? false) ? 'merged' : $data['state'];
    $stale = $pr && $incoming->lt($pr->github_updated_at);
    $regression = $pr?->state === 'merged' && $state !== 'merged';

    // event "merged" selalu diterapkan walau timestamp-nya lebih lama
    $apply = $state === 'merged' || (! $stale && ! $regression);

    if ($apply) {
        $pr = PullRequest::updateOrCreate(
            ['github_pr_id' => $data['id']],
            PullRequestMapper::map($repo, $data, $state, $pr?->github_updated_at, $incoming),
        );
    }
    // github_updated_at disimpan sebagai max(lama, baru); lalu catat pull_request_events
});
```

## 6. Mengatasi Keterbatasan Shared Hosting

| Keterbatasan | Solusi |
|---|---|
| Tanpa SSH | Build di GitHub Actions, unggah via FTPS; artisan dijalankan oleh cron |
| Tanpa daemon/Supervisor | `queue:work --stop-when-empty` tiap menit |
| Tanpa Redis | Driver `database` untuk queue, cache, session, lock |
| Tanpa Docker | Tidak diperlukan di produksi |
| Latensi job sampai 60 detik | Diterima; UI menampilkan "terakhir disinkron" |
| Resource terbatas (Elite: 1 vCPU, 512 MB RAM, EP 25, NPROC 50, IO 10 MB/s)¹ | Paginasi, index, cache respons publik, satu worker saja |
| `proc_open` mungkin dinonaktifkan | Pakai `Schedule::call` + `Artisan::call` |

¹ Angka dari tabel limit resource di blog AnymHost; konfirmasi di cPanel › Resource Usage.

### 6.1 Cron cPanel

```cron
* * * * * /usr/local/bin/ea-php83 /home/CPANEL_USER/contribo-api/artisan schedule:run >> /dev/null 2>&1
```

Path binary PHP berbeda antar-host; periksa di cPanel.

### 6.2 Scheduler

Implementasi yang berlaku ada di `routes/console.php`. Cuplikan di bawah adalah rancangan awal; di shared hosting set `QUEUE_DRAIN_VIA_SCHEDULER=true`.

```php
// routes/console.php
use Illuminate\Support\Facades\{Artisan, Cache, Schedule};

Schedule::call(fn () => Cache::forever('heartbeat:scheduler', now()->timestamp))
    ->everyMinute();

Schedule::call(fn () => Artisan::call('deploy:finalize'))
    ->name('deploy-finalize')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => Artisan::call('queue:work', [
    '--stop-when-empty' => true, '--max-time' => 50, '--tries' => 3,
    '--backoff' => 30, '--memory' => 128,
]))->name('queue-drain')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => Artisan::call('github:redeliver-failed'))->name('redeliver')->everyFifteenMinutes();
Schedule::call(fn () => Artisan::call('github:reconcile'))->name('reconcile')->hourly()->withoutOverlapping(30);
Schedule::call(fn () => Artisan::call('claims:expire'))->name('claims')->hourly();
Schedule::call(fn () => Artisan::call('ops:check-quotas'))->name('quotas')->hourly();
Schedule::call(fn () => Artisan::call('ops:prune'))->name('prune')->dailyAt('02:00');
Schedule::call(fn () => Artisan::call('metrics:snapshot'))->name('metrics')->dailyAt('02:30');
```

### 6.3 `.env` produksi (contoh, tanpa nilai rahasia)

```dotenv
APP_NAME=contribo
APP_ENV=production
APP_DEBUG=false
APP_KEY=
APP_URL=https://api.contribo.id
FRONTEND_URL=https://contribo.id
FRONTEND_REDIRECT_URLS=https://contribo.id,http://localhost:5173
APP_TIMEZONE=UTC

DB_CONNECTION=mysql
DB_HOST=localhost
DB_DATABASE=cpaneluser_contribo
DB_USERNAME=cpaneluser_api
DB_PASSWORD=

CACHE_STORE=database
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=120
SESSION_DRIVER=database
SESSION_LIFETIME=10080
SESSION_DOMAIN=.contribo.id
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
SANCTUM_STATEFUL_DOMAINS=contribo.id

LOG_CHANNEL=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=7

GITHUB_CLIENT_ID=
GITHUB_CLIENT_SECRET=
GITHUB_REDIRECT_URI=https://api.contribo.id/auth/github/callback
GITHUB_APP_ID=
GITHUB_APP_INSTALLATION_ID=
GITHUB_APP_PRIVATE_KEY_PATH=/home/CPANEL_USER/secrets/github-app.pem
GITHUB_WEBHOOK_SECRET=
GITHUB_API_VERSION=2022-11-28

MAIL_MAILER=smtp
MAIL_HOST=mail.contribo.id
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=developer@contribo.id
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=developer@contribo.id
MAIL_HOURLY_CAP=40
MAIL_DAILY_CAP=200

SENTRY_LARAVEL_DSN=
SENTRY_TRACES_SAMPLE_RATE=0
ALERT_DISCORD_WEBHOOK_URL=
ACCOUNT_HOME=/home/CPANEL_USER
```

`FRONTEND_REDIRECT_URLS` adalah allowlist origin frontend. Backend menambahkan host/port dari daftar ini ke domain stateful Sanctum dan CORS. Untuk origin localhost yang di-allowlist, cookie sesi memakai `SameSite=None` agar request lintas situs bisa membawa sesi; `SESSION_SECURE_COOKIE=true` wajib di production. Browser yang memblokir third-party cookies tetap dapat membatasi login dari localhost.

Pemetaan ke config (wajib, karena `env()` di luar file config bernilai `null` setelah `config:cache`):

```php
// config/services.php
'github' => [
    'client_id' => env('GITHUB_CLIENT_ID'),
    'client_secret' => env('GITHUB_CLIENT_SECRET'),
    'redirect' => env('GITHUB_REDIRECT_URI'),
],
'github_app' => [
    'app_id' => env('GITHUB_APP_ID'),
    'installation_id' => env('GITHUB_APP_INSTALLATION_ID'),
    'private_key_path' => env('GITHUB_APP_PRIVATE_KEY_PATH'),
    'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
    'api_version' => env('GITHUB_API_VERSION', '2022-11-28'),
],
'alerts' => ['discord_url' => env('ALERT_DISCORD_WEBHOOK_URL')],

// config/mail.php (tambahan)
'hourly_cap' => (int) env('MAIL_HOURLY_CAP', 40),
'daily_cap' => (int) env('MAIL_DAILY_CAP', 200),

// config/ops.php
return ['account_home' => env('ACCOUNT_HOME')];
```

Frontend (`contribo-web`):

```dotenv
VITE_API_URL=https://api.contribo.id
VITE_SENTRY_DSN=
```

Semua variabel `VITE_*` ikut terkirim ke browser. Jangan menaruh secret di sana.

### 6.4 Struktur di server

```text
/home/CPANEL_USER/
├── contribo-api/        # aplikasi Laravel (di luar public_html)
│   ├── public/          # document root api.contribo.id
│   ├── storage/
│   └── .env             # dibuat manual, tidak pernah ditimpa deploy
└── secrets/             # private key GitHub App, chmod 600
```

### 6.5 CI/CD via GitHub Actions + FTPS

```yaml
# .github/workflows/deploy.yml
name: deploy
on:
  push:
    branches: [main]

permissions:
  contents: read

concurrency:
  group: deploy-production
  cancel-in-progress: false

jobs:
  test:
    uses: ./.github/workflows/ci.yml   # lihat dokumen 03 §3.3

  deploy:
    needs: test
    runs-on: ubuntu-latest
    environment: production
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.3', coverage: none }
      - run: composer install --no-dev --optimize-autoloader --no-interaction
      - run: mkdir -p storage/app && echo "${{ github.sha }}" > storage/app/deploy.flag
      - run: sudo apt-get update -qq && sudo apt-get install -y -qq lftp
      - name: Unggah lewat FTPS
        run: lftp ...   # isi lengkap di .github/workflows/deploy.yml
```

Catatan operasional:

- Buat **akun FTP khusus** yang dikunci ke folder `contribo-api/`.
- Pin action pihak ketiga ke **commit SHA** sebelum produksi.
- Unggahan memakai `lftp` (satu sesi, 2 koneksi; server menolak bila terlalu banyak). `vendor/` dikirim penuh hanya bila `composer.lock` berubah; penandanya `vendor/.composer-lock-hash` di server. Hapus file itu bila `vendor/` perlu diperiksa ulang.
- File yang dihapus dari repo ikut dihapus di server hanya untuk `app/`, `config/`, `database/`, `resources/`, dan `routes/`.
- `public/.htaccess` tidak diunggah karena cPanel menyimpan pilihan versi PHP di situ. Perubahannya di repo harus disalin manual ke server.
- Server FTP tidak mengirim sertifikat perantara; disediakan di `.github/certs/`.
- Folder `storage/framework/{cache,sessions,views}` dan `storage/logs` dibuat manual sekali di server.
- Bila sertifikat FTPS ditolak, pakai hostname server hosting sesuai sertifikatnya; jangan turunkan ke `security: loose`.
- Deploy FTPS **tidak atomik**. Rilis di jam sepi.

`deploy:finalize` memeriksa `storage/app/deploy.flag`. Bila ada, jalankan `migrate --force`, `config:cache`, `route:cache`, lalu hapus flag. Dengan cara ini tidak ada endpoint publik untuk menjalankan migrasi. Karena kode baru aktif sebelum migrasi (jeda ≤1 menit), migrasi harus **backward compatible** (pola expand → contract). Rollback: revert commit di `main`; jangan mengandalkan `migrate:rollback`.

## 7. DNS & Hosting Frontend

| Opsi | Syarat | Kelebihan | Kekurangan |
|---|---|---|---|
| **A. Cloudflare Pages (disarankan)** | Domain apex harus menjadi zone Cloudflare, sehingga nameserver dipindah dari `dns1/dns2.anymhost.id` | Bandwidth statis tidak dibatasi, WAF dan rate limit dasar | Semua record harus disalin |
| B. Vercel Hobby | Tambah A record sesuai instruksi dashboard Vercel di DNS AnymHost | DNS tidak berubah | Hanya untuk penggunaan non-komersial |

Checklist migrasi opsi A:

1. Ekspor seluruh zone dari cPanel Zone Editor.
2. Salin record `A api → 163.223.227.8`, `MX`, SPF, DKIM, DMARC, `mail`, `ftp`, dan record verifikasi GitHub.
3. Set `api`, `mail`, `ftp` sebagai **DNS only** pada awalnya agar AutoSSL, SMTP, dan FTPS tetap berfungsi.
4. Ganti nameserver di Jagoan Hosting.
5. Uji kirim-terima email dan perpanjangan SSL.

Konfigurasi SPA di Cloudflare Pages: tanpa file `404.html`, Pages sudah mengarahkan route ke `index.html`. Di Vercel:

```json
{ "rewrites": [{ "source": "/(.*)", "destination": "/index.html" }] }
```

## 8. Kelayakan Biaya & Kapasitas

### 8.1 Biaya tetap

| Item | Per tahun | Per bulan (rata-rata) |
|---|---|---|
| Domain `contribo.id` (Jagoan Hosting) | Rp210.000 | Rp17.500 |
| AnymHost Cheap Hosting Elite | Rp110.000 | Rp9.167 |
| Frontend, GitHub, monitoring | Rp0 | Rp0 |
| **Total** | **Rp320.000** | **Rp26.667** |

Unit economics: pada 500 pengguna aktif bulanan, biaya ≈ Rp53 per pengguna per bulan. Verifikasi harga perpanjangan di invoice, karena bisa berbeda dari harga tahun pertama.

### 8.2 Estimasi kapasitas

> Estimasi perhitungan, **belum diuji**. Validasi dengan load test (dokumen 03 §1.4) sebelum rilis publik.

Asumsi: 30–50 MB RAM per proses PHP, 512 MB total, sebagian dipakai worker, sehingga ±8 request PHP bersamaan. Rata-rata waktu proses 150 ms.

| Dimensi | Nyaman | Batas waspada |
|---|---|---|
| Throughput API berkelanjutan | 10 req/detik | 25 req/detik |
| Concurrent users aktif (≈1 request/10 detik) | 100 | 200 |
| Pengguna terdaftar | 3.000 | 5.000 |
| Pengguna aktif bulanan | 1.500 | 2.500 |
| Webhook per hari | 2.000 | 5.000 |

### 8.3 Anggaran storage 3 GB

| Komponen | Alokasi |
|---|---|
| Aplikasi + `vendor` | 200 MB |
| MySQL | 500 MB |
| Mailbox `developer@` | 500 MB |
| Backup lokal (2 salinan) | 400 MB |
| Log | 100 MB |
| Cache, session, lain-lain | 300 MB |
| **Total terencana** | **2,0 GB** |
| Ambang alert | 2,4 GB |

Perkiraan data pada 5.000 user dan 20.000 PR berada di bawah 200 MB, jadi database bukan risiko utama. Risiko utama adalah email, log, dan backup.

### 8.4 Trigger migrasi ke VPS

Migrasi bila **satu** kondisi kritis atau **dua** kondisi peringatan terpenuhi.

| Metrik | Peringatan | Kritis |
|---|---|---|
| p95 latensi API | >300 ms selama 3 hari | >800 ms selama 1 hari |
| Resource fault / error 508 cPanel | >10 per hari | >100 per hari |
| Lag queue | >3 menit rutin | >15 menit |
| Storage setelah pembersihan | >2,4 GB | >2,7 GB |
| MySQL | >500 MB | >800 MB |
| Pengguna aktif bulanan | >1.500 | >2.500 |
| Kebutuhan fitur | — | Butuh worker persisten, WebSocket, atau Redis |

Urutan sebelum migrasi: optimasi query → cache publik → pindahkan backup dan email keluar → baru VPS. Perkiraan VPS entry (1–2 vCPU, 2 GB) Rp50.000–150.000/bulan; cek harga saat dibutuhkan.

## 9. Backup & Pemulihan

| Item | Frekuensi | Lokasi |
|---|---|---|
| Dump MySQL terkompresi dan terenkripsi | Harian | Lokal 2 salinan, offsite 30 hari |
| `.env` dan private key | Saat berubah | Password manager tim |
| Kode | Setiap commit | GitHub |

Offsite: workflow di repo **private** mengunduh dump via FTPS lalu menyimpannya. Jangan pernah menyimpan dump di repo atau artifact **publik**. Enkripsi dengan `age` sebelum meninggalkan server atau segera setelah diunduh. Uji restore tiap bulan.
