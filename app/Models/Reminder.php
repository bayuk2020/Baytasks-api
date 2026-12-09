<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tabel `reminders` sudah ada di database, tapi modelnya belum pernah dibuat --
 * padahal `Task::reminders()` sudah merujuk `Reminder::class`, jadi relasi itu
 * fatal error begitu ada yang memanggilnya. Sama persis dengan kasus
 * `Board::project()`. Berkas ini menutup lubang itu.
 *
 * PENTING, baca sebelum memakai: baris di tabel ini TIDAK mengirim apa pun.
 * `SendTaskReminders` tidak pernah membacanya; ia memindai `tasks.due_at`,
 * `tasks.reminder`, dan `tasks.reminded`. Satu-satunya penulis tabel ini sejauh
 * ini adalah TaskHandler::createInterruptionTask(), dan hasilnya tidak pernah
 * dipakai siapa pun.
 *
 * Jadi baris di sini berfungsi sebagai JEJAK, bukan pemicu. Pengiriman reminder
 * tetap milik scheduler Laravel lewat kolom-kolom di `tasks` (D-028).
 *
 * Kolomnya hanya lima: id, task_id, fire_at, channel, sent. Tidak ada
 * created_at/updated_at, karena itu $timestamps dimatikan.
 */
class Reminder extends Model
{
    protected $table = 'reminders';

    public $timestamps = false;

    protected $fillable = [
        'task_id',
        'fire_at',
        'channel',
        'sent',
    ];

    protected $casts = [
        'fire_at' => 'datetime',
        'sent' => 'boolean',
    ];

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    /** Jatuh tempo dan belum ditandai terkirim. */
    public function scopeJatuhTempo($query)
    {
        return $query->where('sent', false)
            ->where('fire_at', '<=', now());
    }
}
