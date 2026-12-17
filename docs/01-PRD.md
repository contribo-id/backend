# 01 — Product Requirements Document: contribo.id MVP v1.0

| Atribut | Nilai |
|---|---|
| Status | Draft untuk direview tim |
| Tanggal | 2026-12-07 |
| Dokumen terkait | [02 Arsitektur](02-DATA-AND-ARCHITECTURE.md) · [03 Eval & Guardrails](03-EVAL-SUITE-AND-GUARDRAILS.md) · [04 Monitoring & Biaya](04-MONITORING-AND-COST-BUDGET.md) · [05 API Contract](05-API-CONTRACT.md) |

## 1. Ringkasan

contribo.id adalah platform tempat mahasiswa Indonesia mengerjakan issue nyata di repositori open-source yang terdaftar di katalog, lalu mendapatkan **portofolio terverifikasi**: bukti publik bahwa sebuah pull request (PR) benar-benar di-merge dan dinyatakan bermakna oleh maintainer.

Lima bidang: **Web**, **Mobile**, **UI/UX Design**, **Data Science & AI**, **DevOps & Cloud**.

## 2. Problem Statement

> Pernyataan di bawah adalah **hipotesis produk**, belum didukung riset pengguna. Validasi dengan minimal 15 wawancara mahasiswa dan 5 maintainer sebelum rilis publik.

### 2.1 Mahasiswa IT

| # | Gejala | Akar masalah | Dampak | Jawaban produk |
|---|---|---|---|---|
| M1 | Portofolio berisi clone tutorial dan tugas kuliah | Tidak ada akses ke codebase bersama yang punya pengguna, review, dan standar | Rekruter sulit membedakan kandidat | Issue nyata dengan code review |
| M2 | Ingin kontribusi open-source tetapi tidak tahu mulai dari mana | Repo besar berbahasa Inggris, issue tidak diberi tingkat kesulitan, takut ditolak | Berhenti sebelum PR pertama | Katalog issue per bidang dan level, panduan Bahasa Indonesia |
| M3 | Kontribusi sulit dibuktikan | Grafik hijau GitHub tidak menunjukkan kualitas, peran, atau apakah PR diterima | Pengalaman tidak diakui | Halaman profil publik berisi PR terverifikasi dengan tautan ke GitHub |

### 2.2 Maintainer proyek komunitas

| # | Gejala | Akar masalah | Jawaban produk |
|---|---|---|---|
| P1 | Banyak yang klaim issue lalu hilang | Klaim tanpa batas waktu | Klaim kedaluwarsa otomatis |
| P2 | PR spam (typo, spasi) demi portofolio | Merge atau jumlah PR dianggap prestasi | Hanya PR berlabel valid yang dihitung |
| P3 | Antrean review menumpuk | Tidak ada visibilitas umur PR | Daftar PR menunggu review dan pengingat SLA |
| P4 | Onboarding berulang | Tidak ada template kontribusi | Template `CONTRIBUTING.md`, issue, dan PR di repo `.github` organisasi |

## 3. Target Pengguna

| Persona | Profil | Kebutuhan utama | Ukuran sukses pribadi |
|---|---|---|---|
| **Kontributor Pemula** | Semester 1–4, paham dasar Git, belum pernah PR ke repo orang lain | Tugas kecil yang aman dan jelas | PR pertama di-merge dalam 14 hari |
| **Pencari Magang/Kerja** | Semester 5+ atau fresh graduate | Bukti kemampuan yang bisa diverifikasi | ≥3 PR terverifikasi dan tautan profil di CV |
| **Project Maintainer** | Senior mahasiswa, alumni, atau praktisi | Kontribusi berkualitas dengan beban review wajar | Review pertama ≤72 jam |

Rekruter adalah **pembaca** halaman profil publik, tanpa akun di MVP.

## 4. Core Use Cases End-to-End

### 4.1 Kontributor Pemula

1. Membuka `contribo.id`, memilih **Masuk dengan GitHub**.
2. Menyetujui kebijakan privasi, memilih 1–2 bidang minat dan level.
3. Melihat daftar issue berlabel `good first issue` sesuai bidang.
4. Menekan **Ambil Issue**. Sistem mencatat klaim (maks. 2 klaim aktif, berlaku 7 hari).
5. Fork repo, mengerjakan, membuka PR dengan `Closes #<nomor>`.
6. Webhook memperbarui status di dashboard (status PR `open` → `merged`, beserta status review seperti `changes_requested`).
7. Maintainer memberi label `contribo:valid`. PR muncul di profil sebagai **terverifikasi**.

Alternatif: tidak ada PR dalam 7 hari → pengingat di hari ke-5, klaim dilepas di hari ke-7.

### 4.2 Pencari Magang/Kerja

