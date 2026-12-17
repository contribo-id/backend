# 05 — API Contract

| Atribut | Nilai |
|---|---|
| Status | Draft untuk direview tim backend dan frontend |
| Tanggal | 2026-12-07 |
| Base URL | `https://api.contribo.id` |
| Dokumen terkait | [01 PRD](01-PRD.md) · [02 Arsitektur](02-DATA-AND-ARCHITECTURE.md) · [03 Eval & Guardrails](03-EVAL-SUITE-AND-GUARDRAILS.md) · [04 Monitoring & Biaya](04-MONITORING-AND-COST-BUDGET.md) |

Dokumen ini adalah acuan endpoint. Perubahan bentuk request atau response harus diubah di sini dalam PR yang sama.

Spesifikasi OpenAPI: [openapi.yaml](openapi.yaml). Cara uji: [06 Testing Postman](06-TESTING-POSTMAN.md).

## 1. Konvensi

| Hal | Aturan |
|---|---|
| Format | JSON, `Accept: application/json` |
| Field | `snake_case` |
| Waktu | ISO 8601 UTC, contoh `2026-12-07T08:12:44Z` |
| Autentikasi | Cookie sesi Sanctum (SPA), bukan Bearer token |
| Objek tunggal | `{ "data": { } }` |
| Daftar | `{ "data": [ ], "links": { }, "meta": { } }` (paginator Laravel) |
| Paginasi | `page` (default 1), `per_page` (default 20, maks. 50) |
| Versi | Prefix `/api/v1`; perubahan yang merusak memakai `/api/v2` |

`GET /api/v1/health` dan endpoint webhook tidak memakai pembungkus `data`. Daftar admin (`projects`, `project-proposals`, `reports`) memakai format paginator Laravel tanpa `links`/`meta` terpisah.

### 1.1 Format error

```json
{
  "message": "Issue ini sudah diklaim.",
  "code": "issue_already_claimed",
  "errors": {}
}
```

`message` untuk ditampilkan, `code` untuk logika frontend, `errors` hanya terisi pada validasi (`422`).

| HTTP | `code` | Arti |
|---|---|---|
| 401 | `unauthenticated` | Belum login |
| 403 | `forbidden` | Tidak berhak |
| 403 | `consent_required` | Onboarding belum selesai |
| 403 | `account_suspended` | Akun disuspend |
| 403 | `admin_password_required` | Admin harus masuk melalui login password |
| 404 | `not_found` | Tidak ada, atau disembunyikan |
| 409 | `issue_already_claimed` | Ada klaim aktif lain |
| 409 | `claim_limit_reached` | Sudah 2 klaim aktif |
| 409 | `issue_closed` | Issue sudah ditutup |
| 419 | `csrf_mismatch` | Ambil ulang cookie CSRF |
| 422 | `validation_failed` | Input salah |
| 429 | `rate_limited` | Lihat header `Retry-After` |

## 2. Daftar Endpoint

Auth: **P** publik, **U** login, **O** sudah onboarding, **M** maintainer project, **T** tim project, **A** admin. Path berawalan `/api/v1` kecuali disebut lain.

### Akun

| Method | Path | Auth | Keterangan / body |
|---|---|---|---|
| GET | `/sanctum/csrf-cookie`, `/auth/github/redirect`, `/auth/github/callback` | P | Tanpa prefix |
| GET | `/api/v1/csrf-token` | P | Hanya untuk origin localhost yang di-allowlist; token CSRF untuk development, `Cache-Control: no-store` |
| POST | `/logout` | U | Tanpa prefix |
| POST | `admin/login` | P | `email`, `password` (admin tidak perlu akun GitHub); sukses `204`, sesi Sanctum diregenerasi, maks. 10 percobaan/menit per IP |
| GET | `me` | U | Profil sendiri |
| PATCH | `me` | U | `consent`, `areas[]` (1–2), `level`, `profile_public`, `cv_url` |
| DELETE | `me` | U | `confirm_login` |
| GET | `me/export`, `me/github` | U | Ekspor data; statistik profil GitHub |
| GET | `me/notifications` | U | `meta.unread` |
| POST | `me/notifications/{id}/read`, `me/notifications/read-all` | U | |

