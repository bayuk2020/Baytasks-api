<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ingatan jangka pendek satu karyawan: riwayat pesan per chat (FASE 2).
 *
 * Isi pesan di sini adalah DATA, bukan instruksi (aturan keras #7). Yang
 * menyusunnya menjadi prompt adalah `Ingatan`, dan hanya ke bagian DINAMIS
 * prompt — kalau riwayat ikut ke `system_prompt`, prefix statisnya berubah
 * tiap panggilan dan seluruh context cache hangus.
 */
class AiMessage extends Model
{
    protected $table = 'ai_messages';

    protected $fillable = [
        'employee_id',
        'channel',
        'chat_key',
        'role',
        'text',
        'job_id',
    ];

    public const ROLE_BAYU = 'user';
    public const ROLE_KARYAWAN = 'assistant';

    public const CHANNEL_TELEGRAM = 'telegram';
    public const CHANNEL_WEB = 'web';

    /** Berapa pesan terakhir yang ikut ke prompt (perintah induk: 20). */
    public const BATAS_RIWAYAT = 20;

    public function employee()
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }

    public function job()
    {
        return $this->belongsTo(AiJob::class, 'job_id');
    }
}
