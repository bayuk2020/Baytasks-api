<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu pengingat yang dikerjakan agen (D-073 BAGIAN 3).
 *
 * Bedanya dengan `reminders` lama: baris ini punya riwayat. Berapa kali
 * sudah diingatkan, kalimat terakhir yang dipakai (supaya ulangannya tidak
 * sama persis), dan bot mana yang mengirimnya. `reminders` lama hanya punya
 * `sent` boolean -- dan ternyata tidak ada satu pun kode yang membacanya.
 */
class AiReminder extends Model
{
    protected $table = 'ai_reminders';

    /** Batas ulangan. Sesudah ini reminder menyerah dan masuk rekap pagi. */
    public const MAKS_INGAT = 4;

    /** Jeda antar ulangan. */
    public const JEDA_MENIT = 15;

    /** Lama tunda saat Bayu menekan "Tunda 10 menit". */
    public const TUNDA_MENIT = 10;

    public const STATUS_MENUNGGU = 'menunggu';
    public const STATUS_SELESAI = 'selesai';
    public const STATUS_BATAL = 'batal';
    public const STATUS_MENYERAH = 'menyerah';

    protected $fillable = [
        'task_id',
        'bot',
        'chat_id',
        'kirim_ke',
        'sudah_diingatkan',
        'message_id_terakhir',
        'kalimat_terakhir',
        'status',
        'dijawab_pada',
    ];

    protected $casts = [
        'kirim_ke' => 'datetime',
        'dijawab_pada' => 'datetime',
        'sudah_diingatkan' => 'integer',
        'message_id_terakhir' => 'integer',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public function masihMenunggu(): bool
    {
        return $this->status === self::STATUS_MENUNGGU;
    }

    /** Ingatan terakhir sudah dipakai: tidak ada ulangan lagi sesudah ini. */
    public function ulanganHabis(): bool
    {
        return $this->sudah_diingatkan >= self::MAKS_INGAT;
    }
}
