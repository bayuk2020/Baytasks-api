<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Route yang isinya TIDAK boleh disentuh sama sekali.
     *
     * `api/n8n/private` menerima pesan berawalan `/pribadi`, yang menurut
     * aturan keras #8 disimpan **apa adanya**. Tanpa pengecualian ini,
     * TrimStrings memangkas spasi dan baris kosong di ujung pesan sebelum
     * controller melihatnya -- jadi "apa adanya" tidak benar, dan tidak ada
     * error apa pun yang memberi tahu.
     *
     * Ketahuan dari uji `test_pribadi_tersimpan_byte_per_byte`, bukan dari
     * membaca kode.
     *
     * Dikecualikan per PATH, bukan per nama field: menambahkan 'text' ke
     * `$except` akan mematikan trim untuk SEMUA route yang punya field `text`,
     * termasuk route lama yang sudah jalan.
     *
     * @var array<int, string>
     */
    protected $kecualiPath = [
        'api/n8n/private',
    ];

    public function handle($request, Closure $next)
    {
        if ($request->is(...$this->kecualiPath)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
