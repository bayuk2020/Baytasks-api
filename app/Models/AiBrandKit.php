<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Brand kit: warna, font, dan nada bicara (FASE 4).
 *
 * Disimpan di BayTasks, bukan ditulis di `system_prompt` Designer. Alasannya
 * bukan kerapian: `system_prompt` adalah bagian STATIS prompt, dan satu warna
 * yang diganti di situ menghanguskan seluruh context cache-nya (D-064). Dari
 * sini, brand kit masuk ke bagian dinamis, jadi Bayu bisa menggantinya
 * sesering yang dia mau tanpa menaikkan biaya satu sen pun.
 */
class AiBrandKit extends Model
{
    protected $table = 'ai_brand_kit';

    protected $fillable = [
        'nama',
        'warna',
        'font',
        'nada',
        'catatan',
        'fakta',
        'is_active',
    ];

    protected $casts = [
        'warna' => 'array',
        'fakta' => 'array',
        'is_active' => 'boolean',
    ];

    /** Daftar fakta yang bersih: baris kosong dibuang, urutannya dijaga. */
    public function faktaBersih(): array
    {
        $keluar = [];

        foreach ((array) ($this->fakta ?? []) as $f) {
            $f = trim((string) $f);

            if ($f !== '') {
                $keluar[] = $f;
            }
        }

        return $keluar;
    }

    /**
     * Bagian "fakta produk" untuk prompt.
     *
     * Kosong TIDAK berarti bagian ini dihilangkan. Justru sebaliknya: kalau
     * tidak ada satu fakta pun, karyawan harus diberi tahu bahwa memang
     * tidak ada, supaya ia menulis kalimat tanpa klaim -- bukan mengisi
     * sendiri kekosongan itu dengan "warna tidak luntur".
     */
    public static function blokFakta(?array $fakta): string
    {
        $bersih = [];

        foreach ((array) ($fakta ?? []) as $f) {
            $f = trim((string) $f);

            if ($f !== '') {
                $bersih[] = '  - '.$f;
            }
        }

        if ($bersih === []) {
            return "FAKTA PRODUK: KOSONG.
Tidak ada satu fakta pun yang terdaftar, jadi kamu TIDAK BOLEH
menulis klaim apa pun tentang produk ini. Tulis kalimatnya tanpa
klaim.";
        }

        return "FAKTA PRODUK (satu-satunya klaim yang boleh kamu tulis, apa adanya):
".implode("
", $bersih);
    }

    public static function aktif(): ?self
    {
        return static::where('is_active', true)->orderByDesc('id')->first();
    }

    /** Bentuk ringkas untuk bagian dinamis prompt Designer dan Publisher. */
    public function untukPrompt(): string
    {
        $baris = ['Brand kit: '.$this->nama];

        foreach ((array) ($this->warna ?? []) as $nama => $hex) {
            $baris[] = '  warna '.$nama.': '.$hex;
        }

        if ($this->font) {
            $baris[] = '  font: '.$this->font;
        }

        if ($this->nada) {
            $baris[] = '  nada: '.$this->nada;
        }

        if ($this->catatan) {
            $baris[] = '  catatan: '.$this->catatan;
        }

        // Fakta produk SELALU ikut, kosong pun, dan selalu di bagian
        // dinamis: ia daftar yang paling sering Bayu tambah, dan menaruhnya
        // di `system_prompt` berarti setiap satu fakta baru menghanguskan
        // context cache dua karyawan (D-064).
        $baris[] = '';
        $baris[] = self::blokFakta($this->fakta);

        return implode("\n", $baris);
    }
}
