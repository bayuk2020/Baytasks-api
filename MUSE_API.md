# API Muse v1

## Sebelum mengaktifkan di kantor

Bandingkan versi repo dan struktur MySQL kantor dengan salinan laptop. Pastikan tasks.id BIGINT UNSIGNED, tabel transaksional, tasks.tags JSON array string, projects.name dan projects.user_id tersedia. Uji migrasi di staging dengan cadangan terverifikasi. Rollback menghapus data PIC, komentar, audit dan token.

Batasi identitas mesin di Cloudflare Access hanya ke /api/v1/* dan tutup akses langsung ke origin. Verifikasi dengan identitas mesin tanpa Bearer bahwa /api/tasks, /api/finance/accounts, /api/kantor-ai/jobs dan /api/telegram/webhook ditolak di lapisan akses. Laravel menolak header Authorization berisi token Muse di API lama, tetapi UI lama tetap dapat mengakses route itu tanpa Bearer. Jangan beri Muse akses seluruh host. Pastikan cache pembatas laju persisten dan dibagi antar-worker.

Periksa penandaan sebelum membuat token Edith. SQL dev hanya memuat struktur. Gunakan proyek bernama persis UNIMUS bila semua task di bawahnya boleh dibaca Edith. Untuk board campuran, tambahkan string UNIMUS ke array tags hanya pada task yang disetujui. Nama board, judul, deskripsi dan tag parsial tidak memberi izin. Perubahan tag atau proyek mengubah akses termasuk komentar. Hanya pihak tepercaya boleh mengubah penanda melalui jalur lama. Bayu dan Han melihat semua task. Akun divisi lain hanya melihat task KABYRA atau UNIMUS dan task yang ditugaskan kepadanya. PRIBADI dan task tanpa penanda dibatasi ke Bayu, Han dan PIC. Edith selalu memerlukan UNIMUS tanpa konflik. Nama proyek dan tag harus persis.

## Perintah di backend setelah pemeriksaan

```sh
php artisan migrate --path=database/migrations/2026_12_31_000001_add_muse_access.php
php artisan migrate --path=database/migrations/2026_12_31_000002_add_muse_workflow.php
php artisan muse:token create clover --days=30
php artisan muse:token revoke clover
```

Ganti clover dengan han, yurneth, clover, ernan, yutia, rinne, rihwa atau edith. Masa berlaku 1–365 hari, default 30. Simpan keluaran sekali di pengelola rahasia sisi server. Revoke mencabut semua token pemilik tersebut. Untuk rotasi, cabut dahulu lalu buat baru. Jangan simpan token di React, chat, URL, atau log.

## Permintaan

Gunakan Authorization: Bearer <token> dan Accept: application/json. Untuk mutasi gunakan Content-Type: application/json. Batas 60 permintaan/menit/token, selain throttle API bersama. Kode 401 untuk token tidak sah, 403 untuk izin, 404 untuk task di luar cakupan, 422 untuk input, 429 untuk batas laju.

| Metode | Path | Isi |
| --- | --- | --- |
| GET | /api/v1/boards | Daftar board. Edith hanya melihat board berisi task yang diizinkan |
| GET | /api/v1/tasks | Filter opsional board (ID), status, assignee, overdue (true/false atau 1/0), page. Hasil data berisi maksimal 50 task |
| GET | /api/v1/tasks/{id} | Detail dan comments |
| POST | /api/v1/tasks | Han. Wajib board_id, title. Opsional description, status, deadline, assignee |
| PATCH | /api/v1/tasks/{id} | Han dapat mengubah assignee. Hanya PIC saat ini dengan tasks:write dapat mengubah status atau deadline |
| POST | /api/v1/tasks/{id}/comments | Edith pada task UNIMUS. Kirim body berupa teks maksimal 5000 karakter |

Status backlog, todo, in_progress, review, blocked, awaiting_approval dan done. Status done hanya lewat verifikasi. Gunakan deadline ISO 8601 dengan zona waktu. Nilai null menghapus deadline atau assignee. Task lama belum memiliki PIC. Han perlu menetapkannya terlebih dahulu. Admin tidak melewati pemeriksaan PIC. finance:read dicadangkan untuk Han dan Rihwa. Belum ada endpoint finance v1.

Setiap mutasi v1 disimpan bersama muse_task_audits dalam satu transaksi. Audit memuat isi task atau komentar, sehingga akses database dan cadangan harus dibatasi. Komentar tersedia lewat detail v1. Task yang dikelola Muse dikunci dari perubahan isi dan status lewat Kanban lama. Task biasa tetap dapat dikelola dengan cara lama.

## Tes lokal

```sh
php -d extension=pdo_sqlite vendor/bin/phpunit tests/Feature/MuseTest.php
```

## Kantor AI dan uji Muse

Halaman /kantor-ai memakai API v1. Di development alamat default http://127.0.0.1:8000/api/v1. Produksi memakai /api/v1 pada origin yang sama. Jika API terpisah, atur VITE_BAYTASKS_V1_URL ke URL HTTPS tepercaya hingga /api/v1 sebelum build. Jangan masukkan token ke variabel Vite. Untuk uji lokal gunakan database terisolasi, bukan database kantor, dan jangan jalankan tunnel atau scheduler.

Buat akses pemilik lewat php artisan muse:token create bayu. Tempel di halaman Kantor AI, jangan berikan ke Muse. Masa berlaku 30 menit. Untuk mencabut semua akses pemilik jalankan php artisan muse:token revoke bayu. GET /api/v1/office hanya untuk Bayu. Waktu API adalah transaksi autentikasi terakhir, termasuk token lama. Halaman diperbarui per menit. Kunci halaman jika sudah selesai.

Alur uji dari klien HTTP server-side Muse setelah akses privat tersedia. Hanya gunakan data uji. Jangan mengirim kunci ke prompt. Simpan kredensial berbeda per identitas pada penyimpanan rahasia konektor. Jangan menjalankan POST ulang secara otomatis.

1. Han membaca GET /api/v1/boards. Ambil ID board uji yang proyeknya KABYRA atau tidak bertanda. POST /api/v1/tasks dengan board_id numerik, title, context KABYRA, assignee clover, criteria, description dan priority med. Simpan id dari respons.
2. Clover membaca GET /api/v1/tasks?assignee=clover dan PATCH /api/v1/tasks/{id} dengan {"status":"in_progress"}. Pastikan dashboard menampilkan task yang sama. PATCH assignee hanya oleh Han dan harus terpisah dari perubahan isi.
3. Setelah pekerjaan sungguh selesai, PIC mengirim PATCH berisi result, evidence berupa URL HTTPS ke bukti yang bisa diperiksa, dan status review atau awaiting_approval. Tidak ada unggahan file langsung di v1.
4. Untuk awaiting_approval, hanya Bayu boleh POST /api/v1/tasks/{id}/decision dengan request_id dari work dan decision approve atau reject. Gunakan tombol di detail dashboard. Reject mengembalikan ke in_progress. Perubahan hasil setelah persetujuan membutuhkan persetujuan ulang.
5. Han atau Rinne yang berhak melihat tugas dan bukan PIC memeriksa bukti, lalu POST /api/v1/tasks/{id}/verify. Hanya langkah ini menyelesaikan task Muse. Server mengecek adanya hasil dan URL, bukan kebenaran isi file. Periksa audit di dashboard.

Pengiriman otomatis belum terhubung. Pekerjaan disampaikan manual melalui Chief. Route n8n termasuk tg/masuk dan tg/keluar serta jadwal lama Kantor AI telah dilepas. Webhook Laravel /api/telegram/webhook terpisah. Sebelum deployment pastikan tidak ada bot yang masih bergantung pada gateway n8n. Data historis tidak dihapus.
