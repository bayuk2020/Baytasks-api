<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu konten, dari desain sampai terkirim (FASE 4).
 *
 * Satu baris menempuh seluruh jalur: Designer mengisi `html` dan
 * `gambar_path`, Publisher mengisi `caption` dan `jadwal_at`, approval
 * mengubah `status`, pengiriman paket mengisi `terkirim_at`.
 */
class AiContent extends Model
{
    protected $table = 'ai_contents';

    protected $fillable = [
        'goal_id',
        'step_id',
        'job_id',
        'employee_id',
        // Tanpa baris ini Eloquent membuang `product_id` DIAM-DIAM di
        // create() dan update(). Terukur: konten #27 lahir dengan
        // product_id NULL walaupun produknya sudah ditentukan dengan benar
        // (D-072).
        'product_id',
        'judul',
        'konsep',
        'html',
        'gambar_path',
        'gambar_bytes',
        'gambar_lebar',
        'gambar_tinggi',
        'render_ms',
        'caption',
        'hashtag',
        'jadwal_at',
        'status',
        'approval_id',
        'alasan',
        'terkirim_at',
    ];

    protected $casts = [
        'caption' => 'array',
        'hashtag' => 'array',
        'jadwal_at' => 'datetime',
        'terkirim_at' => 'datetime',
    ];

    /** Desain sudah ada, caption belum. */
    public const STATUS_DRAF = 'draf';

    /** Caption sudah ada, menunggu izin Bayu untuk diterbitkan. */
    public const STATUS_MENUNGGU = 'menunggu';

    /** Disetujui dan paketnya sudah dikirim. */
    public const STATUS_TERKIRIM = 'terkirim';

    public const STATUS_DITOLAK = 'ditolak';

    /** 72 jam lewat tanpa keputusan. */
    public const STATUS_KEDALUWARSA = 'kedaluwarsa';

    /** Render gagal, atau Publisher tidak bisa menyusun caption. */
    public const STATUS_GAGAL = 'gagal';

    public const SEMUA_STATUS = [
        self::STATUS_DRAF,
        self::STATUS_MENUNGGU,
        self::STATUS_TERKIRIM,
        self::STATUS_DITOLAK,
        self::STATUS_KEDALUWARSA,
        self::STATUS_GAGAL,
    ];

    public function goal()
    {
        return $this->belongsTo(AiGoal::class, 'goal_id');
    }

    public function job()
    {
        return $this->belongsTo(AiJob::class, 'job_id');
    }

    public function employee()
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }

    public function approval()
    {
        return $this->belongsTo(Approval::class, 'approval_id');
    }

    /** Gambarnya ada dan berkasnya masih di tempat? */
    public function punyaGambar(): bool
    {
        return $this->gambar_path !== null && is_file((string) $this->gambar_path);
    }
}
