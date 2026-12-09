<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu langkah rencana CEO.
 *
 * Sengaja BUKAN `ai_jobs`: Designer dan Publisher baru ada di FASE 4, jadi
 * langkah untuk mereka harus bisa menunggu tanpa ikut dihitung sebagai
 * pekerjaan macet dan tanpa disapu `Dispatcher::sapuJob` di 72 jam. Begitu
 * karyawannya aktif, langkah ini melahirkan satu `ai_jobs` dan menyimpan
 * id-nya di `job_id`.
 */
class AiGoalStep extends Model
{
    protected $table = 'ai_goal_steps';

    protected $fillable = [
        'goal_id',
        'employee_id',
        'untuk_code',
        'urutan',
        'pesan',
        'status',
        'alasan',
        'job_id',
    ];

    protected $casts = [
        'urutan' => 'integer',
    ];

    /** Belum bisa dikirim: karyawannya nonaktif, atau barisnya belum ada. */
    public const STATUS_MENUNGGU = 'menunggu';

    /** Sudah jadi `ai_jobs`. */
    public const STATUS_DIKIRIM = 'dikirim';

    public const STATUS_SELESAI = 'selesai';

    public const STATUS_GAGAL = 'gagal';

    /** Tidak akan pernah dikirim: kode karyawan tidak sah, dll. */
    public const STATUS_DITOLAK = 'ditolak';

    public const SEMUA_STATUS = [
        self::STATUS_MENUNGGU,
        self::STATUS_DIKIRIM,
        self::STATUS_SELESAI,
        self::STATUS_GAGAL,
        self::STATUS_DITOLAK,
    ];

    public function goal()
    {
        return $this->belongsTo(AiGoal::class, 'goal_id');
    }

    public function employee()
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }

    public function job()
    {
        return $this->belongsTo(AiJob::class, 'job_id');
    }
}
