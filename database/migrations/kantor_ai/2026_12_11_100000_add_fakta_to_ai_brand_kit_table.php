<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Fakta produk" di brand kit.
 *
 * Designer dan Publisher dilarang menulis klaim produk yang tidak ada di
 * data ("dipakai tiga kali seminggu", "warna tidak luntur"). Supaya larangan
 * itu bukan cuma kalimat di prompt, harus ada SATU tempat yang menyimpan
 * klaim mana yang benar. Ini tempatnya.
 *
 * Kolom baru pada tabel `ai_*` milik Kantor AI sendiri, bukan ALTER pada
 * tabel lama BayTasks (aturan keras #2), dan tanpa ->change() (D-057).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_brand_kit') && ! Schema::hasColumn('ai_brand_kit', 'fakta')) {
            Schema::table('ai_brand_kit', function (Blueprint $table) {
                // Daftar, bukan paragraf: tiap baris satu fakta yang boleh
                // dikutip apa adanya. Nullable, dan kosong punya arti --
                // "tidak ada fakta" membuat kedua karyawan menulis kalimat
                // tanpa klaim sama sekali, bukan mengarang.
                $table->json('fakta')->nullable()->after('catatan');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_brand_kit') && Schema::hasColumn('ai_brand_kit', 'fakta')) {
            Schema::table('ai_brand_kit', function (Blueprint $table) {
                $table->dropColumn('fakta');
            });
        }
    }
};
