<?php

namespace App\Console\Commands;

use App\Models\AiProduct;
use Illuminate\Console\Command;

/**
 * Isi `ai_products.fakta` dari terminal.
 *
 * Kenapa ada perintah sendiri dan bukan `tinker`: daftar ini adalah
 * satu-satunya sumber klaim yang boleh ditulis Designer dan Publisher. Kalau
 * mengisinya butuh tiga baris PHP yang diingat sendiri, ia tidak akan terisi,
 * dan dua karyawan itu akan terus menulis kalimat tanpa klaim — atau lebih
 * buruk, klaim yang lolos dari daftar polanya.
 *
 * Sesudah D-072 faktanya milik PRODUK, bukan brand kit tunggal, jadi
 * perintah ini butuh tahu produk mana. Kalau katalog hanya punya satu produk
 * aktif, produk itu yang dipakai tanpa ditanyakan — itu bukan tebakan.
 *
 * Perintah ini TIDAK memutuskan apa pun dan tidak memanggil model.
 */
class KantorAiFaktaProduk extends Command
{
    protected $signature = 'kantor-ai:fakta-produk
                            {produk? : nama, slug, atau id produk}
                            {--tambah=* : satu fakta per --tambah, ditulis apa adanya}
                            {--hapus=* : nomor baris yang dihapus, lihat daftarnya dulu}
                            {--kosongkan : buang semua fakta}';

    protected $description = 'Lihat dan ubah daftar fakta satu produk di katalog';

    public function handle(): int
    {
        $produk = $this->produk();

        if (! $produk) {
            return self::FAILURE;
        }

        $fakta = $produk->faktaBersih();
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
            $produk->update(['fakta' => array_values($fakta)]);
            $this->info('Produk "'.$produk->nama.'" disimpan.');
        }

        $this->line('');
        $this->line('FAKTA PRODUK — '.$produk->nama
            .' (brand: '.($produk->brand?->nama ?? '-').', id '.$produk->id.'):');

        if ($fakta === []) {
            $this->warn('  (kosong — Designer dan Publisher akan menulis TANPA klaim apa pun)');
        } else {
            foreach ($fakta as $i => $f) {
                $this->line('  '.($i + 1).'. '.$f);
            }
        }

        $this->line('');
        $this->line('Tambah:  php artisan kantor-ai:fakta-produk '.$produk->slug.' --tambah="Bahan drill, dijahit rangkap"');
        $this->line('Hapus:   php artisan kantor-ai:fakta-produk '.$produk->slug.' --hapus=2');

        return self::SUCCESS;
    }

    /** Produk yang diminta, atau null setelah mencetak sebabnya. */
    private function produk(): ?AiProduct
    {
        $semua = AiProduct::aktifSemua();

        if ($semua->isEmpty()) {
            $this->error('Katalog kosong. Jalankan: php artisan db:seed --class=KantorAiKatalogSeeder');

            return null;
        }

        $minta = trim((string) $this->argument('produk'));

        if ($minta === '') {
            if ($semua->count() === 1) {
                return $semua->first();
            }

            $this->error('Katalog punya '.$semua->count().' produk. Sebutkan yang mana:');
            $this->daftar($semua);

            return null;
        }

        $cari = mb_strtolower($minta);

        $p = $semua->first(fn (AiProduct $x) => (string) $x->id === $minta
            || mb_strtolower($x->slug) === $cari
            || mb_strtolower($x->nama) === $cari);

        $p ??= $semua->first(fn (AiProduct $x) => str_contains(mb_strtolower($x->nama), $cari));

        if (! $p) {
            $this->error('Produk "'.$minta.'" tidak ada di katalog. Yang ada:');
            $this->daftar($semua);

            return null;
        }

        return $p;
    }

    private function daftar($semua): void
    {
        foreach ($semua as $x) {
            $this->line('  #'.$x->id.'  '.$x->slug.'  — '.$x->nama
                .' ('.count($x->faktaBersih()).' fakta)');
        }
    }
}
