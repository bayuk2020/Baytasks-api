<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 1 — pencatatan pemakaian LLM dan pengaturan model per karyawan.
 *
 * Tiga tabel yang disentuh SEMUANYA tabel `ai_*` milik Kantor AI sendiri,
 * bukan tabel lama BayTasks. Jadi ini tetap di dalam aturan keras #2: tidak
 * ada ALTER pada tabel lama, dan tidak ada ->change() sama sekali (D-057 —
 * doctrine/dbal 3 tidak mengenal enum MySQL, dan di `baytasks` ada 16 tabel
 * berkolom enum).
 *
 * Semua kolom baru NULLABLE. Baris yang sudah ada tidak perlu diisi ulang,
 * dan kode lama yang menulis ai_jobs tanpa kolom-kolom ini tetap jalan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_employees', function (Blueprint $table) {
            // Pengaturan model per karyawan, BUKAN di-hardcode (perintah
            // induk). Bentuknya:
            //   {
            //     "rantai": ["deepseek-flash", "glm-4.7-flash", "gemini-3.5-flash-lite"],
            //     "thinking": false,
            //     "batas_total": 45,
            //     "batas_panggilan": 20,
            //     "temperature": 0
            //   }
            // Kosong = jatuh ke model_primary + model_fallback dan ke
            // config('kantor_ai.batas'). Jadi karyawan lama tetap jalan.
            $table->json('model_settings')->nullable()->after('model_fallback');
        });

        Schema::table('ai_jobs', function (Blueprint $table) {
            // Provider mana yang akhirnya menjawab. `model_used` saja tidak
            // cukup: satu nama model bisa dilayani lebih dari satu provider
            // (deepseek-ai/DeepSeek-V3 di HuggingFace, misalnya), dan yang
            // menentukan tarif adalah providernya.
            $table->string('provider_used', 30)->nullable()->after('model_used');

            // Pecahan token masuk. `tokens_in` yang sudah ada tetap berisi
            // TOTAL token masuk, supaya kode dan uji lama tidak berubah arti;
            // dua kolom ini memecahnya. hit + miss = tokens_in.
            $table->unsignedInteger('tokens_cache_hit')->nullable()->after('tokens_in');
            $table->unsignedInteger('tokens_cache_miss')->nullable()->after('tokens_cache_hit');

            // Biaya satu job, dolar. decimal(12,8), bukan float: satu
            // panggilan deepseek-flash bisa $0.00006, dan float menumpuk
            // galat begitu dijumlahkan untuk budget harian.
            $table->decimal('cost_usd', 12, 8)->nullable()->after('tokens_out');

            // 'peak' | 'off-peak' | null. Disimpan, bukan dihitung ulang saat
            // dibaca: tarifnya tergantung jam panggilan, dan laporan bulan
            // depan tidak bisa menebak itu dari created_at saja kalau jam
            // peak-nya sempat berubah.
            $table->string('tarif', 10)->nullable()->after('cost_usd');

            // Berapa entri rantai yang dicoba sebelum ada yang menjawab.
            // 1 = provider pertama langsung berhasil.
            $table->unsignedTinyInteger('percobaan')->nullable()->after('tarif');

            $table->unsignedInteger('durasi_ms')->nullable()->after('percobaan');

            // Untuk laporan biaya per hari: WHERE created_at dalam satu hari
            // lalu SUM(cost_usd). Tanpa index ini, budget dicek setiap
            // panggilan lewat full scan.
            $table->index(['created_at', 'cost_usd'], 'ai_jobs_biaya_harian_index');
        });

        // Supaya "kirim notifikasi SEKALI" benar-benar sekali, dan tetap
        // sekali walau service di-restart. Tidak ditaruh di cache: aturan
        // keras #1 — state bisnis hanya di MySQL.
        Schema::create('ai_notices', function (Blueprint $table) {
            $table->id();

            // budget_habis | saldo_rendah | ...
            $table->string('code', 40);

            // Tanggal lokal (WIB) dalam bentuk Y-m-d, bukan timestamp:
            // "sekali sehari" itu urusan hari kalender, bukan 24 jam geser.
            $table->string('tanggal', 10);

            $table->json('detail')->nullable();

            $table->timestamps();

            // Pagar sebenarnya ada di sini, bukan di kode: dua proses yang
            // bersamaan melihat "belum terkirim" hanya bisa membuat SATU
            // baris, yang kedua kena duplicate key.
            $table->unique(['code', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_notices');

        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->dropIndex('ai_jobs_biaya_harian_index');
            $table->dropColumn([
                'provider_used', 'tokens_cache_hit', 'tokens_cache_miss',
                'cost_usd', 'tarif', 'percobaan', 'durasi_ms',
            ]);
        });

        Schema::table('ai_employees', function (Blueprint $table) {
            $table->dropColumn('model_settings');
        });
    }
};