### Katalog

| Method | Path | Auth | Keterangan / body |
|---|---|---|---|
| GET | `filters` | P | Kategori, tingkat, tag |
| GET | `projects` | P | `q`, `category`, `difficulty`, `tags[]`, `good_first_issue`, `per_page` |
| GET | `projects/{slug}` | P | Metadata, tautan, panduan, chat, maintainer, office hours |
| GET | `projects/{slug}/issues` | P | `good_first_issue` |
| GET | `issues/{id}` | P | |
| POST, DELETE | `issues/{id}/claim` | O | Maks. 2 aktif, 7 hari |
| GET | `me/claims`, `me/follows` | U | |
| GET | `me/recommended-issues` | O | Bidang pengguna, level paling tinggi satu tingkat di atasnya, belum diklaim |
| PUT, DELETE | `projects/{slug}/follow` | O | |
| GET, PUT | `projects/{slug}/checklist` | O | `completed_steps[]` (indeks) |
| POST | `project-proposals` | O | `name`, `category`, `description` |
| POST | `projects` | O | `title`, `summary`, `category`, `difficulty`, `tech_stack[]`. Membuat repo publik `{github_login}/{slug-title}` di akun GitHub user (README berisi ringkasan), project nonaktif sampai admin mengaktifkan, pembuat jadi maintainer. 409 `github_reauth_required` bila user belum memberi izin `public_repo`; 422 bila nama repo sudah ada. Respons: `repo_exists`, `repo_url`, `app_installed`, `install_url`, `readme_written` |
| POST | `projects/{slug}/check-repo` | O | Maintainer/admin. Cek repo ada di GitHub dan GitHub App terpasang; menyimpan `github_installation_id`. Respons: `repo_exists`, `repo_url`, `app_installed`, `install_url` |

### Portofolio dan metrics

| Method | Path | Auth | Keterangan / body |
|---|---|---|---|
| GET | `users/{login}/portfolio` | P | Kontribusi terverifikasi (dengan `project_slug`), badge, testimoni (dengan `id` dan `project_slug`), CV; `user.id` dipakai untuk melaporkan profil |
| GET | `users/{login}/activity` | P | Heatmap |
| GET | `metrics`, `projects/{slug}/metrics` | P | Contributor, merged/open PR, open issue, heatmap |
| GET | `me/pull-requests` | U | Terbaru lebih dulu, tanpa filter |
| PATCH | `me/pull-requests/{id}` | U | `hidden` |
| POST | `users/{login}/testimonials` | M | `project` (slug), `body` (≥20), `is_recommendation` |
| PATCH | `me/testimonials/{id}` | U | `hidden` |

### Komunitas

| Method | Path | Auth | Keterangan / body |
|---|---|---|---|
| GET | `projects/{slug}/threads`, `threads/{id}` | P | Balasan berbentuk pohon |
| POST | `projects/{slug}/threads` | O | `title`, `body` |
| POST | `threads/{id}/replies` | O | `body`, `parent_id` |
| PATCH | `threads/{id}` | M, A | `is_locked` |
| DELETE | `threads/{id}`, `replies/{id}` | Penulis, M, A | Disembunyikan |
| GET | `projects/{slug}/board` | T | Dikelompokkan per status |
| POST | `projects/{slug}/tasks` | T | `title`, `description`, `status`, `assignee` (login) |
| PATCH, DELETE | `tasks/{id}` | T | |

### Belajar dan moderasi

| Method | Path | Auth | Keterangan / body |
|---|---|---|---|
| GET | `learning/modules`, `learning/modules/{slug}`, `templates` | P | |
| GET | `me/learning` | U | Slug yang selesai |
| PUT | `me/learning/{slug}` | O | Tandai selesai |
| POST | `reports` | O | `target_type` (thread, reply, testimonial, project, user), `target_id`, `reason`, `details` |

### Maintainer dan admin

