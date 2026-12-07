# 03 — Eval Suite & Guardrails

| Atribut | Nilai |
|---|---|
| Status | Draft untuk direview tim |
| Tanggal | 2026-12-07 |
| Dokumen terkait | [01 PRD](01-PRD.md) · [02 Arsitektur](02-DATA-AND-ARCHITECTURE.md) · [04 Monitoring & Biaya](04-MONITORING-AND-COST-BUDGET.md) · [05 API Contract](05-API-CONTRACT.md) |

Test yang sudah berjalan ada di `tests/Feature/` (PHPUnit). Cuplikan Pest di dokumen ini adalah rancangan awal. Bagian yang belum dibuat tercatat di [05 §6](05-API-CONTRACT.md#6-belum-dibuat).

## 1. API & Webhook Reliability Evals

### 1.1 Matriks skenario

| ID | Skenario | Hasil wajib | Gate |
|---|---|---|---|
| W01 | `opened` | Baris PR `open` terbuat | CI |
| W02 | `synchronize` | `head_sha` berubah, status tetap `open` | CI |
| W03 | `closed`, `merged=false` | `closed` | CI |
| W04 | `closed`, `merged=true` | `merged`, `merged_at` terisi | CI |
| W05 | `reopened` setelah `closed` | `open` | CI |
| W06 | Delivery GUID sama dikirim 2× | 1 baris delivery, 1 efek | CI |
| W07 | `opened` tiba setelah `merged` | Tetap `merged` | CI |
| W08 | `synchronize` usang tiba setelah yang baru | `head_sha` terbaru dipertahankan | CI |
| W09 | Signature salah atau tidak ada | `401`, tidak ada tulisan DB | CI |
| W10 | Payload >1 MB | `413` | CI |
| W11 | Event tak dilanggan | `202`, status `ignored` | CI |
| W12 | Redelivery atas delivery `failed` | Diproses ulang | CI |
| W13 | PR dari user yang belum daftar | Tersimpan; ditautkan saat user login | CI |
| W14 | `labeled contribo:valid` oleh bukan maintainer | Tidak terverifikasi | CI |
| W15 | Review `changes_requested` lalu `approved` | `review_state = approved`; urutan tiba terbalik tetap menghasilkan sama | CI |
| W16 | Review `dismissed` | `review_state = none` | CI |

Target: **100% lulus**. Kegagalan memblokir merge.

### 1.2 Test Pest

```php
<?php
// tests/Feature/GitHubWebhookTest.php

use App\Models\{PullRequest, Repository, WebhookDelivery};
use Illuminate\Support\Str;

function prPayload(string $action, array $pr = []): array
{
    return [
        'action' => $action,
        'repository' => ['id' => 999, 'full_name' => 'contribo-id/demo'],
        'sender' => ['id' => 1, 'login' => 'mhs'],
        'pull_request' => array_merge([
            'id' => 5001, 'number' => 7, 'title' => 'Tambah validasi form',
            'state' => 'open', 'merged' => false, 'merged_at' => null,
            'head' => ['sha' => str_repeat('a', 40)],
            'user' => ['id' => 1, 'login' => 'mhs'],
            'additions' => 20, 'deletions' => 2, 'changed_files' => 2,
            'created_at' => '2026-12-01T10:00:00Z',
            'updated_at' => '2026-12-01T10:00:00Z',
        ], $pr),
    ];
}

function sendWebhook(array $payload, ?string $guid = null, ?string $secret = null)
{
    $body = json_encode($payload);
    $secret ??= config('services.github_app.webhook_secret');

    return test()->call('POST', '/api/v1/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_GITHUB_DELIVERY' => $guid ?? (string) Str::uuid(),
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

beforeEach(function () {
    config([
        'queue.default' => 'sync',
        'services.github_app.webhook_secret' => 'test-secret',
    ]);
    Repository::factory()->create(['github_repo_id' => 999, 'is_active' => true]);
});

it('menyinkronkan siklus opened, synchronize, merged', function () {
    sendWebhook(prPayload('opened'))->assertStatus(202);

    sendWebhook(prPayload('synchronize', [
        'head' => ['sha' => str_repeat('b', 40)],
        'updated_at' => '2026-12-01T11:00:00Z',
    ]))->assertStatus(202);

    sendWebhook(prPayload('closed', [
        'state' => 'closed', 'merged' => true,
        'merged_at' => '2026-12-01T12:00:00Z',
        'head' => ['sha' => str_repeat('b', 40)],
        'updated_at' => '2026-12-01T12:00:00Z',
    ]))->assertStatus(202);

    $pr = PullRequest::sole();
    expect($pr->state)->toBe('merged')
        ->and($pr->head_sha)->toBe(str_repeat('b', 40))
        ->and($pr->verification_status)->toBe('pending');
});

it('menandai closed tanpa merge', function () {
    sendWebhook(prPayload('closed', ['state' => 'closed']))->assertStatus(202);

    expect(PullRequest::sole()->state)->toBe('closed');
});

it('idempoten terhadap replay delivery', function () {
    $guid = (string) Str::uuid();

    sendWebhook(prPayload('opened'), $guid)->assertStatus(202);
    sendWebhook(prPayload('opened'), $guid)->assertOk();

    expect(WebhookDelivery::count())->toBe(1)
        ->and(PullRequest::count())->toBe(1);
});

it('tidak mundur dari merged karena event usang', function () {
    sendWebhook(prPayload('closed', [
        'state' => 'closed', 'merged' => true,
        'merged_at' => '2026-12-01T12:00:00Z',
        'updated_at' => '2026-12-01T12:00:00Z',
    ]));
    sendWebhook(prPayload('opened'));

    expect(PullRequest::sole()->state)->toBe('merged');
});

it('menolak signature palsu', function () {
    sendWebhook(prPayload('opened'), secret: 'salah')->assertUnauthorized();

    expect(WebhookDelivery::count())->toBe(0);
});
```

### 1.3 Latency budget

| Endpoint | p95 target (produksi) | Maks. query DB |
|---|---|---|
| `GET /api/v1/health` | <150 ms | 4 |
| `GET /api/v1/issues` | <300 ms | 5 |
| `GET /api/v1/users/{login}/portfolio` | <300 ms | 6 |
| `GET /api/v1/me` | <200 ms | 4 |
| `POST /api/v1/webhooks/github` | <300 ms | 4 |

Runner CI jauh berbeda dari shared hosting. Karena itu CI menjaga **jumlah query** (deterministik), sedangkan latensi diukur di produksi.

```php
<?php
// tests/Feature/QueryBudgetTest.php
use App\Models\Issue;
use Illuminate\Support\Facades\DB;

it('katalog issue tidak melebihi 5 query', function () {
    Issue::factory()->count(50)->create();
    DB::enableQueryLog();

    $this->getJson('/api/v1/issues')->assertOk();

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(5);
});
```

Tambahkan `Model::preventLazyLoading(! app()->isProduction());` untuk menangkap N+1. Jalankan test database di MySQL (service container), bukan SQLite, karena skema memakai generated column dan row lock.

### 1.4 Load test pra-rilis

```js
// tests/load/smoke.js — jalankan: k6 run tests/load/smoke.js
import http from 'k6/http';
import { sleep } from 'k6';

export const options = {
  stages: [
    { duration: '1m', target: 25 },
    { duration: '3m', target: 50 },
    { duration: '1m', target: 0 },
  ],
  thresholds: {
    http_req_duration: ['p(95)<300'],
    http_req_failed: ['rate<0.01'],
  },
};

export default function () {
  http.get(`${__ENV.BASE_URL}/api/v1/issues?page=1`);
  sleep(10);
}
```

Baca syarat layanan AnymHost dan beri tahu support sebelum load test; jalankan di jam sepi, berhenti bila muncul error 508. Rate limiter akan membatasi satu IP, jadi naikkan limit sementara hanya selama uji.

## 2. Portfolio & Matching Quality Evals

### 2.1 Aturan verifikasi

Sebuah PR berstatus `verified` **hanya jika semua** terpenuhi:

1. `state = merged`.
2. Berlabel `contribo:valid`.
3. Pemberi label adalah maintainer repo tersebut (`repository_maintainers`).
4. Pemberi label **bukan** penulis PR.
5. Tidak berlabel `contribo:invalid`.
6. Repo berstatus aktif di platform.

Mencabut `contribo:valid` atau menambah `contribo:invalid` mengembalikan status dan menghapusnya dari portofolio.

Heuristik di bawah **tidak pernah memverifikasi dan tidak pernah menolak otomatis**. Fungsinya hanya memberi peringatan kepada maintainer.

### 2.2 Flag kualitas

| Flag | Kondisi |
|---|---|
| `whitespace_only` | Seluruh perubahan hilang setelah whitespace dinormalisasi |
| `trivial_docs` | Hanya `*.md` dan kata yang berubah <10 |
| `generated_only` | Hanya lockfile, `dist/`, `build/`, `vendor/`, file minified |
| `tiny_change` | <5 baris bermakna |
| `bulk_import` | >2.000 baris ditambah dalam satu PR |
| `duplicate_pattern` | Penulis punya ≥3 PR serupa dalam 7 hari |
| `no_linked_issue` | Tidak ada referensi issue |
| `binary_only` | Hanya aset biner (wajar untuk UI/UX, perlu dilihat manual) |

Bug satu baris bisa sangat bernilai, sehingga `tiny_change` bukan alasan penolakan.

### 2.3 Golden dataset

Simpan di `tests/Fixtures/pr-quality/*.json`, minimal 40 kasus, dilabeli dua reviewer. Isi saat ini masih **draf** yang dibuat bersama analyzer, jadi lulusnya belum membuktikan recall atau false positive.

```json
{
  "id": "readme-spacing-01",
  "area": "web",
  "files": [
    { "filename": "README.md", "status": "modified",
      "patch": "@@ -1 +1 @@\n-# Demo  App\n+# Demo App" }
  ],
  "labels": [],
  "expected_flags": ["whitespace_only", "trivial_docs", "tiny_change", "no_linked_issue"],
  "expected_verification": "pending"
}
```

```php
<?php
// tests/Feature/PrQualityEvalTest.php
use App\Services\Portfolio\QualityAnalyzer;

dataset('golden', fn () => collect(glob(__DIR__.'/../Fixtures/pr-quality/*.json'))
    ->mapWithKeys(fn ($f) => [basename($f) => [json_decode(file_get_contents($f), true)]])
    ->all());

it('menghasilkan flag sesuai golden dataset', function (array $case) {
    $flags = app(QualityAnalyzer::class)->flags($case['files']);

    expect($flags)->toEqualCanonicalizing($case['expected_flags']);
})->with('golden');
```

| Metrik | Target |
|---|---|
| PR terverifikasi tanpa label maintainer | **0** (mutlak) |
| Self-verification lolos | **0** (mutlak) |
| Recall flag spam pada golden dataset | ≥90% |
| False positive flag pada PR bermakna | ≤10% |
| Audit sampel bulanan: PR verified yang dinilai tidak bermakna | <2% dari 30 sampel |

### 2.4 Matching quality

Matching MVP = filter deterministik: bidang user ∩ bidang repo, level issue ≤ level user + 1, belum diklaim, urut `github_updated_at` terbaru.

| Eval | Target |
|---|---|
| Issue tertutup atau sudah diklaim muncul di rekomendasi | 0 |
| Pemula mendapat issue `advanced` | 0 |
| Dua user mengklaim issue sama secara bersamaan | Tepat 1 berhasil, 1 menerima `409` |
| Klaim yang berujung PR | Lihat KPI PRD |

## 3. Guardrails Repository & CI/CD

### 3.1 Pengaturan organisasi `contribo-id`

| Pengaturan | Nilai |
|---|---|
| 2FA wajib untuk member | Aktif |
| Base permission member | Read |
| Pembuatan repo oleh member | Nonaktif |
| Actions: approval untuk workflow dari fork | **Semua kontributor eksternal** |
| Default `GITHUB_TOKEN` | Read-only |
| Actions boleh approve PR | Nonaktif |
| Secret scanning + push protection | Aktif (gratis untuk repo publik) |
| Dependabot alerts | Aktif |
| Repo proyek | Publik (proteksi branch pada org Free hanya berlaku di repo publik) |
| Mahasiswa | Kontribusi lewat fork, tanpa akses write |

### 3.2 Ruleset `main`

Impor lewat Settings › Rules › Rulesets:

```json
{
  "name": "protect-main",
  "target": "branch",
  "enforcement": "active",
  "conditions": { "ref_name": { "include": ["~DEFAULT_BRANCH"], "exclude": [] } },
  "rules": [
    { "type": "deletion" },
    { "type": "non_fast_forward" },
    { "type": "pull_request", "parameters": {
        "required_approving_review_count": 1,
        "dismiss_stale_reviews_on_push": true,
        "require_code_owner_review": true,
        "require_last_push_approval": true,
        "required_review_thread_resolution": true } },
    { "type": "required_status_checks", "parameters": {
        "strict_required_status_checks_policy": true,
        "required_status_checks": [ { "context": "test" }, { "context": "secret-scan" } ] } }
  ]
}
```

Syarat ini butuh **minimal 2 maintainer** per repo, karena penulis tidak bisa menyetujui PR sendiri.

```text
# .github/CODEOWNERS
*                    @contribo-id/maintainers
/.github/            @contribo-id/core
/database/migrations @contribo-id/core
/config/             @contribo-id/core
```

### 3.3 Aturan workflow

| Aturan | Alasan |
|---|---|
| Validasi PR memakai `pull_request`, **dilarang** `pull_request_target` | `pull_request_target` berjalan dengan konteks dan secret repo induk |
| Dilarang `allow-unsafe-pr-checkout: true` | Membuka kembali celah yang kini ditutup `actions/checkout` |
| `workflow_run` tidak boleh mengeksekusi artifact dari fork | Jalur eskalasi alternatif |
| `permissions:` eksplisit minimal | Batasi dampak |
| Tidak ada `${{ github.event.* }}` langsung di `run:` | Script injection lewat judul PR atau nama branch |
| Secret produksi hanya di environment `production`, dibatasi branch `main` | PR tidak bisa membacanya |
| Tidak memakai self-hosted runner | Repo publik berisiko mengeksekusi kode asing |
| Action pihak ketiga di-pin ke commit SHA | Cegah tag disusupi |

GitHub memperketat `pull_request_target` sepanjang 2026; perlindungan bawaan itu pelengkap, aturan di atas tetap wajib.

```yaml
# .github/workflows/ci.yml
name: ci
on:
  pull_request:
    branches: [main]
  workflow_call:          # dipakai ulang oleh deploy.yml

permissions:
  contents: read

concurrency:
  group: ci-${{ github.ref }}
  cancel-in-progress: true

jobs:
  test:
    runs-on: ubuntu-latest
    timeout-minutes: 10
    services:
      mysql:
        image: mysql:8.0
        env: { MYSQL_ALLOW_EMPTY_PASSWORD: 'yes', MYSQL_DATABASE: testing }
        ports: ['3306:3306']
        options: >-
          --health-cmd="mysqladmin ping" --health-interval=10s --health-retries=5
    env:
      DB_CONNECTION: mysql
      DB_HOST: 127.0.0.1
      DB_DATABASE: testing
      DB_USERNAME: root
    steps:
      - uses: actions/checkout@v7
        with: { persist-credentials: false }
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.3', coverage: none }
      - run: composer install --no-interaction --prefer-dist
      - run: cp .env.example .env && php artisan key:generate
      - run: composer audit
      - run: php artisan test

  secret-scan:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with: { fetch-depth: 0, persist-credentials: false }
      - run: >-
          docker run --rm -v "$PWD:/repo" ghcr.io/gitleaks/gitleaks:latest
          git /repo --redact --verbose
```

Ganti tag `latest` gitleaks dengan versi atau digest tetap.

### 3.4 Bila secret bocor

1. **Rotasi secret segera** (menghapus commit saja tidak cukup).
2. Periksa log akses dan pemakaian.
3. Perbarui `.env` produksi, jalankan ulang `config:cache` lewat deploy.
4. Bersihkan riwayat bila perlu.
5. Catat insiden, tanpa menyalin nilai secret.

## 4. Guardrails Aplikasi & Hosting

### 4.1 Validasi webhook

```php
<?php
// app/Http/Middleware/VerifyGitHubSignature.php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class VerifyGitHubSignature
{
    private const MAX_BYTES = 1_048_576;

    public function handle(Request $request, Closure $next)
    {
        abort_if((int) $request->header('Content-Length') > self::MAX_BYTES, 413);

        $body = $request->getContent();
        abort_if(strlen($body) > self::MAX_BYTES, 413);

        $secret = (string) config('services.github_app.webhook_secret');
        abort_if($secret === '', 500); // gagal tertutup

        $expected = 'sha256='.hash_hmac('sha256', $body, $secret);
        abort_unless(
            hash_equals($expected, (string) $request->header('X-Hub-Signature-256')),
            401
        );

        return $next($request);
    }
}
```

Content type webhook harus `application/json`. Payload PR di atas 1 MB tidak diharapkan; bila terjadi, rekonsiliasi per jam menutupnya.

### 4.2 Rate limit

```php
// app/Providers/AppServiceProvider.php (boot)
RateLimiter::for('api', fn (Request $r) => $r->user()
    ? Limit::perMinute(120)->by('u:'.$r->user()->id)
    : Limit::perMinute(60)->by('ip:'.$r->ip()));

RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
RateLimiter::for('claim', fn (Request $r) => Limit::perHour(10)->by('u:'.$r->user()->id));
RateLimiter::for('webhook', fn (Request $r) => Limit::perMinute(300)->by('gh-webhook'));
```

Mahasiswa satu kampus bisa berbagi satu IP publik; pantau `429` dan sesuaikan. Bila `api` kelak diproksi Cloudflare, konfigurasikan trusted proxies agar `ip()` benar.

### 4.3 CORS

```php
<?php
// config/cors.php
return [
    'paths' => ['api/*', 'auth/*', 'sanctum/csrf-cookie', 'logout'],
    'allowed_methods' => ['GET', 'POST', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => [env('FRONTEND_URL', 'https://contribo.id')],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-Requested-With', 'X-XSRF-TOKEN'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => true,
];
```

- Redirect `www.contribo.id` ke apex.
- Jangan mengizinkan `*.pages.dev` atau `*.vercel.app` di produksi.
- CORS hanya membatasi browser. Otorisasi (Policy) dan CSRF Sanctum tetap wajib.
- Test: request dengan `Origin: https://evil.example` tidak boleh menerima `Access-Control-Allow-Origin` yang cocok.

### 4.4 Guardrail aplikasi lain

| Area | Aturan |
|---|---|
| Debug | `APP_DEBUG=false` di produksi |
| Otorisasi | Policy untuk klaim, dashboard maintainer, admin |
| Input | Form Request; `per_page` maks. 50 |
| XSS | Judul issue/PR dirender sebagai teks; tanpa `dangerouslySetInnerHTML` |
| Redirect | Setelah login hanya ke `FRONTEND_URL` |
| Upload | **Tidak ada upload file** di MVP |
| File sensitif | Document root hanya `public/`; uji `https://api.contribo.id/.env` harus `404`/`403` |
| Header | `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, CSP pada SPA |

### 4.5 Penjaga disk, log, dan email

```php
// config/logging.php, channel daily
'daily' => [
    'driver' => 'daily',
    'path' => storage_path('logs/laravel.log'),
    'level' => env('LOG_LEVEL', 'warning'),
    'days' => env('LOG_DAILY_DAYS', 7),
    'replace_placeholders' => true,
],
```

Rotasi harian tidak membatasi **ukuran**. Satu error berulang bisa mengisi disk dalam sehari, jadi `ops:check-quotas` (per jam) juga:

- memotong log yang membuat total `storage/logs` >100 MB, dimulai dari yang tertua;
- membersihkan file `error_log` PHP di `public/`;
- mengaktifkan **mode hemat** pada 2,4 GB (lihat dokumen 04).

```php
// app/Services/Mail/MailQuota.php
public function allow(): bool
{
    $hour = EmailLog::where('sent_at', '>=', now()->subHour())->count();
    $day  = EmailLog::where('sent_at', '>=', now()->subDay())->count();

    return $hour < config('mail.hourly_cap') && $day < config('mail.daily_cap');
}
```

Semua notifikasi lewat queue dan `MailQuota`; email yang ditahan dijadwalkan ulang. Satu worker membuat hitungan ini cukup akurat.

## 5. Release Gate

| Gate | Syarat | Waktu |
|---|---|---|
| Merge PR | `test`, `secret-scan`, 1 approval | Setiap PR |
| Deploy | Test ulang lulus di `main` | Setiap push `main` |
| Rilis publik | W01–W16 lulus, load test lulus, restore backup diuji, `.env` tidak bisa diakses publik | Sekali |
| Audit bulanan | Sampel 30 PR verified, review akses org, rotasi token FTP tiap 90 hari | Bulanan |
