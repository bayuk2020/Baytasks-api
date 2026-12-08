<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profil "Karyawan AI" sebagai DATA, bukan prompt yang di-hardcode di workflow
 * n8n (D-004). n8n membaca baris di sini setiap kali jalan, jadi prompt dan model
 * bisa diubah dari UI BayTasks tanpa membuka editor n8n.
 *
 * Migrasi ini ADITIF: hanya CREATE TABLE, nol ALTER/DROP pada 40 tabel lama (D-026).
 *
 * PENTING -- berkas ini ada di subfolder `database/migrations/kantor_ai/` dan
 * TIDAK terbaca oleh `php artisan migrate` biasa. Itu disengaja: 13 dari 19
 * migrasi lama tidak tercatat di tabel `migrations`, dan yang paling awal
 * (create_users_table) akan langsung gagal karena tabelnya sudah ada, sehingga
 * migrasi baru tidak akan pernah tereksekusi. Jalankan dengan:
 *
 *   php artisan migrate --path=database/migrations/kantor_ai
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_employees', function (Blueprint $table) {
            $table->id();

            // =========================
            // IDENTITAS
            // =========================

            // Dirujuk n8n lewat nama, bukan id: `sekretaris`, `pengingat`,
            // `analis-ide`. Unik supaya workflow tidak pernah dapat dua profil.
            $table->string('code', 50)->unique();

            $table->string('name');

            $table->string('role');

            // =========================
            // OTAK
            // =========================

            $table->text('system_prompt');

            $table->string('model_primary')->default('gemini-2.5-flash');

            $table->string('model_fallback')->nullable();

            // Daftar tool yang boleh dipanggil karyawan ini. Kosong = tidak
            // boleh memanggil tool apa pun.
            $table->json('tools')->nullable();

            // =========================
            // IZIN & BATAS
            // =========================

            // Aksi keluar (posting, kirim pesan) wajib lewat approval (D-012).
            $table->boolean('requires_approval')->default(true);

            $table->boolean('is_active')->default(false);

            // Pengaman kuota free tier Gemini (D-007).
            $table->unsignedInteger('daily_job_limit')->default(50);

            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_employees');
    }
};
