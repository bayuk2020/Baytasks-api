<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu tujuan yang Bayu serahkan ke CEO (FASE 3).
 *
 * Bedanya dengan `AiJob`: job adalah satu pekerjaan sekali jalan, tujuan
 * adalah pekerjaan yang DIPANTAU sampai selesai -- direncanakan, dikirim,
 * dilihat hasilnya, dinilai, mungkin direncanakan ulang. Itulah kenapa ada
 * `putaran`, dan kenapa pagarnya ada di kolom, bukan di prompt.
 */
class AiGoal extends Model
{
    protected $table = 'ai_goals';

    protected $fillable = [
        'employee_id',
        // Produk tujuan ini, kalau sudah ditentukan. Harus ada di sini, bukan
        // hanya di migrasi: tanpa baris ini Eloquent membuang nilainya
        // diam-diam (D-072).
        'product_id',
        'tujuan',
        'status',
        'putaran',
        'maks_putaran',
        'source',
        'chat_id',
        'penilaian',
        'error',
        'scheduled_at',
        'selesai_at',
    ];

    protected $casts = [
        'penilaian' => 'array',
        'scheduled_at' => 'datetime',
        'selesai_at' => 'datetime',
        'putaran' => 'integer',
        'maks_putaran' => 'integer',
    ];

    /** Baru masuk, belum pernah direncanakan. */
    public const STATUS_BARU = 'baru';

    /** Sedang dipikirkan CEO sekarang. Diklaim atomik, satu proses saja. */
    public const STATUS_MERENCANAKAN = 'merencanakan';

    /** Rencana sudah ada, langkah-langkahnya sedang berjalan. */
    public const STATUS_JALAN = 'jalan';

    /** CEO menilai tujuannya tercapai. */
    public const STATUS_SELESAI = 'selesai';

    /** CEO menilai tujuannya TIDAK tercapai, dan tidak ada putaran lagi. */
    public const STATUS_BERHENTI = 'berhenti';

    /** Gagal teknis: model tidak menjawab, rencananya tidak sah, dll. */
    public const STATUS_GAGAL = 'gagal';

    public const SEMUA_STATUS = [
        self::STATUS_BARU,
        self::STATUS_MERENCANAKAN,
        self::STATUS_JALAN,
        self::STATUS_SELESAI,
        self::STATUS_BERHENTI,
        self::STATUS_GAGAL,
    ];

    public const STATUS_TERBUKA = [
        self::STATUS_BARU,
        self::STATUS_MERENCANAKAN,
        self::STATUS_JALAN,
    ];

    /**
     * Maksimal langkah per tujuan, dari perintah induk.
     *
     * Dipaksakan di pintu keluar, bukan diminta di prompt: prompt bisa
     * diabaikan model, pintu tidak bisa. Pelajaran yang sama dengan Alat
     * di FASE 2.
     */
    public const MAKS_LANGKAH = 7;

    public function employee()
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }

    public function steps()
    {
        return $this->hasMany(AiGoalStep::class, 'goal_id')->orderBy('urutan');
    }

    public function terbuka(): bool
    {
        return in_array($this->status, self::STATUS_TERBUKA, true);
    }

    /** Masih boleh satu putaran lagi? */
    public function bolehPutaranLagi(): bool
    {
        return $this->putaran < $this->maks_putaran;
    }
}