1. Login, memfilter issue `intermediate`/`advanced`.
2. Menyelesaikan beberapa PR pada satu atau lebih bidang.
3. Membuka `contribo.id/u/<username>`: daftar PR terverifikasi, repo, bidang, level, tanggal merge, nama maintainer pemverifikasi.
4. Membagikan URL ke rekruter. Rekruter mengklik tautan PR asli di GitHub untuk verifikasi independen.
5. Kontributor dapat menyembunyikan item atau seluruh profil.

### 4.3 Project Maintainer

1. Mengajukan proyek (nama repo, bidang, deskripsi). Admin menyetujui dan membuat repo di org.
2. Menulis issue dengan label bidang dan level.
3. Dashboard maintainer menampilkan PR terbuka, diurutkan dari yang paling lama menunggu.
4. Mereview di GitHub (bukan di contribo.id).
5. Merge, lalu memberi label `contribo:valid` atau `contribo:invalid`.

### 4.4 Konvensi label GitHub

| Label | Pemberi | Arti |
|---|---|---|
| `area:web`, `area:mobile`, `area:uiux`, `area:data-ai`, `area:devops` | Maintainer | Bidang |
| `level:beginner`, `level:intermediate`, `level:advanced` | Maintainer | Tingkat kesulitan |
| `good first issue` | Maintainer | Muncul di onboarding |
| `contribo:valid` | Maintainer | PR layak masuk portofolio |
| `contribo:invalid` | Maintainer | PR tidak dihitung (spam atau tidak bermakna) |

## 5. Ruang Lingkup MVP v1.0

### In-Scope

