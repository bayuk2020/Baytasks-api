<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Board extends Model
{
    protected $table =
        'boards';

    protected static function booted(): void
    {
        static::deleting(fn (Board $board) => abort_if($board->tasks()
            ->where(fn ($q) => $q->whereNotNull('muse_status')->orWhereNotNull('assignee'))->exists(), 409));
    }

    protected $fillable = [

        'project_id',

        'name',
        'emoji',

        'position',
    ];

    // =========================
    // PROJECT
    // =========================

    public function project()
    {
        return $this->belongsTo(
            Project::class
        );
    }

    // =========================
    // TASKS
    // =========================

    public function tasks()
    {
        return $this->hasMany(
            Task::class
        );
    }
}
