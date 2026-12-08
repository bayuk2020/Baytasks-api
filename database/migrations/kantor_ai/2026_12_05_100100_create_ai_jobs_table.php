<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satu baris per pekerjaan yang dijalankan seorang Karyawan AI. Ini juga yang
 * membuat BayTasks tetap berguna saat n8n mati: job masuk antrian `queued` di
 * sini, dan diproses saat n8n hidup lagi.
 *
 * ADITIF. Jalankan dengan --path, lihat catatan di migrasi ai_employees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_jobs', function (Blueprint $table) {
            $table->id();

            // =========================
            // RELASI
            // =========================

            $table->foreignId('employee_id')
                ->constrained('ai_employees')
                ->cascadeOnDelete();

            // `nullOnDelete`, BUKAN cascade: `projects` adalah tabel lama yang
            // dipakai FK `boards.project_id`. Dengan cascade, menghapus satu
            // project akan ikut menghapus riwayat job -- dan dengan `restrict`
            // project jadi tidak bisa dihapus sama sekali. Dua-duanya mengubah
            // perilaku yang sudah ada, yang dilarang D-026.
            $table->foreignId('project_id')
                ->nullable()
                ->constrained('projects')
                ->nullOnDelete();

            // =========================
            // ASAL
            // =========================

            // telegram | web | cron | claude_code
            $table->string('source', 20);

            $table->json('input')->nullable();

            // =========================
            // STATUS
            // =========================

            // queued | running | waiting_input | waiting_approval | done |
            // failed | expired | cancelled
            //
            // `waiting_input` dan `cancelled` ditambahkan D-063 TANPA migrasi
            // baru dan tanpa ALTER -- itu persis yang dibeli keputusan di
            // bawah. Daftar yang berlaku ada di AiJob::SEMUA_STATUS.
            //
            // String, bukan enum: `tasks` di database ini sudah memakai string
            // untuk `column_key`, `priority`, dan `recurring` walau migrasinya
            // menulis enum, jadi string mengikuti bentuk yang sebenarnya
            // dipakai -- dan menambah status baru nanti tidak butuh ALTER.
            $table->string('status', 20)->default('queued');

            $table->json('output')->nullable();

            // =========================
            // PEMAKAIAN MODEL
            // =========================

            $table->string('model_used')->nullable();

            $table->unsignedInteger('tokens_in')->nullable();

            $table->unsignedInteger('tokens_out')->nullable();

            // Jejak balik ke eksekusi n8n untuk menelusuri kegagalan.
            $table->string('n8n_execution_id', 64)->nullable();

            $table->text('error')->nullable();

            // =========================
            // WAKTU
            // =========================

            $table->dateTime('started_at')->nullable();

            $table->dateTime('finished_at')->nullable();

            $table->timestamps();

            // =========================
            // INDEX
            // =========================

            // Dipakai cron 5 menit yang memungut job `queued` yang macet, dan
            // untuk menandai job yang lewat 72 jam jadi `expired`.
            $table->index(['status', 'created_at']);

            $table->index('n8n_execution_id');

            // Kartu karyawan di halaman "Kantor AI": jumlah job hari ini.
            $table->index(['employee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_jobs');
    }
};
