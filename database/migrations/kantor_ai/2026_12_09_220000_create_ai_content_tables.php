<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 4: konten (Designer + Publisher) dan brand kit.
 *
 * Satu baris `ai_contents` menempuh seluruh jalur: Designer mengisi `html`
 * dan `gambar_path`, Publisher mengisi `caption` dan `jadwal_at`, approval
 * mengubah `status`, pengiriman paket mengisi `terkirim_at`. Jadi satu konten
 * punya satu baris, bukan satu baris per langkah — yang penting karena yang
 * Bayu tanya nanti adalah "konten ini sudah sampai mana", bukan "job mana
 * saja yang menyentuhnya".
 *
 * Aditif: dua tabel baru, tidak ada ALTER pada tabel lama (aturan keras #2).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_brand_kit')) {
            Schema::create('ai_brand_kit', function (Blueprint $table) {
                $table->id();
                $table->string('nama', 120);

                // Dipakai Designer sebagai bagian DINAMIS prompt. Disimpan di
                // BayTasks, bukan di prompt karyawan, supaya warna dan nada
                // bisa diganti tanpa menghanguskan context cache bagian
                // statisnya (D-064).
                $table->json('warna')->nullable();
                $table->string('font', 160)->nullable();
                $table->text('nada')->nullable();
                $table->text('catatan')->nullable();

                $table->boolean('is_active')->default(false);
                $table->timestamps();

                $table->index('is_active');
            });
        }

        if (! Schema::hasTable('ai_contents')) {
            Schema::create('ai_contents', function (Blueprint $table) {
                $table->id();

                // Dari mana konten ini berasal. Semuanya nullable: konten
                // boleh dibuat langsung tanpa tujuan CEO.
                $table->foreignId('goal_id')->nullable()->constrained('ai_goals')->nullOnDelete();
                $table->foreignId('step_id')->nullable()->constrained('ai_goal_steps')->nullOnDelete();
                $table->foreignId('job_id')->nullable()->constrained('ai_jobs')->nullOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('ai_employees')->nullOnDelete();

                $table->string('judul', 255);
                $table->text('konsep')->nullable();

                // Sumber gambar, apa adanya. Disimpan supaya desain bisa
                // di-render ULANG kalau brand kit berubah atau rendernya
                // gagal -- tanpa membayar model lagi.
                $table->longText('html')->nullable();

                $table->string('gambar_path', 500)->nullable();
                $table->unsignedInteger('gambar_bytes')->nullable();
                $table->unsignedSmallInteger('gambar_lebar')->nullable();
                $table->unsignedSmallInteger('gambar_tinggi')->nullable();
                $table->unsignedInteger('render_ms')->nullable();

                // Caption per platform: ig, fb, threads, linkedin, pinterest.
                // Panjangnya dipaksakan di kode (SkemaPublisher), bukan
                // diminta di prompt.
                $table->json('caption')->nullable();
                $table->json('hashtag')->nullable();
                $table->timestamp('jadwal_at')->nullable();

                $table->string('status', 24)->default('draf');
                $table->foreignId('approval_id')->nullable()->constrained('approvals')->nullOnDelete();
                $table->text('alasan')->nullable();
                $table->timestamp('terkirim_at')->nullable();

                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index('goal_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_contents');
        Schema::dropIfExists('ai_brand_kit');
    }
};
