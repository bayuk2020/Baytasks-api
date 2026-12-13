<?php

namespace App\Services\KantorAi;

use App\Models\AiReminder;
use App\Models\Idea;
use App\Models\Memory;
use App\Models\Project;
use App\Models\Reminder;
use App\Models\Task;
use App\Support\WaktuKantorAi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Tempat keluaran karyawan mendarat: tugas, reminder, ide, pesan /pribadi.
 *
 * Dipindahkan apa adanya dari `N8n\CaptureController` di FASE 2, karena
 * sekarang ada DUA pemanggil: endpoint `/api/n8n/tasks` dan sejenisnya (yang
 * dipakai eval dan jalur lama), dan gerbang Telegram generik yang menyimpan
 * hasilnya sendiri tanpa perjalanan HTTP bolak-balik lewat n8n. Kalau
 * logikanya tetap di controller, yang kedua harus menyalinnya — dan dua
 * salinan aturan `due_at`/`recurrence`/`project_code` pasti berbeda suatu
 * hari.
 *
 * Semua memakai TABEL YANG SUDAH ADA (`tasks`, `reminders`, `ideas`,
 * `memories`) supaya BayTasks tetap satu-satunya sumber data (D-002).
 *
 * Yang TIDAK berubah waktu dipindah: bentuk balasan, pesan kesalahan, dan
 * ValidationException-nya. `N8nTaskReminderTest` dan `N8nIdeaPrivateTest`
 * memeriksa semuanya lewat HTTP, jadi pemindahan ini terbukti setara.
 */
class Penangkap
{
    /** Kode project yang sah, sesuai eval/README.md dan D-013. */
    public const KODE_PROJECT = [
        'P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'P7', 'P8', 'P9',
        'UNIMUS', 'BISNIS', 'PRIBADI',
    ];

    /**
     * type=tugas. Pekerjaan yang harus diselesaikan, boleh punya tenggat.
     *
     * `reminder` dibiarkan null kecuali diminta: tugas dengan tenggat tidak
     * otomatis membunyikan Telegram. Yang membunyikan adalah reminder().
     */
    public function task(array $data): array
    {
        [$due, $recurring] = $this->waktuDanRecurrence($data);

        $task = Task::create([
            'board_id' => $data['board_id'] ?? (int) config('services.n8n.board_id', 1),
            // Aplikasi ini satu pengguna; 1 mengikuti pola TaskController@store
            // dan RecurringTaskService.
            'user_id' => 1,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'column_key' => 'todo',
            'priority' => $data['priority'] ?? 'med',
            'tags' => $this->tags($data['project_code'] ?? null),
            'due_at' => WaktuKantorAi::untukDatabase($due),
            'reminder' => $data['reminder'] ?? null,
            'recurring' => $recurring,
            'position' => 0,
            'reminded' => false,
        ]);

        // TUGAS DENGAN JAM IKUT DIINGATKAN (D-073 BAGIAN 3).
        //
        // Sebelum ini "follow up customer jersey besok jam 10" tersimpan
        // dengan due_at jam 10 dan tidak ada yang pernah berbunyi: kolom
        // `reminder` null, dan `tasks.due_at` saja tidak cukup. Terukur 13
        // Des 2026 pada task #433.
        //
        // Syaratnya JAM yang disebut, bukan sekadar tanggal: tugas "hari
        // Sabtu" tanpa jam akan jatuh di 00.00, dan pengingat tengah malam
        // untuk pekerjaan siang bukan pengingat, itu gangguan. Tanggal tanpa
        // jam tetap muncul di papan dan di rekap pagi.
        $adaJam = str_contains((string) ($data['due_at'] ?? ''), 'T');

        if ($due !== null && $adaJam && $due->gte(WaktuKantorAi::sekarang()->subMinute())) {
            AiReminder::create([
                'task_id' => $task->id,
                'bot' => $data['bot'] ?? 'sekretaris',
                'chat_id' => $data['chat_id'] ?? null,
                'kirim_ke' => WaktuKantorAi::untukDatabase($due),
                'status' => AiReminder::STATUS_MENUNGGU,
            ]);
        }

        return [
            'success' => true,
            'type' => 'tugas',
            'task' => $this->bentukTask($task),
        ];
    }

