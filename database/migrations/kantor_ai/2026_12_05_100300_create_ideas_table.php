<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tempat jatuh ide, supaya tidak tercecer di kepala dan chat (lihat PRD).
 * Fase 1 hanya menyimpan; penilaian impact/effort dan digest mingguan baru
 * dikerjakan karyawan `analis-ide` di Fase 2, karena itu skornya nullable.
 *
 * ADITIF. Jalankan dengan --path, lihat catatan di migrasi ai_employees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ideas', function (Blueprint $table) {
            $table->id();

            $table->text('text');

            $table->string('category')->nullable();

            // Sama seperti ai_jobs: nullOnDelete supaya menambah tabel ini
            // tidak mengubah perilaku hapus `projects` yang sudah ada (D-026).
            $table->foreignId('project_id')
                ->nullable()
                ->constrained('projects')
                ->nullOnDelete();

            // 1-5, diisi analis-ide di Fase 2. Null = belum dinilai.
            $table->unsignedTinyInteger('score_impact')->nullable();

            $table->unsignedTinyInteger('score_effort')->nullable();

            $table->string('next_action')->nullable();

            // new | triaged | doing | done | dropped
            $table->string('status', 20)->default('new');

            $table->timestamps();

            $table->index(['status', 'created_at']);

            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ideas');
    }
};
