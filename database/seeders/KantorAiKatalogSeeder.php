<?php

namespace Database\Seeders;

use App\Models\AiBrand;
use App\Models\AiBrandKit;
use App\Models\AiProduct;
use Illuminate\Database\Seeder;

/**
 * Katalog awal: satu brand, satu produk, NOL fakta (FASE 4, D-072).
 *
 * Yang penting di seeder ini justru apa yang TIDAK ditulis. Seeder brand kit
 * yang lama menulis dua baris yang ternyata jadi sumber kerusakan — dan
 * ini terukur, bukan dugaan:
 *
 *   nada:    "...seperti penjual yang memakai barangnya sendiri"
 *   catatan: "Yang dijual: bahan adem, jahitan kuat, warna tidak cepat turun"
 *
 * Dari dua baris itu keluar persis apa yang Bayu temukan di konten #2:
 * caption "Jersey silat yang saya pakai sendiri buat latihan, jadi saya tahu
 * rasanya" dan kartu "Bahan adem, warna belum turun". Jadi modelnya tidak
 * mengarang dari udara kosong — sistem ini yang mengirimkan klaim dan suara
 * orang pertama itu kepadanya, lalu melarangnya mengarang. Larangan yang
 * melawan datanya sendiri selalu kalah.
 *
 * Maka di sini:
 *   - `gaya_bahasa` hanya soal CARA menulis, tidak satu pun sifat barang.
 *   - `larangan` memuat testimoni orang pertama secara eksplisit.
 *   - produknya ada, `fakta`-nya KOSONG. Bayu yang mengisinya (C1), dan
 *     selama kosong dua karyawan itu menulis tanpa klaim. Itu keadaan yang
 *     benar, bukan keadaan yang kurang.
 *
 * Idempoten: `firstOrCreate` pada slug; yang sudah ada tidak ditimpa.
 *
 * Jalankan:
 *   php artisan db:seed --class=KantorAiKatalogSeeder
 */
class KantorAiKatalogSeeder extends Seeder
{
    public function run(): void
    {
        $brand = AiBrand::firstOrCreate(['slug' => 'jersey-silat'], [
            'nama' => 'Jersey Silat',
            'akun_sosmed' => [],
            'gaya_bahasa' => 'Lugas dan hangat, seperti orang berjualan sendiri. '
                .'Tanpa huruf kapital semua, tanpa tanda seru beruntun, tanpa bahasa iklan agensi. '
                .'Kalimat pendek. Boleh mengajak bertanya.',
            'warna' => [
                'utama' => '#0f172a',
                'aksen' => '#f59e0b',
                'terang' => '#f8fafc',
                'redup' => '#94a3b8',
            ],
            'font' => '"Segoe UI", system-ui, sans-serif',
            'contoh_caption' => [],
            'larangan' => [
                'Mengarang harga, diskon, atau nomor HP.',
                'Klaim apa pun yang tidak tertulis di FAKTA PRODUK.',
                'Kalimat orang pertama tentang memakai atau membuktikan produknya '
                    .'("saya pakai sendiri", "saya tahu rasanya", "bukan sekadar jualan").',
                'Menjual kartu, poster, atau desainnya — yang dijual produknya.',
            ],
            'is_active' => true,
        ]);

        $this->command->line(($brand->wasRecentlyCreated ? '  + ' : '  = ')
            .'brand "'.$brand->nama.'" (id '.$brand->id.')');

        $produk = AiProduct::firstOrCreate(
            ['brand_id' => $brand->id, 'slug' => 'jersey-silat'],
            [
                'nama' => 'Jersey Silat',
                'kategori' => 'Pakaian latihan',
                // KOSONG dengan sengaja. Bayu yang mengisi (C1).
                'fakta' => [],
                'harga' => null,
                'target' => null,
                'cta' => null,
                'alias' => ['jersey', 'jersey silat', 'kaos silat', 'baju silat'],
                'is_active' => true,
            ]
        );

        $this->command->line(($produk->wasRecentlyCreated ? '  + ' : '  = ')
            .'produk "'.$produk->nama.'" (id '.$produk->id.', '
            .count($produk->faktaBersih()).' fakta)');

        // Brand kit tunggal dipensiunkan, tidak dihapus: barisnya tetap ada
        // supaya tidak ada DROP, tapi dua kolom yang pernah menyuntikkan
        // klaim dan suara orang pertama ke prompt dikosongkan. Kalaupun ada
        // jalur lama yang masih membacanya, yang dibacanya tidak lagi
        // berisi klaim.
        $kit = AiBrandKit::aktif();

        if ($kit) {
            $kit->update([
                'fakta' => [],
                'nada' => 'Lugas dan hangat, seperti orang berjualan sendiri. Kalimat pendek.',
                'catatan' => 'DIPENSIUNKAN (D-072). Brand ada di ai_brands, produk dan '
                    .'faktanya di ai_products. Jangan menulis fakta produk di sini.',
            ]);

            $this->command->line('  ~ brand kit lama (id '.$kit->id.') dikosongkan dari klaim');
        }
    }
}
