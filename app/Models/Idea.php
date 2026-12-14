<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Idea extends Model
{
    protected $table = 'ideas';

    protected $fillable = [
        'text',
        'category',
        'project_id',
        'score_impact',
        'score_effort',
        'next_action',
        'status',
    ];

    protected $casts = [
        'score_impact' => 'integer',
        'score_effort' => 'integer',
    ];

    public const STATUS_NEW = 'new';
    public const STATUS_TRIAGED = 'triaged';
    public const STATUS_DOING = 'doing';
    public const STATUS_DONE = 'done';
    public const STATUS_DROPPED = 'dropped';

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    /** Gambar dan tautan milik ide ini (tabel sendiri, D-075). */
    public function lampiran()
    {
        return $this->hasMany(IdeaLampiran::class, 'idea_id')->orderBy('urutan');
    }

    /** Belum dinilai analis-ide (Fase 2). */
    public function scopeBelumDinilai($query)
    {
        return $query->whereNull('score_impact');
    }
}
