<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    use HasFactory;

    protected $hidden = ['muse_work', 'muse_status', 'assignee'];

    protected static function booted(): void
    {
        // Muse writes are authorized under a row lock and saved quietly.
        static::updating(function (Task $task) {
            if ($task->getOriginal('muse_status') !== null || $task->getOriginal('assignee') !== null) {
                abort_if(array_diff(array_keys($task->getDirty()), ['position', 'updated_at', 'reminded']), 409,
                    'Kelola tugas ini melalui Kantor AI.');
            }
        });
        static::deleting(fn (Task $task) => abort_if($task->muse_status !== null || $task->assignee !== null, 409));
    }

    // =========================
    // TABLE
    // =========================
    protected $table = 'tasks';

    // =========================
    // MASS ASSIGNMENT
    // =========================
    protected $fillable = [
        'board_id',
        'user_id',
        'title',
        'description',
        'notes',
        'column_key',
        'priority',
        'tags',
        'due_at',
        'reminder',
        'recurring',
        'position',
        'completed_at',
        'reminded',
        'hidden',
    ];

    // =========================
    // CASTS
    // =========================
    protected $casts = [
        'muse_work' => 'array',
        'tags' => 'array',
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'reminded' => 'boolean',
        'hidden' => 'boolean',
    ];

    // =========================
    // DEFAULT VALUES
    // =========================
    protected $attributes = [
        'column_key' => 'todo',
        'priority' => 'med',
        'recurring' => 'none',
        'position' => 0,
        'reminded' => false,
    ];

    // =========================
    // RELATIONS
    // =========================
    public function subtasks()
    {
        return $this->hasMany(Subtask::class)->orderBy('position', 'asc');
    }

    public function board()
    {
        return $this->belongsTo(Board::class);
    }

    public function attachments()
    {
        return $this->hasMany(Attachment::class);
    }

    public function reminders()
    {
        return $this->hasMany(Reminder::class);
    }

    public function activityLogs()
    {
        return $this->hasMany(ActivityLog::class);
    }

    public function milestone()
    {
        return $this->belongsTo(Milestone::class);
    }
}
