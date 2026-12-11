<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Brand: identitas yang jarang berubah (FASE 4, katalog dua tingkat).
 *
 * Yang ada di sini sengaja TIDAK memuat satu pun fakta produk. Brand kit
 * tunggal yang lama punya kolom `catatan` bebas, dan ke situlah kalimat
 * "Yang dijual: bahan adem, jahitan kuat, warna tidak cepat turun" ditulis
 * -- lalu ikut ke prompt sebagai bagian brand, bukan sebagai klaim yang
 * perlu data. Di sini tidak ada kolom yang bisa dipakai begitu: fakta hanya
 * hidup di `ai_products.fakta`.
 */
class AiBrand extends Model
{
    protected $table = 'ai_brands';

    protected $fillable = [
        'nama',
        'slug',
        'akun_sosmed',
        'gaya_bahasa',
        'warna',
        'font',
        'contoh_caption',
        'larangan',
        'is_active',
    ];

    protected $casts = [
        'akun_sosmed' => 'array',
        'warna' => 'array',
        'contoh_caption' => 'array',
        'larangan' => 'array',
        'is_active' => 'boolean',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(AiProduct::class, 'brand_id');
    }

    /**
     * Bagian brand untuk prompt. Tanpa fakta, tanpa klaim.
     */
    public function untukPrompt(): string
    {
        $b = ['BRAND: '.$this->nama];

        foreach ((array) ($this->warna ?? []) as $nama => $hex) {
            $b[] = '  warna '.$nama.': '.$hex;
        }

        if ($this->font) {
            $b[] = '  font: '.$this->font;
        }

        if ($this->gaya_bahasa) {
            $b[] = '  gaya bahasa: '.$this->gaya_bahasa;
        }

        foreach ((array) ($this->akun_sosmed ?? []) as $platform => $akun) {
            $b[] = '  akun '.$platform.': '.$akun;
        }

        $contoh = self::daftarBersih($this->contoh_caption);

        if ($contoh !== []) {
            $b[] = '  contoh caption yang dianggap benar:';

            foreach ($contoh as $c) {
                $b[] = '    - '.$c;
            }
        }

        $larangan = self::daftarBersih($this->larangan);

        if ($larangan !== []) {
            $b[] = '  JANGAN:';

            foreach ($larangan as $l) {
                $b[] = '    - '.$l;
            }
        }

        return implode("\n", $b);
    }

    public static function aktif(): ?self
    {
        return static::where('is_active', true)->orderBy('id')->first();
    }

    /** @return list<string> */
    public static function daftarBersih(mixed $nilai): array
    {
        $keluar = [];

        foreach ((array) ($nilai ?? []) as $v) {
            $v = trim((string) $v);

            if ($v !== '') {
                $keluar[] = $v;
            }
        }

        return $keluar;
    }
}
