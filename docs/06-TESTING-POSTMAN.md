# 06 — Testing API dengan Postman

Panduan mencoba API contribo di komputer sendiri. Aturan tiap endpoint ada di [05 API Contract](05-API-CONTRACT.md).

## Isi folder `docs/postman/`

| File | Isinya |
|---|---|
| `contribo.postman_collection.json` | Semua request, dikelompokkan per fitur dan diberi penjelasan |
| `lokal.postman_environment.json` | Alamat dan variabel untuk komputer sendiri |
| `production.postman_environment.json` | Alamat server asli. Jangan dipakai untuk coba-coba |

**Collection** adalah daftar request. **Environment** adalah kumpulan nilai (misalnya `{{base_url}}`) yang bisa ditukar tanpa mengubah request.

## 1. Nyalakan aplikasi

```powershell
docker start database-mysql
```

```powershell
docker compose up -d
```

Opsional, mengisi materi belajar (menambah data ke database development):

```powershell
docker compose exec app php artisan db:seed
```

## 2. Import ke Postman

1. Pakai **Postman desktop**, bukan versi web.
2. Klik **Import**, pilih ketiga file di `docs/postman/` sekaligus. Lewati langkah ini bila **contribo API** sudah ada di workspace-mu, supaya tidak dobel.
3. Di pojok kanan atas, pilih environment **contribo - lokal**.

Header `Accept`, `Origin`, dan token CSRF diisi otomatis oleh script collection. Tidak ada yang perlu ditempel.

## 3. Login

Login GitHub user tidak bisa dilakukan dari Postman, jadi sesinya disalin dari browser. Login admin bisa memakai request **08 - Admin → Login admin** setelah admin diberi password melalui prompt Artisan.

1. Di Chrome atau Edge, buka <http://localhost:8000/auth/github/redirect> lalu login. Halaman `localhost:5173` yang gagal dimuat itu normal (frontend belum jalan).
2. Buka <http://localhost:8000/up>, tekan `F12` → **Application** → **Cookies** → `http://localhost:8000`.
3. Di Postman, klik **Cookies** (di bawah tombol Send), tambah domain `localhost`, lalu buat dua cookie dengan nilai dari browser:

```text
contribo-session=NILAI_DARI_BROWSER; Path=/;
```

```text
XSRF-TOKEN=NILAI_DARI_BROWSER; Path=/;
```

Cookie sesi **setara password**. Jangan dibagikan atau di-screenshot. Bila mulai muncul `401`, ulangi langkah ini.

Untuk login admin melalui Postman, jalankan `GET /sanctum/csrf-cookie`, isi `admin_email` dan `admin_password` di environment lokal, lalu kirim request **08 - Admin → Login admin**. Jangan menyimpan password langsung di collection.

## 4. Coba pertama kali

Buka folder **00 - Mulai di sini** dan jalankan dari atas:

1. Cek aplikasi hidup → `200`.
2. Siapa saya → data akunmu.
3. Onboarding → mengisi persetujuan, bidang, dan level.

Setiap request punya tes status. Lihat tab **Test Results**: hijau berarti sesuai harapan.

## 5. Memakai folder lain

Folder diberi nomor sesuai urutan belajar. Penjelasannya muncul saat folder atau request diklik.

Request daftar atau pembuatan menyimpan ID ke environment (misalnya `issue_id`), lalu dipakai request berikutnya. Jadi **jalankan dari atas ke bawah**. Bila hasilnya `404`, variabelnya masih kosong: jalankan dulu request daftarnya. Bila daftarnya kosong, datanya memang belum ada.

Yang perlu disiapkan lebih dulu:

| Bagian | Syarat |
|---|---|
| Admin | `docker compose exec app php artisan contribo:make-admin <username>`, lalu `docker compose exec app php artisan contribo:set-admin-password <username>` |
| Maintainer dan Kanban | Jadikan dirimu maintainer lewat **08 - Admin → Tetapkan maintainer** |
| Verifikasi PR | Ada PR yang sudah merged di project |
| Testimoni | Isi `other_username` di environment; perlu pengguna kedua |
| Query filter | Tidak aktif dari awal. Centang atau tambahkan di tab **Params** bila perlu |

Folder **99 - Berbahaya** berisi logout dan hapus akun. Jalankan folder satu per satu, jangan seluruh collection lewat Collection Runner.

## 6. Menguji webhook

Webhook adalah kiriman otomatis dari GitHub ke aplikasi. Folder **09** menirunya, termasuk tanda tangannya.

1. Isi `GITHUB_WEBHOOK_SECRET` di `.env` dengan teks acak buatanmu. Tanpa itu jawabannya `503`.
2. Isi `webhook_secret` di environment dengan teks yang sama, di kolom **Current value** saja.
3. Jalankan request pertama (`202`). Issue **tiruan** nomor 99 muncul setelah diproses queue.
4. Jalankan request kedua untuk menghapusnya.

## 7. Error yang sering muncul

| Respons | Penyebab |
|---|---|
| `getaddrinfo ENOTFOUND {{base_url}}` | Environment belum dipilih; pilih **contribo - lokal** di kanan atas |
| `401 unauthenticated` | Cookie login belum disalin (bagian 3) atau sudah kedaluwarsa |
| `405 Method Not Allowed` | Method di tab terganti, misalnya `GET` jadi `POST`; kembalikan |
| `419 csrf_mismatch` | Cookie `XSRF-TOKEN` belum ada atau sudah basi; salin ulang |
| `403 consent_required` | Belum menjalankan Onboarding |
| `403` lainnya | Akunmu bukan admin atau maintainer |
| `404` | Variabel ID masih kosong |
| `409` | Aksi sudah dilakukan, misalnya issue sudah diklaim |
| `422 validation_failed` | Isi body belum sesuai; lihat `errors` |
| `429 rate_limited` | Tunggu sesuai header `Retry-After` |

## 8. Merawat collection

Saat endpoint berubah atau bertambah:

1. Ubah di Postman. Taruh di folder fiturnya, beri nama dan penjelasan singkat berbahasa Indonesia.
2. Klik kanan collection → **Export** (v2.1), timpa `docs/postman/contribo.postman_collection.json`.
3. Perbarui juga [openapi.yaml](openapi.yaml) dan [05 API Contract](05-API-CONTRACT.md).
4. Commit ketiganya bersama perubahan kodenya.

Jangan pernah menyimpan cookie, token, atau secret di file yang di-commit. Isi secret hanya di **Current value**, dan periksa `git diff` sebelum commit.

## Alternatif: Swagger UI

Buka <http://localhost:8000/docs> (pakai `localhost`, bukan `127.0.0.1`).

- Endpoint publik bisa langsung dicoba dengan **Execute**.
- Untuk yang butuh login, klik **masuk dengan GitHub** di atas halaman, lalu buka lagi `/docs`. Cookie terkirim otomatis.
- Webhook perlu tanda tangan, jadi ujinya lewat Postman.

Di production halaman yang sama ada di <https://api.contribo.id/docs> dan terbuka untuk publik; **Execute** di sana mengubah data asli.
