<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Produk: satu barang yang dijual, dan satu-satunya sumber fakta (FASE 4).
 *
 * `fakta` di sini adalah SATU-SATUNYA daftar klaim yang boleh ditulis
 * Designer dan Publisher (D-071, diperketat D-072). Kosong berarti tidak
 * ada klaim yang boleh ditulis -- bukan berarti karyawan boleh mengisi
 * kekosongan itu sendiri.
 */
class AiProduct extends Model
{
    protected $table = 'ai_products';

    protected $fillable = [
        'brand_id',
        'nama',
        'slug',
        'kategori',
        'fakta',
        'harga',
        'target',
        'cta',
        'alias',
        'is_active',
    ];

    protected $casts = [
        'fakta' => 'array',
        'alias' => 'array',
        'is_active' => 'boolean',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(AiBrand::class, 'brand_id');
    }

    /** @return list<string> */
    public function faktaBersih(): array
    {
        return AiBrand::daftarBersih($this->fakta);
    }

    /** @return list<string> */
    public function aliasBersih(): array
    {
        return AiBrand::daftarBersih($this->alias);
    }

    /**
     * Blok fakta untuk prompt.
     *
     * Kosong TIDAK berarti bagian ini dihilangkan. Justru sebaliknya: kalau
     * tidak ada satu fakta pun, karyawan harus diberi tahu bahwa memang
     * tidak ada, supaya ia menulis kalimat tanpa klaim -- bukan mengisi
     * sendiri kekosongan itu dengan "warna tidak luntur".
     *
     * @param  array<int, string>|null  $fakta
     */
    public static function blokFakta(?array $fakta): string
    {
        $bersih = AiBrand::daftarBersih($fakta);

        if ($bersih === []) {
            return "FAKTA PRODUK: KOSONG.\n"
                ."Tidak ada satu fakta pun yang terdaftar, jadi kamu TIDAK BOLEH\n"
                ."menulis klaim apa pun tentang produk ini. Tulis kalimatnya tanpa\n"
                .'klaim.';
        }

        $baris = array_map(fn (string $f) => '  - '.$f, $bersih);

        return "FAKTA PRODUK (satu-satunya klaim yang boleh kamu tulis, apa adanya):\n"
            .implode("\n", $baris);
    }

    /** Bagian produk untuk prompt: apa yang dijual, dan faktanya. */
    public function untukPrompt(): string
    {
        $b = ['PRODUK YANG DIPROMOSIKAN: '.$this->nama];

        if ($this->kategori) {
            $b[] = '  kategori: '.$this->kategori;
        }

        if ($this->harga) {
            $b[] = '  harga: '.$this->harga;
        }

        if ($this->target) {
            $b[] = '  pembelinya: '.$this->target;
        }

        if ($this->cta) {
            $b[] = '  ajakan: '.$this->cta;
        }

        $b[] = '';
        $b[] = self::blokFakta($this->fakta);

        return implode("\n", $b);
    }

    /** Produk aktif, urut nama — dipakai tombol "produk mana?" dan halaman Katalog. */
    public static function aktifSemua()
    {
        return static::where('is_active', true)->orderBy('nama')->get();
    }
}
