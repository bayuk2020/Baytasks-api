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
        'is_active',
    ];

    protected $casts = [
        'warna' => 'array',
        'is_active' => 'boolean',
    ];

    public static function aktif(): ?self
    {
        return static::where('is_active', true)->orderByDesc('id')->first();
    }

    /** Bentuk ringkas untuk bagian dinamis prompt Designer. */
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

        return implode("\n", $baris);
    }
}
