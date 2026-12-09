<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiJob extends Model
{
    protected $table = 'ai_jobs';

    protected $fillable = [
        'employee_id',
        'project_id',
        // FASE 2: serah terima antar karyawan. Job anak menunjuk job induknya.
        'parent_job_id',
        'source',
        'input',
        'status',
        // FASE 2: dispatcher. `scheduled_at` kosong = boleh jalan sekarang;
        // terisi = tunggu sampai lewat (dipakai untuk jam off-peak DeepSeek).
        'scheduled_at',
        'dispatch_count',
        'output',
        'model_used',
        // FASE 1: provider yang akhirnya menjawab, pecahan token cache, biaya,
        // tarif saat dipanggil, dan berapa entri rantai yang dicoba.
        'provider_used',
        'tokens_in',
        'tokens_cache_hit',
        'tokens_cache_miss',
        'tokens_out',
        'cost_usd',
        'tarif',
        'percobaan',
        'durasi_ms',
        'n8n_execution_id',
        // Kunci anti-dobel pesan masuk, unique di database (D-046). Untuk
        // Telegram isinya `tg-<bot_id>-<update_id>`.
        'dedupe_key',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'input' => 'array',
        'output' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'scheduled_at' => 'datetime',
        // string, bukan float: decimal(12,8) dibaca sebagai string supaya
        // penjumlahan budget harian tidak kehilangan digit terakhir. Yang
        // menjumlahkan adalah SUM() di MySQL, bukan PHP.
        'cost_usd' => 'string',
    ];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';

    /**
     * Menunggu JAWABAN Bayu atas pertanyaan tanya-balik -- bukan izin.
     *
     * Dipisahkan dari `waiting_approval` di D-063. Sebelum itu keduanya satu
     * status, jadi sapaan yang tidak terbaca ("halo") duduk di antrian yang
     * sama dengan permintaan kirim WhatsApp, dan inbox approval Langkah 7
     * akan ikut menampilkannya.
     */
    public const STATUS_WAITING_INPUT = 'waiting_input';

    /** Menunggu IZIN Bayu untuk aksi keluar (kirim WA, posting). */
    public const STATUS_WAITING_APPROVAL = 'waiting_approval';

    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';

    /**
     * Ditutup tanpa hasil dan tanpa kegagalan: Bayu menekan "Bukan apa-apa",
     * atau pertanyaannya tidak pernah dijawab sampai 24 jam (D-063).
     * Dibedakan dari `failed` supaya angka kegagalan tetap berarti.
     */
    public const STATUS_CANCELLED = 'cancelled';

    /** Semua status yang sah. Satu sumber untuk validasi di JobController. */
    public const SEMUA_STATUS = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_WAITING_INPUT,
        self::STATUS_WAITING_APPROVAL,
        self::STATUS_DONE,
        self::STATUS_FAILED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    /** Status yang artinya job masih berjalan atau belum tersentuh. */
    public const STATUS_TERBUKA = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_WAITING_INPUT,
        self::STATUS_WAITING_APPROVAL,
    ];

    /** Status yang artinya job sudah tidak akan berubah lagi. */
    public const STATUS_SELESAI = [
        self::STATUS_DONE,
        self::STATUS_FAILED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    /** Batas kedaluwarsa pertanyaan tanya-balik, dalam jam (D-063). */
    public const KEDALUWARSA_WAITING_INPUT_JAM = 24;

    public function employee()
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function approvals()
    {
        return $this->hasMany(Approval::class, 'job_id');
    }

    /**
     * Job `queued` yang macet: dibuat lebih dari $menit lalu dan belum pernah
     * dijalankan. Inilah yang dipungut cron 5 menit saat n8n baru hidup lagi
     * setelah mati.
     */
    public function scopeMacet($query, int $menit = 5)
    {
        return $query->where('status', self::STATUS_QUEUED)
            ->where('created_at', '<=', now()->subMinutes($menit));
    }

    /**
     * Pertanyaan tanya-balik yang tidak pernah dijawab (D-063).
     *
     * `created_at`, bukan `updated_at`: pertanyaannya dikirim beberapa detik
     * setelah job dibuat, jadi dua-duanya hampir sama -- tapi `updated_at`
     * ikut berubah setiap kali job disentuh, dan itu membuat batas 24 jam
     * bisa mundur sendiri tanpa Bayu melakukan apa pun.
     */
    public function scopeTanyaBalikKedaluwarsa($query, ?int $jam = null)
    {
        return $query->where('status', self::STATUS_WAITING_INPUT)
            ->where('created_at', '<=', now()->subHours($jam ?? self::KEDALUWARSA_WAITING_INPUT_JAM));
    }
}
