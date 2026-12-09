<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Approval extends Model
{
    protected $table = 'approvals';

    protected $fillable = [
        'job_id',
        'summary',
        'payload',
        'status',
        'decided_via',
        'decided_at',
        // `resume_url` tidak lagi ditulis maupun dibaca sejak FASE 2: approval
        // hidup sebagai baris, bukan sebagai node Wait n8n yang menggantung
        // 72 jam (D-018, D-068). Kolomnya dibiarkan ada supaya tidak ada ALTER
        // yang tidak perlu.
        'resume_url',
        'expires_at',
        // FASE 2: supaya pesan Telegram bisa DIEDIT setelah keputusan datang
        // dari pintu yang lain (UI BayTasks).
        'tg_chat_id',
        'tg_message_id',
    ];

    protected $casts = [
        'payload' => 'array',
        'decided_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';

    /** Masa hidup approval sebelum ditandai expired (D-005). */
    public const JAM_KEDALUWARSA = 72;

    public function job()
    {
        return $this->belongsTo(AiJob::class, 'job_id');
    }

    /**
     * Putuskan approval secara ATOMIK. Inti dari aturan dua pintu (D-005):
     * Telegram dan UI BayTasks sama-sama memanggil ini, dan hanya yang
     * pertama tiba yang mengubah baris.
     *
     * Return TRUE kalau pemanggil inilah yang memutuskan, FALSE kalau sudah
     * diputuskan pihak lain -- pemanggil yang kalah wajib membalas
     * "sudah diputuskan via <channel>", bukan mengulang keputusannya.
     *
     * Satu UPDATE bersyarat, bukan read-then-write: dua klik yang datang di
     * milidetik yang sama tetap hanya menghasilkan satu keputusan, tanpa
     * transaksi maupun lock baris.
     *
     * Syarat `expires_at` ikut MASUK ke UPDATE yang sama (FASE 2), bukan
     * diperiksa lebih dulu di PHP. Kalau diperiksa terpisah, ada celah nyata:
     * penyapu kedaluwarsa jalan berkala, jadi tombol yang diklik 10 menit
     * setelah batas 72 jam akan menemukan baris yang masih `pending` dan
     * menyetujui aksi yang seharusnya sudah mati.
     */
    public static function putuskan(int $id, string $status, string $via): bool
    {
        $terubah = DB::table('approvals')
            ->where('id', $id)
            ->where('status', self::STATUS_PENDING)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->update([
                'status' => $status,
                'decided_via' => $via,
                'decided_at' => now(),
                'updated_at' => now(),
            ]);

        return $terubah === 1;
    }

    /**
     * Siapa yang sudah memutuskan lebih dulu, untuk disebut di balasan pintu
     * yang kalah.
     */
    public function diputuskanVia(): ?string
    {
        return $this->decided_via;
    }

    public function scopeKedaluwarsa($query)
    {
        return $query->where('status', self::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());
    }
}
