<?php

namespace Database\Seeders;

use App\Models\AiBrandKit;
use Illuminate\Database\Seeder;

/**
 * Brand kit awal (FASE 4).
 *
 * Satu baris aktif. Isinya sengaja sederhana dan boleh salah: yang penting
 * jalurnya hidup, dan Bayu bisa mengganti warna serta nadanya dari BayTasks
 * tanpa menyentuh satu baris kode pun — dan tanpa menghanguskan context
 * cache, karena brand kit masuk ke bagian DINAMIS prompt (D-064).
 *
 * Idempoten: `firstOrCreate` pada `nama`.
 *
 * Jalankan:
 *   php artisan db:seed --class=AiBrandKitSeeder
 */
class AiBrandKitSeeder extends Seeder
{
    public function run(): void
    {
        $kit = AiBrandKit::firstOrCreate(['nama' => 'Jersey Silat'], [
            'warna' => [
                'utama' => '#0f172a',
                'aksen' => '#f59e0b',
                'terang' => '#f8fafc',
                'redup' => '#94a3b8',
            ],
            'font' => '"Segoe UI", system-ui, sans-serif',
            'nada' => 'Lugas, hangat, seperti penjual yang memakai barangnya sendiri. '
                .'Tanpa huruf kapital semua, tanpa tanda seru beruntun, tanpa bahasa iklan agensi.',
            'catatan' => 'Produk: jersey untuk latihan silat. Yang dijual: bahan adem, '
                .'jahitan kuat, warna tidak cepat turun. Jangan mengarang harga maupun diskon.',
            'is_active' => true,
        ]);

        if ($kit->wasRecentlyCreated) {
            $this->command->info('  + brand kit "'.$kit->nama.'" (aktif)');

            return;
        }

        $this->command->line('  = brand kit "'.$kit->nama.'" sudah ada (id '.$kit->id.'), tidak ditimpa');
    }
}
