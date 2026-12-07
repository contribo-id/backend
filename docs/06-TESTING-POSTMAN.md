# 06 — Testing API dengan Postman

Spesifikasi OpenAPI (Swagger) ada di [openapi.yaml](openapi.yaml). Aturan tiap endpoint dijelaskan di [05 API Contract](05-API-CONTRACT.md).

## Swagger UI

Buka <http://localhost:8000/docs> (container `app` harus menyala; pakai `localhost`, bukan `127.0.0.1`).

- Endpoint publik bisa langsung dicoba dengan **Execute**.
- Untuk yang butuh login, klik **masuk dengan GitHub** di atas halaman, lalu buka lagi `/docs`. Cookie sesi dan CSRF terkirim otomatis, tanpa disalin.
- Endpoint webhook perlu tanda tangan HMAC, jadi ujinya lewat Postman (bagian 6).

Halaman ini hanya ada saat `APP_ENV=local`. Postman juga bisa mengimpor langsung dari `http://localhost:8000/docs/openapi.yaml`.

## 1. Sebelum mulai

```powershell
docker start database-mysql
```

```powershell
docker compose up -d
```

Materi belajar (opsional, menambah data ke database development):

```powershell
docker compose exec app php artisan db:seed
```

Pakai **Postman desktop**, bukan versi web.

## 2. Import

1. Postman → **Import** → pilih `docs/openapi.yaml` → impor sebagai **Postman Collection**.
2. Di opsi import: **Parameter generation** = `Example`, **Folder organization** = `Tags`, dan matikan **Enable optional parameters** bila ada.
3. Buka collection → tab **Authorization** → `No Auth`.
4. Pastikan variabel collection `baseUrl` bernilai `http://localhost:8000`.

Parameter query yang tercentang tetapi tidak dipakai sebaiknya dihilangkan centangnya, karena nilai contoh ikut menyaring hasil.

## 3. Script collection

Collection → **Scripts** → **Pre-request**, tempel:

```js
const base = 'http://localhost:8000';

pm.request.headers.upsert({ key: 'Accept', value: 'application/json' });
// Sanctum hanya membaca sesi bila request mengaku datang dari domain yang diizinkan.
pm.request.headers.upsert({ key: 'Origin', value: base });

const token = pm.cookies.get('XSRF-TOKEN');
if (token) {
    pm.request.headers.upsert({ key: 'X-XSRF-TOKEN', value: decodeURIComponent(token) });
}

// Hanya untuk endpoint webhook.
const secret = pm.collectionVariables.get('webhook_secret');
if (secret && pm.request.url.toString().includes('/webhooks/github')) {
    const signature = CryptoJS.HmacSHA256(pm.request.body.raw, secret).toString();
    pm.request.headers.upsert({ key: 'X-Hub-Signature-256', value: 'sha256=' + signature });
}
```

## 4. Login

Login GitHub tidak bisa dilakukan dari Postman, jadi sesinya disalin dari browser.

1. Di Chrome atau Edge, buka <http://localhost:8000/auth/github/redirect> dan login. Halaman `localhost:5173` yang gagal dimuat itu normal.
2. Buka <http://localhost:8000/up>, tekan `F12` → **Application** → **Cookies** → `http://localhost:8000`.
3. Di Postman, klik **Cookies** (di bawah tombol Send), tambah domain `localhost`, lalu buat dua cookie dengan nilai dari browser:

```text
contribo-session=NILAI_DARI_BROWSER; Path=/;
```

```text
XSRF-TOKEN=NILAI_DARI_BROWSER; Path=/;
```

4. Jalankan `GET /api/v1/me`. Harus `200`.

Cookie sesi setara password. Jangan dibagikan, jangan ikut diekspor atau di-screenshot. Bila mulai muncul `401`, ulangi langkah ini.

## 5. Urutan uji

| # | Request | Hasil |
|---|---|---|
| 1 | `GET /api/v1/health` | `200`, `"status":"ok"` |
| 2 | `GET /api/v1/me` | `200`, data akun |
| 3 | `PATCH /api/v1/me` dengan `consent`, `areas`, `level` | `onboarded: true` |
| 4 | `GET /api/v1/projects`, `GET /api/v1/issues` | Project `backend` dan issuenya; catat `id` issue |
| 5 | `POST /api/v1/issues/{issue}/claim` | `201`; diulang menjadi `409` |
| 6 | `GET /api/v1/me/claims`, lalu `DELETE .../claim` | `200`, `204` |
| 7 | `PUT /api/v1/admin/projects/backend/maintainers` dengan username kamu | `204` (perlu admin) |
| 8 | `PATCH /api/v1/maintainer/projects/backend`, `POST .../tasks`, `GET .../board` | Info project dan kanban |
| 9 | `POST /api/v1/projects/backend/threads`, lalu `.../replies` | `201` |

Admin pertama dibuat lewat `docker compose exec app php artisan contribo:make-admin <username>`.

`DELETE /api/v1/me` **menghapus akun permanen**; jangan ikut dijalankan lewat Collection Runner.

## 6. Menguji webhook

1. Isi `GITHUB_WEBHOOK_SECRET` di `.env` dengan teks acak buatanmu. Tanpa itu jawabannya `503`.
2. Buat variabel collection `webhook_secret` dengan nilai yang sama.
3. Kirim `POST /api/v1/webhooks/github` dengan header `X-GitHub-Event: issues`. `repository.id` pada contoh adalah milik `contribo-id/backend`.
4. Hasilnya `202`. Issue muncul di `GET /api/v1/issues` setelah diproses queue.

Contoh itu membuat issue **tiruan** nomor 99 di database development. Hapus dengan mengirim ulang body yang sama, `"action": "deleted"`.

## 7. Error yang sering muncul

| Respons | Penyebab |
|---|---|
| `401 unauthenticated` | Cookie sesi kedaluwarsa, atau header `Origin` tidak terkirim |
| `419 csrf_mismatch` | Cookie `XSRF-TOKEN` belum ada atau sudah basi; salin ulang |
| `403 consent_required` | Belum menjalankan langkah 3 |
| `422 validation_failed` | Lihat `errors`; sering karena parameter contoh yang masih tercentang |
| `429 rate_limited` | Tunggu sesuai header `Retry-After` |
