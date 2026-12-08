<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Catatan "notifikasi ini sudah dikirim hari ini".
 *
 * Ada supaya "kirim notifikasi SEKALI" benar-benar sekali, dan tetap sekali
 * walau service di-restart atau ada dua proses sekaligus. Yang menjaganya
 * bukan kode di sini, tapi unique (code, tanggal) di database: proses kedua
 * kena duplicate key, lalu tahu dirinya kalah.
 */
class AiNotice extends Model
{
    protected $table = 'ai_notices';

    protected $fillable = ['code', 'tanggal', 'detail'];

    protected $casts = ['detail' => 'array'];

    public const BUDGET_HABIS = 'budget_habis';
    public const SALDO_RENDAH = 'saldo_rendah';

    /**
     * Klaim hak kirim untuk satu kode pada satu hari.
     *
     * Mengembalikan true hanya pada pemanggil PERTAMA hari itu. Dipakai
     * sebagai: `if (AiNotice::klaim(...)) { kirim(); }`
     */
    public static function klaim(string $code, array $detail = [], ?string $tanggal = null): bool
    {
        $tanggal ??= now()->format('Y-m-d');

        try {
            static::create(['code' => $code, 'tanggal' => $tanggal, 'detail' => $detail]);

            return true;
        } catch (\Illuminate\Database\QueryException $e) {
            // 23000 = integrity constraint violation. Itu justru hasil yang
            // benar di sini: berarti sudah ada yang mengirim hari ini.
            if ($e->getCode() === '23000') {
                return false;
            }

            throw $e;
        }
    }
}
