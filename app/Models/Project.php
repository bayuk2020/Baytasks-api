<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tabel `projects` sudah ada di database sejak lama (dirujuk FK
 * `boards.project_id`), tapi model-nya belum pernah dibuat -- sehingga
 * `Board::project()` akan fatal error "Class App\Models\Project not found"
 * begitu ada yang memanggilnya. Berkas ini menutup lubang itu.
 *
 * Label project Kantor AI (P1-P9, UNIMUS, BISNIS, PRIBADI) disimpan di kolom
 * `name` apa adanya, karena tabel ini TIDAK punya kolom `code` dan menambahnya
 * berarti ALTER, yang dilarang D-026. Lihat D-030.
 */
class Project extends Model
{
    protected $table = 'projects';

    protected $fillable = [
        'user_id',
        'name',
        'emoji',
    ];

    // =========================
    // BOARDS
    // =========================

    public function boards()
    {
        return $this->hasMany(Board::class);
    }

    // =========================
    // KANTOR AI
    // =========================

    public function aiJobs()
    {
        return $this->hasMany(AiJob::class);
    }

    public function ideas()
    {
        return $this->hasMany(Idea::class);
    }

    /**
     * Cari project dari kode yang dikirim n8n (`project_code` di output
     * Sekretaris). Pencocokan PERSIS pada `name`, tidak ada parsing awalan --
     * seeder menulis `name` sama dengan kodenya justru supaya begitu.
     */
    public static function byCode(?string $code): ?self
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        return static::where('name', strtoupper(trim($code)))->first();
    }
}
