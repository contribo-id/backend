# contribo-api

Backend REST API untuk [contribo.id](https://contribo.id). Laravel 13, PHP 8.3, MySQL.

Rancangan produk dan teknis ada di [docs/](docs/). Aturan untuk AI agent ada di [AGENTS.md](AGENTS.md).

Yang dibutuhkan di komputer hanya Docker Desktop; PHP dan Composer berjalan di dalam container.

## Development

### Database

Development memakai MySQL bersama (`database-mysql`, jaringan `database-network`), bukan container milik proyek ini. Nyalakan lebih dulu:

```powershell
docker start database-mysql
```

Di komputer baru, buat database `contribo` beserta user yang hanya berhak atas database itu, lalu samakan `DB_*` di `.env`.

Pertama kali:

```powershell
Copy-Item .env.example .env
```

```powershell
docker compose up -d --build
```

```powershell
docker compose exec app php artisan key:generate
```

```powershell
docker compose exec app php artisan migrate
```

Aplikasi ada di <http://localhost:8000>, cek kesehatan di <http://localhost:8000/up>. MySQL diakses dari komputer lewat port `3306` milik stack bersama.

| Service | Fungsi |
|---|---|
| `app` | Apache + PHP, kode di-mount langsung dari folder ini |
| `scheduler` | `schedule:work`, pengganti cron cPanel |
| `queue` | Memproses job |

Perintah sehari-hari:

```powershell
docker compose exec app php artisan test
```

```powershell
docker compose logs -f app
```

```powershell
docker compose down
```

Catatan:

- Sebelum `migrate` dijalankan, hanya `/up` yang berhasil; halaman lain error karena tabel belum ada.
- `vendor/` disimpan di volume Docker agar cepat di Windows, sehingga tidak terlihat di folder ini. Tambah package lewat `docker compose exec app composer require ...`.
- Test memakai SQLite in-memory (`phpunit.xml`) dan tidak menyentuh database development. Jangan menimpa `DB_CONNECTION` saat menjalankan test: database yang dituju akan dikosongkan.
- Email di development hanya ditulis ke log (`MAIL_MAILER=log`).

## Mengisi aplikasi pertama kali

1. Buat **OAuth App** di GitHub (Settings › Developer settings), callback `http://localhost:8000/auth/github/callback`.
2. Salin blok `# --- contribo ---` dari `.env.example` ke `.env`, lalu isi `GITHUB_CLIENT_ID` dan `GITHUB_CLIENT_SECRET`.
3. Isi materi belajar:

```powershell
docker compose exec app php artisan db:seed
```

4. Login lewat <http://localhost:8000/auth/github/redirect>, lalu jadikan akunmu admin (ganti `username`):

```powershell
docker compose exec app php artisan contribo:make-admin username
docker compose exec app php artisan contribo:set-admin-password username
```

Password dimasukkan lewat prompt tersembunyi; admin login di `/admin/login` memakai username GitHub dan password. Akun user biasa tetap masuk dengan GitHub OAuth.

5. Daftarkan project lewat `POST /api/v1/admin/projects`, tetapkan maintainer, lalu aktifkan ([docs/05](docs/05-API-CONTRACT.md)).
6. Ambil issue dan PR dari GitHub:

```powershell
docker compose exec app php artisan github:sync nama-slug
```

Tanpa `GITHUB_API_TOKEN`, GitHub membatasi 60 request per jam. Webhook membutuhkan API yang punya alamat publik dan `GITHUB_WEBHOOK_SECRET`.

Swagger UI: <http://localhost:8000/docs> (production: <https://api.contribo.id/docs>). Untuk menguji dengan Postman, lihat [docs/06-TESTING-POSTMAN.md](docs/06-TESTING-POSTMAN.md).

## Production (container)

> Hosting AnymHost yang dipakai sekarang **tidak menjalankan Docker**. Setup ini untuk VPS nanti, atau untuk menguji build production di lokal. Deploy ke cPanel dijelaskan di [docs/02](docs/02-DATA-AND-ARCHITECTURE.md).

Salin contoh environment, lalu isi `APP_KEY` dan `DB_PASSWORD`:

```powershell
Copy-Item .env.production.example .env.production
```

```powershell
docker compose --env-file .env.production -f compose.prod.yaml up -d --build
```

Migration tidak dijalankan otomatis. Jalankan saat rilis:

```powershell
docker compose --env-file .env.production -f compose.prod.yaml exec app php artisan migrate --force
```

Aplikasi mendengarkan di `127.0.0.1:8080`. Untuk akses publik, pasang reverse proxy dengan TLS di depannya dan atur trusted proxies di Laravel.

## Perbedaan keduanya

| | Development | Production |
|---|---|---|
| File compose | `compose.yaml` | `compose.prod.yaml` |
| Dockerfile | `docker/dev/` | `docker/prod/` |
| Kode | Di-mount dari host | Tertanam di image |
| Dependency | Termasuk alat dev | `--no-dev` |
| Debug | Aktif | Mati |
| User proses web | Apache default | `www-data` (non-root) |
| OPcache | Cek perubahan file | Tidak mengecek timestamp |
