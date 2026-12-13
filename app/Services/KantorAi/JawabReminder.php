<?php

namespace App\Services\KantorAi;

use App\Models\AiReminder;
use App\Models\Task;
use App\Support\WaktuKantorAi;

/**
 * Satu tempat untuk menjawab tombol reminder (D-073).
 *
 * Dua bot memakai ini: Sekretaris lewat `Gerbang::callbackReminder`, dan
 * @baytasks_bot lewat `TelegramHandler`. Logikanya TIDAK ditulis dua kali --
 * kalau ditulis dua kali, cepat atau lambat satu bot menandai tugas selesai
 * dan yang lain tidak, dan tidak ada yang tahu versi mana yang benar.
 *
 * Aturan keras yang dijaga di sini:
 *
 * - Hanya baris yang masih `menunggu` (atau `menyerah`, yang masih boleh
 *   dijawab terlambat) yang berubah. Tombol dari pesan lama tidak boleh
 *   menyelesaikan ulang tugas yang sementara itu sengaja dibuka lagi.
 * - "Sudah" berarti PEKERJAANNYA selesai, bukan pengingatnya mati: papan
 *   ikut berubah.
 */
class JawabReminder
{
    /**
     * @return array{ok: bool, singkat: string, mode: string, reminder: ?AiReminder, task_id: ?int}
     */
    public function jawab(int $reminderId, string $mode): array
    {
        $r = AiReminder::find($reminderId);

        if (! $r) {
            return ['ok' => false, 'singkat' => 'Pengingat itu sudah tidak ada.', 'mode' => $mode, 'reminder' => null, 'task_id' => null];
        }

        if (! $r->masihMenunggu() && $r->status !== AiReminder::STATUS_MENYERAH) {
            return ['ok' => false, 'singkat' => 'Sudah dijawab sebelumnya.', 'mode' => $mode, 'reminder' => $r, 'task_id' => $r->task_id];
        }

        $sekarang = WaktuKantorAi::sekarang();
        $task = $r->task;

        if ($mode === 'tunda') {
            $r->update([
                'status' => AiReminder::STATUS_MENUNGGU,
                'kirim_ke' => $sekarang->copy()->addMinutes(AiReminder::TUNDA_MENIT),
            ]);

            return ['ok' => true, 'singkat' => 'Ditunda '.AiReminder::TUNDA_MENIT.' menit.', 'mode' => $mode, 'reminder' => $r, 'task_id' => $r->task_id];
        }

        if ($mode === 'batal') {
            $r->update(['status' => AiReminder::STATUS_BATAL, 'dijawab_pada' => $sekarang]);

            return ['ok' => true, 'singkat' => 'Dibatalkan.', 'mode' => $mode, 'reminder' => $r, 'task_id' => $r->task_id];
        }

        $r->update(['status' => AiReminder::STATUS_SELESAI, 'dijawab_pada' => $sekarang]);

        if ($task instanceof Task && $task->completed_at === null) {
            $task->update([
                'completed_at' => $sekarang,
                'column_key' => 'done',
                'reminded' => true,
            ]);
        }

        return ['ok' => true, 'singkat' => 'Selesai, ditandai di papan.', 'mode' => $mode, 'reminder' => $r, 'task_id' => $r->task_id];
    }
}