| ID | Fitur | Kriteria penerimaan |
|---|---|---|
| F1 | Login user dengan GitHub dan login admin dengan username/password (Sanctum cookie) | User memakai OAuth GitHub; admin memakai autentikasi sesi Laravel dan password yang di-hash |
| F2 | Onboarding bidang & level | Bisa diubah kapan saja |
| F3 | Katalog proyek & issue | Filter bidang, level, status; paginasi; p95 <300 ms |
| F4 | Klaim issue | Maks. 2 aktif per pengguna; kedaluwarsa 7 hari |
| F5 | Sinkronisasi status PR via webhook | Status tampil ≤2 menit setelah event |
| F6 | Verifikasi PR oleh maintainer | Aturan di [dokumen 03](03-EVAL-SUITE-AND-GUARDRAILS.md#2-portfolio--matching-quality-evals) |
| F7 | Profil portofolio publik | Bisa diakses tanpa login; opt-out tersedia |
| F8 | Dashboard maintainer | Daftar PR menunggu review dengan umur |
| F9 | Panel admin minimal | Pantau jumlah dan status pengguna, kelola proyek dan maintainer, suspend pengguna; role global hanya user/admin dan hak maintainer berlaku per project |
| F19 | Pendaftaran project open-source oleh user | User onboarded mendaftarkan repo GitHub publik miliknya; project langsung tampil dan pengirim menjadi maintainer. Sinkronisasi issue/PR aktif setelah GitHub App dipasang pada repo |
| F10 | Notifikasi email terbatas | Hanya pengingat klaim dan digest maintainer, dengan batas harian |
| F12 | Metadata & pencarian project | Kategori, tingkat kesulitan, tech stack, estimasi jam, good first issue |
| F13 | Panduan, kanal chat, dan info mentor per project | Checklist per pengguna; Discord/Slack/Matrix; jam mentoring dan office hours |
| F14 | Follow dan notifikasi dalam aplikasi | Good first issue baru, mention, review PR |
| F15 | Forum diskusi berutas | Per project, bisa dikunci dan dimoderasi |
| F16 | Kanban tim | todo, doing, review, done |
| F17 | Moderasi, template issue/PR, modul belajar | Laporan diproses admin |
| F18 | Badge, testimoni, rekomendasi mentor | Hanya berdasar PR terverifikasi |
| F11 | Hapus akun & ekspor data | Permintaan diproses ≤7 hari (selaras UU PDP No. 27/2022; tinjau dengan pihak yang paham hukum) |

### Out-of-Scope v1.0

| Fitur | Alasan ditunda |
|---|---|
| Chat real-time internal | Pakai Discord, Slack, atau Matrix |
| Leaderboard dan poin | Mendorong spam (badge sederhana tetap ada) |
| Rekomendasi atau review berbasis AI | Biaya per request; matching MVP berbasis filter |
| Akun rekruter dan lowongan | Menunggu bukti nilai portofolio |
| Pembayaran, bounty, sertifikat berbayar | Kompleksitas legal; juga melanggar syarat tier non-komersial |
| Aplikasi mobile native | SPA responsif sudah cukup |
| Update real-time (WebSocket) | Tidak realistis di shared hosting |

## 6. Success Criteria & North Star

### 6.1 North Star Metric

**Verified Contributors 30D (VC30):** jumlah pengguna unik dengan ≥1 PR terverifikasi dalam 30 hari terakhir.

Metrik ini hanya naik bila mahasiswa berkontribusi, maintainer mereview, dan hasilnya lolos kualitas.

### 6.2 KPI 30 / 60 / 90 hari

> Target awal berbasis asumsi, tanpa baseline. Revisi di hari ke-30 memakai data nyata.

| Metrik | Definisi | H+30 | H+60 | H+90 |
|---|---|---|---|---|
| Pengguna terdaftar | Akun yang selesai onboarding | 100 | 250 | 500 |
| **VC30** | Lihat 6.1 | 10 | 35 | 75 |
| Claim Rate | % daftar yang klaim issue ≤7 hari | ≥35% | ≥40% | ≥45% |
| **Activation Rate** | % kohort daftar dengan PR pertama di-merge ≤30 hari | ≥10% | ≥15% | ≥20% |
| Time to First Merged PR | Median hari dari daftar ke merge pertama | ≤21 | ≤16 | ≤14 |
| Repo aktif per bidang | Repo dengan ≥1 PR di-merge dalam 30 hari | ≥1 | ≥2 | ≥3 |
| Total repo aktif | Jumlah seluruh bidang | ≥5 | ≥10 | ≥15 |
| Issue terbuka siap klaim | Per bidang | ≥8 | ≥10 | ≥15 |
| Waktu review pertama | Median jam dari PR dibuka ke review pertama | ≤96 | ≤72 | ≤48 |
| Retensi kontributor | % penulis PR merge pertama yang membuka PR lagi ≤30 hari | — | ≥25% | ≥35% |
| Claim completion | % klaim yang berujung PR | ≥35% | ≥45% | ≥55% |
| Rasio spam | % PR merge berlabel `contribo:invalid` | ≤15% | ≤10% | ≤8% |

### 6.3 Guardrail metrics (tidak boleh memburuk demi pertumbuhan)

| Metrik | Batas |
|---|---|
| p95 latensi API | <300 ms |
| Uptime API bulanan | ≥99,0% |
| PR terverifikasi yang kemudian dicabut | <2% |
| Biaya tambahan | Rp0/bulan |

### 6.4 Cara ukur

Semua metrik funnel dihitung dari tabel `users`, `issue_claims`, dan `pull_requests` lewat command `php artisan metrics:snapshot` harian yang menulis ke `metric_snapshots`. Tidak perlu analytics berbayar.

```sql
-- Activation Rate untuk kohort yang sudah genap 30 hari
SELECT ROUND(100 * COUNT(DISTINCT p.author_user_id) / NULLIF(COUNT(DISTINCT u.id), 0), 1) AS activation_pct
FROM users u
LEFT JOIN pull_requests p
  ON p.author_user_id = u.id
 AND p.merged_at <= u.created_at + INTERVAL 30 DAY
WHERE u.created_at BETWEEN NOW() - INTERVAL 60 DAY AND NOW() - INTERVAL 30 DAY;
```

## 7. Kebutuhan Non-Fungsional

| Kategori | Kebutuhan |
|---|---|
| Performa | p95 API <300 ms; LCP SPA <2,5 detik di 4G |
| Keamanan | Lihat [dokumen 03](03-EVAL-SUITE-AND-GUARDRAILS.md) |
| Privasi | Data minimum: ID GitHub, username, nama, avatar, email |
| Aksesibilitas | WCAG 2.1 AA untuk alur utama |
| Bahasa | UI Bahasa Indonesia |
| Pemulihan | RPO 24 jam, RTO 8 jam kerja |

## 8. Rencana Rilis

| Fase | Durasi | Isi | Exit criteria |
|---|---|---|---|
| 0. Fondasi | 2 minggu | Repo, CI/CD, login, health check | Deploy otomatis berhasil |
| 1. Inti | 4 minggu | Katalog, klaim, webhook, verifikasi | Seluruh eval dokumen 03 lulus |
| 2. Closed beta | 3 minggu | 20–30 mahasiswa, 5 repo (satu per bidang) | ≥10 PR terverifikasi, nol insiden keamanan |
| 3. Publik | — | Rilis terbuka | Mulai hitung H+0 |

## 9. Risiko Produk

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Maintainer kurang | Review lambat, retensi turun | Minimal 2 maintainer per repo; batasi jumlah klaim terbuka per repo |
| Issue habis | Funnel berhenti | Alert bila issue siap klaim <8 per bidang |
| Spam portofolio | Kredibilitas hilang | Label manual wajib |
| Bidang UI/UX dan Data kurang cocok dengan alur PR | Bidang kosong | Terima artefak desain (tautan Figma, ekspor aset) dan notebook lewat PR dengan template khusus |

## 10. Keputusan Terbuka

| # | Pertanyaan | Rekomendasi |
|---|---|---|
| 1 | Frontend di Cloudflare Pages atau Vercel? | Cloudflare Pages (perlu memindahkan nameserver, lihat [02 §7](02-DATA-AND-ARCHITECTURE.md#7-dns--hosting-frontend)) |
| 2 | Siapa admin penyetuju proyek? | Minimal 2 orang |
| 3 | Lisensi default repo? | MIT untuk kode, CC BY 4.0 untuk aset desain |
