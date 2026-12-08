<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kunci anti-dobel untuk pesan masuk (D-046).
 *
 * KENAPA KOLOM BARU, BUKAN `n8n_execution_id`:
 * rancangan awal memakai `n8n_execution_id = tg-<update_id>`. Dua masalah:
 * kolom itu jadi bermakna ganda, dan `update_id` dari bot test bisa bertabrakan
 * dengan bot produksi nanti. Jadi `dedupe_key` berdiri sendiri, dan
 * `n8n_execution_id` tetap murni id eksekusi n8n.
 *
 * KENAPA UNIQUE, BUKAN INDEX BIASA:
 * `firstOrCreate` tidak atomik. Dua webhook kembar yang datang bersamaan --
 * tepat yang dilakukan Telegram saat retry -- bisa lolos dua-duanya dan membuat
 * dua tugas dari satu pesan. Unique index memaksa MySQL menolak yang kedua.
 *
 * APAKAH INI MELANGGAR ATURAN KERAS #2 (migrasi hanya aditif):
 * tidak. `ai_jobs` tabel BARU buatan Kantor AI, bukan satu dari 40 tabel lama
 * yang dilindungi. Dan ini murni penambahan: satu kolom, satu index, nol `DROP`,
 * nol kolom lama yang diubah.
 *
 * Panjang 120 supaya muat `tg-<bot_id>-<update_id>` dengan sisa lega, dan tetap
 * jauh di bawah batas 3072 byte index utf8mb4 MySQL 8.
 *
 * Jalankan (sejak D-054 `--path` tidak lagi wajib; folder ini didaftarkan
 * AppServiceProvider lewat loadMigrationsFrom):
 *   php artisan migrate
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->string('dedupe_key', 120)
                ->nullable()
                ->after('n8n_execution_id');

            $table->unique('dedupe_key', 'ai_jobs_dedupe_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->dropUnique('ai_jobs_dedupe_key_unique');
            $table->dropColumn('dedupe_key');
        });
    }
};