    /**
     * type=reminder. Notifikasi pada jam tertentu: rapat, bayar, bawa barang.
     *
     * Dibuat sebagai baris `tasks` dengan `due_at` dan `reminder` terisi,
     * BUKAN hanya baris `reminders` -- karena `SendTaskReminders` tidak pernah
     * membaca tabel `reminders`, ia memindai kolom-kolom di `tasks`. Baris
     * `reminders` tetap ditulis sebagai jejak. Nol perubahan pada kode
     * scheduler (D-028).
     */
    public function reminder(array $data): array
    {
        [$due, $recurring] = $this->waktuDanRecurrence($data);

        if ($due === null) {
            throw ValidationException::withMessages([
                'due_at' => 'due_at wajib berisi waktu yang bisa dibaca untuk reminder.',
            ]);
        }

        // Waktu yang sudah lewat tidak akan pernah dipungut SendTaskReminders
        // (syaratnya `$diff >= -60` detik), jadi lebih baik ditolak
        // terang-terangan daripada tersimpan diam-diam dan tidak pernah
        // berbunyi.
        if ($due->lt(WaktuKantorAi::sekarang()->subMinute())) {
            throw ValidationException::withMessages([
                'due_at' => 'due_at sudah lewat ('.WaktuKantorAi::iso($due).'), reminder tidak akan terkirim.',
            ]);
        }

        $lead = $data['reminder'] ?? (string) config('services.n8n.reminder_lead', '10m');

        [$task, $reminder] = DB::transaction(function () use ($data, $due, $recurring, $lead) {
            $task = Task::create([
                'board_id' => $data['board_id'] ?? (int) config('services.n8n.board_id', 1),
                'user_id' => 1,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'column_key' => 'todo',
                'priority' => $data['priority'] ?? 'med',
                'tags' => $this->tags($data['project_code'] ?? null),
                'due_at' => WaktuKantorAi::untukDatabase($due),
                // `reminder` SENGAJA null: kolom ini yang dibaca
                // `baytasks:reminders`, dan reminder Sekretaris sekarang
                // dikirim agen (D-073 BAGIAN 3). Diisi, Bayu akan menerima
                // dua pesan untuk satu pengingat: satu template dari worker
                // lama, satu lagi dari agen.
                'reminder' => null,
                'recurring' => $recurring,
                'position' => 0,
                'reminded' => false,
            ]);

            $reminder = Reminder::create([
                'task_id' => $task->id,
                'fire_at' => WaktuKantorAi::untukDatabase($due),
                'channel' => 'telegram',
                'sent' => false,
            ]);

            // Baris inilah yang benar-benar dikirim: kalimatnya ditulis
            // model, ada tombol Sudah / Tunda / Batal, dan ulangannya tiap 15
            // menit maksimal empat kali. `reminders` di atas tetap diisi
            // sebagai jejak, tapi tidak ada kode yang membacanya untuk
            // mengirim -- terukur 13 Des 2026: lima barisnya `sent = 0`
            // semua, yang tertua jatuh tempo 8 Desember.
            AiReminder::create([
                'task_id' => $task->id,
                'bot' => $data['bot'] ?? 'sekretaris',
                'chat_id' => $data['chat_id'] ?? null,
                'kirim_ke' => WaktuKantorAi::untukDatabase($due),
                'status' => AiReminder::STATUS_MENUNGGU,
            ]);

            return [$task, $reminder];
        });

        return [
            'success' => true,
            'type' => 'reminder',
            'task' => $this->bentukTask($task),
            'reminder' => [
                'id' => $reminder->id,
                'task_id' => $reminder->task_id,
                'fire_at' => WaktuKantorAi::iso($reminder->fire_at),
                'channel' => $reminder->channel,
            ],
            // Supaya jelas di log n8n siapa yang sebenarnya akan mengirim.
            'dikirim_oleh' => 'scheduler Laravel (baytasks:reminders)',
        ];
    }

    public function idea(array $data): array
    {
        $project = $this->project($data['project_code'] ?? null);

        $idea = Idea::create([
            'text' => $data['text'],
            'category' => $data['category'] ?? null,
            'project_id' => $project?->id,
            'next_action' => $data['next_action'] ?? null,
            'status' => Idea::STATUS_NEW,
            // score_impact & score_effort dibiarkan null: penilaiannya tugas
            // analis-ide di Fase 2.
        ]);

        return [
            'success' => true,
            'type' => 'ide',
            'idea' => [
                'id' => $idea->id,
                'text' => $idea->text,
                'category' => $idea->category,
                'project_id' => $idea->project_id,
                'project_code' => $project?->name,
                'next_action' => $idea->next_action,
                'status' => $idea->status,
                'created_at' => WaktuKantorAi::iso($idea->created_at),
            ],
        ];
    }

