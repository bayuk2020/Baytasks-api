<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lampiran Bank Ide: gambar dan tautan.
 *
 * Tabel BARU, bukan kolom baru di `ideas`. `ideas` adalah tabel lama BayTasks
 * dan tidak boleh di-ALTER dari migrasi (D-057) -- dan memang tidak perlu:
 * satu ide bisa punya banyak gambar dan banyak tautan, jadi kolom tunggal di
 * `ideas` akan salah bentuk sejak hari pertama.
 *
 * Gambar disimpan sebagai PATH di disk `public`, bukan URL penuh. URL penuh
 * ikut berubah setiap kali domain atau tunnel berganti, dan semua lampiran
 * lama akan menunjuk ke tempat yang tidak ada lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_idea_lampiran', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('idea_id')->index();

            // 'gambar' = berkas di disk public; 'tautan' = URL ke luar.
            $t->string('jenis', 12)->default('tautan');

            // Untuk gambar: path relatif di disk public (bank-ide/xxx.webp).
            // Untuk tautan: URL-nya apa adanya.
            $t->string('isi', 2048);

            // Judul tautan supaya tidak muncul sebagai URL panjang telanjang.
            $t->string('judul', 255)->nullable();

            $t->unsignedInteger('urutan')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_idea_lampiran');
    }
};
