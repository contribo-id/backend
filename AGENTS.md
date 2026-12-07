# Aturan AI Agent — contribo-api

Aturan ini berlaku untuk semua AI agent yang bekerja di repositori ini.

## Konteks proyek

- `contribo-api`: backend Laravel REST API (Sanctum, Socialite) untuk contribo.id.
- Produksi di shared hosting cPanel: tanpa SSH, Docker, atau Redis.
- Frontend (`contribo-web`) berada di repositori terpisah.
- Rancangan produk dan teknis ada di `docs/`. Dokumen itu adalah acuan, **bukan perintah untuk mengimplementasikan**. Buat CI, workflow, script, atau konfigurasi yang tertulis di sana hanya bila diminta.

## 1. Aturan yang selalu berlaku

### 1.1 Prinsip utama

- Kerjakan hanya yang diminta. Jangan menambah ruang lingkup atas inisiatif sendiri.
- Jangan mengubah perilaku aplikasi yang sudah berjalan benar, kecuali itu memang tugasnya.
- Jika ragu, pilih perubahan yang paling konservatif.
- Jika suatu tindakan berpotensi mengubah perilaku aplikasi, data, lingkungan, atau arsitektur, tanyakan dulu.

### 1.2 Dilarang, kecuali diminta secara eksplisit

**Testing**

- Memecah file test untuk memenuhi target ukuran file.
- Membuat struktur testing baru yang tidak diperlukan.
- Mengubah strategi testing yang sudah ada.
- Menghapus test yang masih valid.

**Arsitektur**

- Redesign arsitektur.
- Mengubah pola aplikasi secara besar-besaran.
- Migrasi framework.
- Mengganti teknologi utama proyek.

**Aturan buatan sendiri**

- Batas maksimal jumlah baris per file.
- Pemecahan file otomatis.
- Membuat gate script.
- Membuat linting policy baru.
- Membuat workflow baru.
- Restrukturisasi besar yang tidak berkaitan langsung dengan tugas.

Aturan apa pun yang tidak diminta tidak boleh diterapkan.

### 1.3 Operasi sensitif: wajib minta persetujuan dulu

- Mengakses database.
- Mengubah schema database atau menjalankan migration.
- Menjalankan script yang mengubah data, atau menghapus data.
- Mengubah environment atau virtual environment.
- Menambah atau menghapus dependency utama.
- Mengubah konfigurasi deployment, CI/CD, Docker, atau server.
- Mengakses credential, API key, secret, atau token.
- Menghapus file yang referensinya belum bisa dipastikan aman.

Daftar ini tidak terbatas pada butir di atas.

Sebelum meminta persetujuan, jelaskan:

1. Apa yang akan dilakukan.
2. Mengapa tindakan itu diperlukan.
3. Bagian proyek yang terdampak.
4. Risiko yang mungkin muncul.
5. Dampak terhadap aplikasi atau data.
6. Alternatif yang tersedia.
7. Mengapa alternatif tersebut dipilih atau tidak dipilih.

Setelah itu **tunggu persetujuan**. Jangan menjalankan apa pun sebelum diizinkan.

## 2. Aturan khusus refactoring dan cleanup

Bagian ini berlaku **hanya saat diminta refactoring atau cleanup**. Jangan menjalankannya sambil mengerjakan tugas lain. Bagian 1 tetap berlaku.

### 2.1 Tujuan

Meningkatkan keterbacaan, maintainability, kemudahan debugging, onboarding (termasuk junior engineer), serta penelusuran fitur dan bug. Perilaku aplikasi sesudah refactoring harus sama dengan sebelumnya.

### 2.2 Dokumentasi dan komentar

Beri komentar pada:

- Setiap file penting, class, dan function atau method.
- Algoritma yang kompleks.
- Business logic yang maksudnya tidak langsung terlihat.
- Validasi penting.
- Integrasi dengan service eksternal.
- Bagian yang berpotensi membingungkan developer lain.

Komentar menjelaskan tujuan, alasan implementasi, dan konteks bisnis bila perlu. Hindari komentar yang hanya mengulang isi kode.

### 2.3 Clean code

- Kode mudah dibaca, mudah dipahami, dan konsisten.
- Nama variabel, function, class, komponen, dan file harus eksplisit dan dipahami junior engineer.
- Format dan style coding konsisten.

### 2.4 Traceability dan struktur folder

- Organisasikan berdasarkan fitur atau domain bisnis (authentication, user management, dashboard, laporan, dan seterusnya), bukan sekadar jenis file.
- Gunakan awalan atau namespace yang konsisten per fitur.
- Developer harus mudah menjawab: fitur ini ada di mana, endpoint ini berasal dari mana, bug ini kemungkinan dari area mana.
- Kelompokkan domain **di dalam konvensi Laravel**, misalnya `app/Http/Controllers/Auth/`. Pindah ke arsitektur modular termasuk redesign dan butuh persetujuan.

### 2.5 Dead code dan artefak tidak terpakai

Periksa dependensi dan referensi, lalu hapus bila **sudah dipastikan aman**:

- Dead code, import, utility, dan komponen yang tidak dipakai.
- File dan folder yang tidak dipakai.
- File sementara dan sisa eksperimen lama.
- Duplikasi kode yang tidak diperlukan.

Di Laravel, banyak referensi bersifat implisit (route, service container, scheduler, string class, view). Bila belum pasti, tanyakan.

## 3. Pelajaran dari refactoring sebelumnya

Inisiatif yang tidak diminta pernah menyebabkan:

- File test dipecah dan struktur test berubah berlebihan.
- Muncul aturan 200 baris per file.
- Sebagian unit test hilang dan muncul test duplikat.
- Muncul patch tambahan untuk memperbaiki masalah yang sebelumnya tidak ada.
- Virtual environment terganggu.

Jangan diulangi.
