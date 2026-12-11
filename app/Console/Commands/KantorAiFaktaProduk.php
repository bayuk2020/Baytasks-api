<?php

namespace App\Console\Commands;

use App\Models\AiBrandKit;
use Illuminate\Console\Command;

/**
 * Isi "fakta produk" brand kit dari terminal.
 *
 * Kenapa ada perintah sendiri dan bukan `tinker`: daftar ini adalah
 * satu-satunya sumber klaim yang boleh ditulis Designer dan Publisher. Kalau
 * mengisinya butuh tiga baris PHP yang diingat sendiri, ia tidak akan terisi,
 * dan dua karyawan itu akan terus menulis kalimat tanpa klaim — atau lebih
 * buruk, klaim yang lolos dari daftar polanya.
 *
 * Perintah ini TIDAK memutuskan apa pun dan tidak memanggil model.
 */
class KantorAiFaktaProduk extends Command
{
    protected $signature = 'kantor-ai:fakta-produk
                            {--tambah=* : satu fakta per --tambah, ditulis apa adanya}
                            {--hapus=* : nomor baris yang dihapus, lihat daftarnya dulu}
                            {--kosongkan : buang semua fakta}';

    protected $description = 'Lihat dan ubah daftar fakta produk di brand kit aktif';

    public function handle(): int
    {
        $kit = AiBrandKit::aktif();

        if (! $kit) {
            $this->error('Tidak ada brand kit aktif. Jalankan: php artisan db:seed --class=AiBrandKitSeeder');

            return self::FAILURE;
        }

        $fakta = $kit->faktaBersih();
        $awal = $fakta;

        if ($this->option('kosongkan')) {
            $fakta = [];
        }

        // Hapus sebelum tambah, dan dari nomor terbesar: menghapus baris 2
        // lalu baris 3 pada daftar yang sudah bergeser akan menghapus baris
        // yang salah.
        $hapus = array_map('intval', (array) $this->option('hapus'));
        rsort($hapus);

        foreach ($hapus as $n) {
            if ($n >= 1 && $n <= count($fakta)) {
                array_splice($fakta, $n - 1, 1);
            } else {
                $this->warn("  baris {$n} tidak ada, dilewati");
            }
        }

        foreach ((array) $this->option('tambah') as $baru) {
            $baru = trim((string) $baru);

            if ($baru === '') {
                continue;
            }

            if (in_array($baru, $fakta, true)) {
                $this->warn('  sudah ada, dilewati: '.$baru);

                continue;
            }

            $fakta[] = $baru;
        }

        if ($fakta !== $awal) {
            $kit->update(['fakta' => array_values($fakta)]);
            $this->info('Brand kit "'.$kit->nama.'" disimpan.');
        }

        $this->line('');
        $this->line('FAKTA PRODUK — brand kit "'.$kit->nama.'":');

        if ($fakta === []) {
            $this->warn('  (kosong — Designer dan Publisher akan menulis caption TANPA klaim apa pun)');
        } else {
            foreach ($fakta as $i => $f) {
                $this->line('  '.($i + 1).'. '.$f);
            }
        }

        $this->line('');
        $this->line('Tambah:  php artisan kantor-ai:fakta-produk --tambah="Bahan drill, dijahit rangkap"');
        $this->line('Hapus:   php artisan kantor-ai:fakta-produk --hapus=2');

        return self::SUCCESS;
    }
}