| Method | Path | Auth | Keterangan / body |
|---|---|---|---|
| GET | `maintainer/pull-requests` | M | `state`; terlama lebih dulu |
| POST | `maintainer/pull-requests/{id}/verification` | M | `decision`: valid, invalid, reset |
| PATCH | `maintainer/projects/{slug}` | M, A | Metadata, `tech_stack[]`, chat, `contribution_steps[]`, `mentoring_hours`, `office_hours` |
| PUT | `maintainer/projects/{slug}/members` | M, A | `logins[]` |
| POST | `maintainer/projects/{slug}/sync` | M, A | Sinkron dari GitHub |
| GET, POST | `admin/projects` | A | `full_name`, `title`, `summary`, `category`, `difficulty`, `estimated_effort_hours`, `tech_stack[]`; daftar (`GET`) memuat `maintainers` |
| GET | `admin/dashboard` | A | Dashboard: jumlah user (total, baru, aktif 30 hari), project berjalan, keaktifan (PR, issue, klaim, forum, heatmap 90 hari), antrean moderasi, daftar project berjalan |
| GET | `admin/users` | A | Daftar user terpaginasikan; tidak mengembalikan email |
| PATCH | `admin/projects/{slug}` | A | `title`, `category`, `is_active` |
| PUT | `admin/projects/{slug}/maintainers` | A | `logins[]` |
| GET, PATCH | `admin/project-proposals[/{id}]` | A | `status`, `note` |
| GET, PATCH | `admin/reports[/{id}]` | A | `action`: dismiss, hide, suspend; daftar memuat `reporter.github_login` |
| PATCH | `admin/users/{id}` | A | `suspended` |
| POST, PATCH | `admin/learning/modules[/{slug}]` | A | `slug`, `title`, `summary`, `body`, `video_url`, `example_pr_url`, `position`, `is_published` |

### Sistem

