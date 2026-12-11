<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 4 (lanjutan): katalog dua tingkat — brand dan produk.
 *
 * Kenapa brand kit tunggal tidak cukup, dan ini bukan soal kerapian:
 * `ai_brand_kit` satu baris mencampur dua hal yang umurnya berbeda. Gaya
 * bahasa dan warna milik BRAND dan jarang berubah; fakta, harga, dan CTA
 * milik satu PRODUK dan berbeda untuk setiap barang yang dijual. Waktu
 * keduanya satu baris, satu-satunya tempat menaruh fakta produk adalah
 * kolom `catatan` — dan di situlah kerusakannya terukur: baris
 *
 *   "Yang dijual: bahan adem, jahitan kuat, warna tidak cepat turun"
 *
 * ditulis di `catatan` brand kit, lalu masuk ke prompt Designer dan
 * Publisher sebagai bagian brand, bukan sebagai klaim yang perlu data.
 * Keluarannya persis itu: kartu konten #2 berbunyi "Bahan adem, warna
 * belum turun" dan caption-nya "dipakai tiga kali seminggu". Jadi larangan
 * mengarang klaim yang dipasang 2026-12-11 sedang melawan kalimat yang
 * dikirim sistem itu sendiri.
 *
 * Sesudah ini: fakta HANYA ada di `ai_products.fakta`, satu-satunya sumber
 * klaim yang sah, dan `ai_brands` tidak punya tempat untuk menuliskannya.
 *
 * Aditif (aturan keras #2): dua tabel baru, dan dua kolom nullable pada
 * tabel `ai_*` yang dibuat repo ini sendiri. Tidak ada ALTER pada 27 tabel
 * lama BayTasks, dan tidak ada `->change()` (D-057).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_brands')) {
            Schema::create('ai_brands', function (Blueprint $table) {
                $table->id();
                $table->string('nama', 120);
                $table->string('slug', 120)->unique();

                // Akun sosmed per platform: {"ig": "@...", "fb": "..."}.
                // Dipakai Publisher untuk tahu ia menulis untuk akun siapa,
                // dan nanti dipakai Meta Graph API waktu dipasang.
                $table->json('akun_sosmed')->nullable();

                $table->text('gaya_bahasa')->nullable();
                $table->json('warna')->nullable();
                $table->string('font', 160)->nullable();

                // Contoh caption yang Bayu sendiri anggap benar. Contoh
                // lebih kuat daripada kata sifat: "lugas" diartikan berbeda
                // oleh setiap model.
                $table->json('contoh_caption')->nullable();

                // Larangan: kalimat atau kata yang tidak boleh dipakai.
                // Daftar, bukan paragraf, supaya bisa ditambah satu per satu
                // dari halaman Katalog tanpa menulis ulang semuanya.
                $table->json('larangan')->nullable();

                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index('is_active');
            });
        }

        if (! Schema::hasTable('ai_products')) {
            Schema::create('ai_products', function (Blueprint $table) {
                $table->id();
                $table->foreignId('brand_id')->constrained('ai_brands')->cascadeOnDelete();

                $table->string('nama', 160);
                $table->string('slug', 160);
                $table->string('kategori', 120)->nullable();

                // SATU-SATUNYA sumber klaim yang sah. Kosong berarti karyawan
                // tidak boleh menulis klaim apa pun tentang produk ini --
                // bukan berarti ia boleh mengarang (D-071).
                $table->json('fakta')->nullable();

                // Teks, bukan angka: harga nyata ditulis "Rp 150.000",
                // "mulai 150rb", atau "belum ditentukan". Memaksanya jadi
                // decimal berarti harga yang belum pasti harus ditulis
                // sebagai angka palsu.
                $table->string('harga', 120)->nullable();

                $table->text('target')->nullable();
                $table->text('cta')->nullable();

                // Nama lain produk ini, untuk mencocokkan pesan Bayu:
                // "jersey", "kaos silat". Tanpa ini karyawan menanyakan
                // produknya padahal Bayu sudah menyebutnya.
                $table->json('alias')->nullable();

                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['brand_id', 'slug']);
                $table->index('is_active');
            });
        }

        // Konten dan tujuan menunjuk produk. Nullable: baris lama tidak
        // punya produk, dan memaksanya NOT NULL berarti menebak untuk data
        // yang sudah ada.
        if (Schema::hasTable('ai_contents') && ! Schema::hasColumn('ai_contents', 'product_id')) {
            Schema::table('ai_contents', function (Blueprint $table) {
                $table->foreignId('product_id')->nullable()->after('employee_id')
                    ->constrained('ai_products')->nullOnDelete();
            });
        }

        if (Schema::hasTable('ai_goals') && ! Schema::hasColumn('ai_goals', 'product_id')) {
            Schema::table('ai_goals', function (Blueprint $table) {
                $table->foreignId('product_id')->nullable()
                    ->constrained('ai_products')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_goals') && Schema::hasColumn('ai_goals', 'product_id')) {
            Schema::table('ai_goals', function (Blueprint $table) {
                $table->dropConstrainedForeignId('product_id');
            });
        }

        if (Schema::hasTable('ai_contents') && Schema::hasColumn('ai_contents', 'product_id')) {
            Schema::table('ai_contents', function (Blueprint $table) {
                $table->dropConstrainedForeignId('product_id');
            });
        }

        Schema::dropIfExists('ai_products');
        Schema::dropIfExists('ai_brands');
    }
};
