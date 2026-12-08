<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval dua pintu: Telegram dan UI BayTasks. Keputusan masuk lewat SATU
 * endpoint Laravel dengan update atomik, jadi yang pertama menang dan pintu
 * kedua membalas "sudah diputuskan" (D-005):
 *
 *   UPDATE approvals SET status=? WHERE id=? AND status='pending'
 *
 * ADITIF. Jalankan dengan --path, lihat catatan di migrasi ai_employees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approvals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('job_id')
                ->constrained('ai_jobs')
                ->cascadeOnDelete();

            // Ringkasan yang dibaca manusia di tombol Telegram dan inbox UI.
            $table->string('summary');

            // Isi aksi yang akan dijalankan kalau disetujui.
            $table->json('payload')->nullable();

            // pending | approved | rejected | expired
            $table->string('status', 20)->default('pending');

            // telegram | web -- diisi hanya oleh pintu yang menang.
            $table->string('decided_via', 20)->nullable();

            $table->dateTime('decided_at')->nullable();

            // URL node Wait n8n yang di-POST Laravel setelah keputusan masuk.
            // TEXT, bukan string: URL webhook-waiting n8n memuat id eksekusi
            // dan id node, jadi gampang melewati 255 karakter.
            //
            // Catatan ketahanan: URL ini MATI kalau n8n restart atau workflow
            // di-deploy ulang. Keputusan tetap wajib tersimpan di baris ini
            // walau POST ke resume_url gagal -- rekonsiliasinya menyusul.
            $table->text('resume_url')->nullable();

            // 72 jam sejak dibuat (D-005). Lewat itu, approval dan job-nya
            // ditandai expired.
            $table->dateTime('expires_at')->nullable();

            $table->timestamps();

            // Update atomik di atas menyaring `id` + `status`; PRIMARY sudah
            // menangani itu. Index ini untuk dua hal lain: inbox approval
            // (semua yang masih `pending`) dan penyapu kedaluwarsa.
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approvals');
    }
};
