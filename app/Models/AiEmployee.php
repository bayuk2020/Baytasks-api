<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Profil Karyawan AI. Dibaca n8n setiap kali workflow jalan (D-004), jadi
 * prompt dan model bisa diganti dari UI BayTasks tanpa membuka editor n8n.
 */
class AiEmployee extends Model
{
    protected $table = 'ai_employees';

    protected $fillable = [
        'code',
        'name',
        'role',
        'system_prompt',
        'model_primary',
        'model_fallback',
        // FASE 1: rantai model, thinking, dan batas waktu per karyawan —
        // disimpan di sini, bukan di-hardcode (perintah induk).
        'model_settings',
        'tools',
        'requires_approval',
        'is_active',
        'daily_job_limit',
    ];

    protected $casts = [
        'tools' => 'array',
        'model_settings' => 'array',
        'requires_approval' => 'boolean',
        'is_active' => 'boolean',
        'daily_job_limit' => 'integer',
    ];

    // =========================
    // JOBS
    // =========================

    public function jobs()
    {
        return $this->hasMany(AiJob::class, 'employee_id');
    }

    /**
     * Jumlah job hari ini -- dipakai kartu karyawan di halaman "Kantor AI" dan
     * pengaman `daily_job_limit`. Memakai zona Asia/Jakarta, bukan UTC, supaya
     * "hari ini" berarti hari yang sama dengan yang Bayu lihat.
     */
    public function jobsToday(): int
    {
        return $this->jobs()
            ->whereDate('created_at', now('Asia/Jakarta')->toDateString())
            ->count();
    }

    public function limitTercapai(): bool
    {
        return $this->jobsToday() >= $this->daily_job_limit;
    }
}