    /**
     * Pesan berawalan /pribadi: disimpan APA ADANYA, tidak pernah dikirim ke
     * LLM (aturan keras #8). Karena itu tidak ada `project_code`, `title`
     * terstruktur, atau apa pun hasil penalaran model -- tidak ada model yang
     * pernah melihat isinya.
     */
    public function private(array $data): array
    {
        $waktu = ! empty($data['occurred_at'])
            ? $this->parseWaktu($data['occurred_at'], 'occurred_at')
            : WaktuKantorAi::sekarang();

        $memory = Memory::create([
            'type' => 'pribadi',
            'source' => 'telegram_pribadi',
            // Judul dipotong dari teksnya sendiri, bukan dirangkum model.
            'title' => Str::limit(trim($data['text']), 60, '...'),
            'content' => $data['text'],
            'tags' => ['pribadi', 'tanpa_llm'],
            'occurred_at' => WaktuKantorAi::untukDatabase($waktu),
        ]);

        return [
            'success' => true,
            'type' => 'pribadi',
            'memory' => [
                'id' => $memory->id,
                'occurred_at' => WaktuKantorAi::iso($memory->occurred_at),
            ],
            // Isi pesan TIDAK dikembalikan. Balasan ini masuk log eksekusi
            // n8n, dan pesan /pribadi tidak perlu ikut tersimpan di sana.
        ];
    }

    // =========================================================
    // BANTU
    // =========================================================

    /**
     * Baca due_at + recurrence sekaligus, karena keduanya saling terkait:
     * `weekly:MON` menggeser due_at ke hari Senin (D-028).
     *
     * @return array{0: \Carbon\Carbon|null, 1: string}
     */
    private function waktuDanRecurrence(array $data): array
    {
        $due = isset($data['due_at']) && $data['due_at'] !== null && $data['due_at'] !== ''
            ? $this->parseWaktu($data['due_at'], 'due_at')
            : null;

        try {
            [$recurring, $isoDow] = WaktuKantorAi::recurrence($data['recurrence'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['recurrence' => $e->getMessage()]);
        }

        if ($isoDow !== null && $due === null) {
            throw ValidationException::withMessages([
                'due_at' => 'recurrence mingguan butuh due_at, karena hari dan jamnya diambil dari situ.',
            ]);
        }

        if ($due !== null) {
            $due = WaktuKantorAi::geserKeHari($due, $isoDow);
        }

        return [$due, $recurring];
    }

    private function parseWaktu(string $nilai, string $field): \Carbon\Carbon
    {
        try {
            $waktu = WaktuKantorAi::parse($nilai);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }

        if ($waktu === null) {
            throw ValidationException::withMessages([$field => "{$field} kosong."]);
        }

        return $waktu;
    }

    private function project(?string $code): ?Project
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        $code = strtoupper(trim($code));

        if (! in_array($code, self::KODE_PROJECT, true)) {
            throw ValidationException::withMessages([
                'project_code' => "project_code '{$code}' tidak dikenal. Pilihan: ".implode(', ', self::KODE_PROJECT),
            ]);
        }

        $project = Project::byCode($code);

        if (! $project) {
            throw ValidationException::withMessages([
                'project_code' => "project_code '{$code}' sah tapi belum ada di tabel projects. Jalankan: php artisan db:seed --class=KantorAiProjectSeeder",
            ]);
        }

        return $project;
    }

    /**
     * Kode project sebuah task ditaruh di `tasks.tags`, karena `tasks` tidak
     * punya `project_id` -- relasinya lewat `boards.project_id`, dan membuat
     * satu board per project akan mengacak Kanban yang sudah dipakai (D-030).
     */
    private function tags(?string $code): array
    {
        $project = $this->project($code);

        return $project ? [$project->name] : [];
    }

    private function bentukTask(Task $task): array
    {
        return [
            'id' => $task->id,
            'board_id' => $task->board_id,
            'title' => $task->title,
            'description' => $task->description,
            'column_key' => $task->column_key,
            'priority' => $task->priority,
            'tags' => $task->tags ?? [],
            'due_at' => WaktuKantorAi::iso($task->due_at),
            'reminder' => $task->reminder,
            'recurring' => $task->recurring,
            'created_at' => WaktuKantorAi::iso($task->created_at),
        ];
    }
}