| Method | Path | Keterangan |
|---|---|---|
| POST | `webhooks/github` | HMAC; lihat §4 |
| GET | `health` | [04 §2.2](04-MONITORING-AND-COST-BUDGET.md#22-kontrak-health-endpoint) |

Kategori: `web`, `mobile`, `uiux`, `data-ai`, `devops`, `tools`. Tingkat: `beginner`, `intermediate`, `advanced`.

## 3. Autentikasi

```mermaid
sequenceDiagram
    participant W as contribo.id
    participant A as api.contribo.id
    participant G as GitHub

    W->>A: navigasi ke /auth/github/redirect?frontend_url=origin-lokal (development)
    A->>G: redirect OAuth (state disimpan di sesi)
    G->>A: /auth/github/callback?code&state
    A->>A: buat atau perbarui user, tautkan PR lama, regenerasi sesi
    A->>W: redirect ke callback frontend yang di-allowlist
    W->>A: GET /api/v1/me (credentials include)
    A->>W: data user
```

- Login admin: ambil cookie CSRF, kirim `POST /api/v1/admin/login` dengan `email` dan `password`, lalu panggil `GET /api/v1/me`. Hanya akun admin aktif yang sudah diberi password dapat masuk; login GitHub untuk akun ber-role admin ditolak.
- Password admin diatur melalui `php artisan contribo:set-admin-password <login>`. Password dimasukkan melalui prompt tersembunyi, minimal 12 karakter, disimpan sebagai hash Laravel, dan sesi lama dicabut. Tidak ada endpoint pendaftaran/reset password publik.
- Login GitHub ditolak untuk akun ber-role admin: redirect dengan `reason=admin_password_required`.
- Login GitHub dari development mengirim `frontend_url` berisi origin frontend lokal. Backend hanya memakai nilai yang cocok persis dengan `FRONTEND_URL` atau `FRONTEND_REDIRECT_URLS`; nilai lain fallback ke `FRONTEND_URL`, sehingga parameter tidak menjadi open redirect.
- Gagal login GitHub mengembalikan browser ke callback frontend yang dipilih dengan `status=error&reason=denied|no_email|suspended|failed`.
- Sebelum `POST`/`PATCH`/`PUT`/`DELETE`, frontend production mengambil cookie melalui `GET /sanctum/csrf-cookie` dan mengirim `X-XSRF-TOKEN`. Frontend localhost mengambil token lewat `GET /api/v1/csrf-token` dan mengirim `X-CSRF-TOKEN`; token hanya disimpan di memori frontend.

```ts
// src/lib/api.ts (contribo-web)
const DEFAULT_API_URL = 'https://api.contribo.id';
const configuredApiUrl = import.meta.env.DEV
  ? DEFAULT_API_URL
  : (import.meta.env.VITE_API_URL ?? DEFAULT_API_URL);

export const api = axios.create({
  baseURL: configuredApiUrl,
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json' },
});
```

## 4. Webhook

Event yang diproses: `pull_request`, `pull_request_review`, `issues`, `issue_comment`, `repository`.

| Respons | Kondisi |
|---|---|
| `202` | Diterima (diproses lewat queue) |
| `200` | Duplikat |
| `400` | Header kurang atau JSON rusak |
| `401` | Signature salah |
| `413` | Payload >1 MB |
| `503` | `GITHUB_WEBHOOK_SECRET` belum diisi |

Teks body issue, PR, dan komentar tidak disimpan; hanya mention dan nomor issue yang direferensikan.

## 5. Aturan Bisnis

| Hal | Aturan |
|---|---|
| Verifikasi | `verified` bila merged dan disahkan maintainer yang bukan penulis, lewat label `contribo:valid` atau endpoint verifikasi. `contribo:invalid` menang |
| Status review | Review `approved`/`changes_requested` terbaru menang; `dismissed` menjadi `none` |
| Klaim | `submitted` saat pengklaim membuka PR `Closes #n`; `expired` setelah 7 hari; `released` saat issue ditutup |
| Badge | Kontribusi Pertama (1), Kontributor Aktif (5), Lintas Bidang (2 kategori), Direkomendasikan Mentor |
| Tautan CONTRIBUTING | `links.contributing` bernilai `null` bila repo tidak punya file panduan; diisi saat sinkronisasi, atau manual oleh maintainer |
| Bidang issue | Label `area:*` mengalahkan kategori project; dikirim sebagai `area` |
| Project nonaktif | Tidak bisa memverifikasi PR baru; yang sudah terverifikasi tetap ada |
| Penanda kualitas | `quality_flags` dari daftar file, dibaca sekali setelah merge |
| Email | Pengingat klaim 2 hari sebelum berakhir, ringkasan maintainer harian; maks. 40/jam, berhenti di 180/hari |
| Role | Hanya `user` dan `admin`; hak maintainer diberikan per project melalui relasi `project_maintainers`, bukan role global |
| Project baru | User onboarded hanya dapat mendaftarkan repo GitHub miliknya yang publik dan aktif; project langsung tampil dan pengirim menjadi maintainer. Sinkronisasi issue/PR dimulai setelah pemilik memasang GitHub App |
| Admin pertama | `php artisan contribo:make-admin <login>`, lalu `php artisan contribo:set-admin-password <login>` |

## 6. Belum Dibuat

| Item | Keterangan |
|---|---|
| CODEOWNERS | Perlu persetujuan |
| Deploy ke cPanel | `ci.yml`, `deploy.yml`, dan `deploy:finalize` sudah ada; deploy aktif setelah secret FTP dan variabel `DEPLOY_ENABLED` diisi |
| Sentry | Menambah dependency; perlu persetujuan |
| Mode hemat disk otomatis | `ops:check-quotas` hanya memberi alert dan memangkas log |
| Golden dataset final | `tests/Fixtures/pr-quality/` masih draf; perlu dilabeli dua reviewer |
| Load test, backup, monitor uptime, pengaturan organisasi GitHub, GitHub App | Dikerjakan di luar repositori ini |

## 7. Perintah Terjadwal

| Perintah | Jadwal |
|---|---|
| `github:sync`, `claims:expire`, `mail:claim-reminders`, `ops:check-quotas` | Per jam |
| `mail:maintainer-digest` | Per jam antara 01.00–12.00 UTC, satu kali per maintainer per hari |
| `github:redeliver-failed` | Tiap 15 menit; dilewati bila GitHub App belum diisi |
| `contribo:prune`, `metrics:snapshot` | Harian |
