<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Reminder;
use App\Models\Task;
use App\Support\WaktuKantorAi;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * POST /api/n8n/tasks dan POST /api/n8n/reminders.
 *
 * Yang paling mudah rusak diam-diam di sini adalah ZONA WAKTU. `config('app.timezone')`
 * repo ini masih UTC, jadi "besok jam 9" tanpa penanganan khusus tersimpan
 * melenceng tujuh jam dan reminder berbunyi jam 2 pagi. Karena itu uji jam 09:00
 * ada di bawah, dan itu bukan uji hiasan.
 *
 * Tenggat uji selalu diambil JAUH di depan (3-10 hari), dua alasan:
 *   1. `reminder()` menolak `due_at` yang sudah lewat;
 *   2. kalau `SendTaskReminders` kebetulan jalan selagi uji berjalan, ia tidak
 *      memungut baris uji ini.
 *
 * `DatabaseTransactions` (D-056): baris yang dibuat di sini di-rollback.
 */
class N8nTaskReminderTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-capture-4d82';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.n8n.key' => self::KEY]);
    }

    private function kirim(string $path, array $isi)
    {
        return $this->withHeader('X-N8N-Key', self::KEY)->postJson($path, $isi);
    }

    /** Tanggal N hari ke depan, jam yang diminta, tanpa penanda zona. */
    private function nanti(int $hari, string $jam = '09:00'): string
    {
        return WaktuKantorAi::sekarang()->addDays($hari)->format('Y-m-d').'T'.$jam;
    }

    // =====================================================================
    // TUGAS
    // =====================================================================

    public function test_tugas_tersimpan_dan_balas_201(): void
    {
        $r = $this->kirim('/api/n8n/tasks', ['title' => 'Uji tugas tanpa tenggat']);

        $r->assertStatus(201)->assertJson([
            'success' => true,
            'type' => 'tugas',
        ])->assertJsonStructure([
            'task' => ['id', 'board_id', 'title', 'column_key', 'priority', 'tags', 'due_at', 'reminder', 'recurring', 'created_at'],
        ]);

        $task = Task::find($r->json('task.id'));
        $this->assertNotNull($task);
        $this->assertSame('Uji tugas tanpa tenggat', $task->title);
        $this->assertSame('todo', $task->column_key);
        $this->assertSame('med', $task->priority);
        $this->assertSame('none', $task->recurring);
    }

    /**
     * Aturan sengaja: tugas bertenggat TIDAK membunyikan Telegram. Yang
     * membunyikan hanya endpoint /reminders.
     */
    public function test_tugas_bertenggat_tidak_mengisi_kolom_reminder(): void
    {
        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji tugas bertenggat',
            'due_at' => $this->nanti(4),
        ]);

        $r->assertStatus(201);
        $this->assertNull($r->json('task.reminder'), 'tugas bertenggat tidak boleh otomatis punya reminder');
        $this->assertNull(Task::find($r->json('task.id'))->reminder);
    }

    /**
     * INTI: jam 09:00 WIB masuk, jam 09:00 WIB keluar. Kalau zona salah,
     * yang keluar jadi 02:00 atau 16:00.
     */
    public function test_jam_sembilan_tidak_melenceng_tujuh_jam(): void
    {
        $tanggal = WaktuKantorAi::sekarang()->addDays(5)->format('Y-m-d');

        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji zona waktu jam 9',
            'due_at' => $tanggal.'T09:00',
        ]);

        $r->assertStatus(201);

        $this->assertSame(
            $tanggal.'T09:00:00+07:00',
            $r->json('task.due_at'),
            'due_at keluar melenceng -- cek WaktuKantorAi dan config app.timezone'
        );

        // Dan di kolom database: WIB tanpa penanda zona, sama seperti tabel lama.
        $this->assertSame(
            $tanggal.' 09:00:00',
            Task::find($r->json('task.id'))->getRawOriginal('due_at')
        );
    }

    /** Offset eksplisit dihormati, lalu dikonversi ke WIB. */
    public function test_due_at_dengan_offset_lain_dikonversi_ke_wib(): void
    {
        $tanggal = WaktuKantorAi::sekarang()->addDays(6)->format('Y-m-d');

        // 02:00 UTC sama dengan 09:00 WIB.
        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji offset UTC',
            'due_at' => $tanggal.'T02:00:00+00:00',
        ]);

        $r->assertStatus(201);
        $this->assertSame($tanggal.'T09:00:00+07:00', $r->json('task.due_at'));
    }

    public function test_tanggal_saja_jadi_tengah_malam_wib(): void
    {
        $tanggal = WaktuKantorAi::sekarang()->addDays(7)->format('Y-m-d');

        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji tanggal saja',
            'due_at' => $tanggal,
        ]);

        $r->assertStatus(201);
        $this->assertSame($tanggal.'T00:00:00+07:00', $r->json('task.due_at'));
    }

    /**
     * `weekly:MON` -> `recurring='weekly'` dengan due_at digeser ke Senin,
     * jamnya tidak berubah, dan tidak pernah digeser ke masa lalu (D-028).
     */
    public function test_weekly_mon_mendarat_di_hari_senin(): void
    {
        $awal = WaktuKantorAi::sekarang()->addDays(3)->setTime(9, 0);

        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji weekly MON',
            'due_at' => $awal->format('Y-m-d').'T09:00',
            'recurrence' => 'weekly:MON',
        ]);

        $r->assertStatus(201);
        $this->assertSame('weekly', $r->json('task.recurring'));

        $hasil = WaktuKantorAi::parse($r->json('task.due_at'));

        $this->assertSame(1, $hasil->isoWeekday(), 'due_at tidak mendarat di hari Senin');
        $this->assertSame('09:00', $hasil->format('H:i'), 'jamnya ikut bergeser, padahal tidak boleh');
        $this->assertTrue($hasil->gte($awal), 'due_at digeser ke masa lalu -- reminder tidak akan pernah terkirim');
        $this->assertLessThan(7, $awal->diffInDays($hasil), 'pergeseran lebih dari seminggu');
    }

    public function test_recurrence_sederhana_diterjemahkan(): void
    {
        foreach (['daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'monthly'] as $masuk => $harap) {
            $r = $this->kirim('/api/n8n/tasks', [
                'title' => "Uji recurrence {$masuk}",
                'due_at' => $this->nanti(4),
                'recurrence' => $masuk,
            ]);

            $r->assertStatus(201);
            $this->assertSame($harap, $r->json('task.recurring'), "recurrence {$masuk} salah terjemah");
        }
    }

    /**
     * Bentuk yang belum didukung TIDAK boleh jatuh ke 'none' diam-diam -- itu
     * berarti tugas berulang tersimpan sebagai tugas sekali jalan tanpa ada
     * yang tahu.
     */
    public function test_recurrence_belum_didukung_ditolak_422(): void
    {
        foreach (['yearly', 'weekly:MON,THU', 'weekly:SENIN'] as $ngawur) {
            $r = $this->kirim('/api/n8n/tasks', [
                'title' => 'Uji recurrence ngawur',
                'due_at' => $this->nanti(4),
                'recurrence' => $ngawur,
            ]);

            $this->assertSame(422, $r->status(), "recurrence '{$ngawur}' seharusnya 422");
            $r->assertJsonValidationErrors('recurrence');
        }
    }

    public function test_recurrence_mingguan_tanpa_due_at_ditolak_422(): void
    {
        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji weekly tanpa due_at',
            'recurrence' => 'weekly:MON',
        ]);

        $r->assertStatus(422)->assertJsonValidationErrors('due_at');
    }

    public function test_title_wajib(): void
    {
        $this->kirim('/api/n8n/tasks', ['due_at' => $this->nanti(3)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('title');
    }

    public function test_format_waktu_tidak_dikenali_ditolak_422(): void
    {
        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji waktu ngawur',
            'due_at' => 'besok pagi',
        ]);

        $r->assertStatus(422)->assertJsonValidationErrors('due_at');
    }

    public function test_priority_di_luar_daftar_ditolak_422(): void
    {
        $this->kirim('/api/n8n/tasks', ['title' => 'Uji priority', 'priority' => 'santai'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('priority');
    }

    // =====================================================================
    // PROJECT CODE
    // =====================================================================

    public function test_project_code_ngawur_ditolak_422(): void
    {
        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji project ngawur',
            'project_code' => 'P99',
        ]);

        $r->assertStatus(422)->assertJsonValidationErrors('project_code');
    }

    /** Kode project disimpan di `tasks.tags`, karena `tasks` tidak punya project_id (D-030). */
    public function test_project_code_sah_jadi_tag(): void
    {
        if (! Project::byCode('P1')) {
            $this->markTestSkipped('Project P1 belum ada. Jalankan: php artisan db:seed --class=KantorAiProjectSeeder');
        }

        $r = $this->kirim('/api/n8n/tasks', [
            'title' => 'Uji project P1',
            'project_code' => 'p1',  // huruf kecil harus tetap diterima
        ]);

        $r->assertStatus(201);
        $this->assertContains('P1', $r->json('task.tags'));
    }

    // =====================================================================
    // REMINDER
    // =====================================================================

    /**
     * Satu permintaan menulis DUA baris: `tasks` (yang benar-benar dibaca
     * `SendTaskReminders`) dan `reminders` (jejak). Keduanya satu transaksi.
     */
    public function test_reminder_menulis_baris_tasks_dan_reminders(): void
    {
        $r = $this->kirim('/api/n8n/reminders', [
            'title' => 'Uji reminder rapat',
            'due_at' => $this->nanti(5, '09:00'),
        ]);

        $r->assertStatus(201)->assertJson([
            'success' => true,
            'type' => 'reminder',
            'dikirim_oleh' => 'scheduler Laravel (baytasks:reminders)',
        ])->assertJsonStructure([
            'task' => ['id', 'due_at', 'reminder'],
            'reminder' => ['id', 'task_id', 'fire_at', 'channel'],
        ]);

        $task = Task::find($r->json('task.id'));
        $reminder = Reminder::find($r->json('reminder.id'));

        $this->assertNotNull($task, 'baris tasks tidak ada');
        $this->assertNotNull($reminder, 'baris reminders tidak ada');
        $this->assertSame($task->id, $reminder->task_id);
        $this->assertSame('telegram', $reminder->channel);
        $this->assertFalse((bool) $reminder->sent);
        $this->assertFalse((bool) $task->reminded);
    }

    /**
     * Beda dengan /tasks: di sini kolom `reminder` WAJIB terisi, karena itulah
     * yang dipindai `SendTaskReminders`. Kalau null, reminder diam selamanya.
     */
    public function test_reminder_selalu_mengisi_kolom_reminder_di_tasks(): void
    {
        $r = $this->kirim('/api/n8n/reminders', [
            'title' => 'Uji lead bawaan',
            'due_at' => $this->nanti(5, '14:30'),
        ]);

        $r->assertStatus(201);
        $this->assertNotNull($r->json('task.reminder'), 'kolom reminder null -- SendTaskReminders tidak akan memungutnya');
        $this->assertSame('10m', $r->json('task.reminder'));
    }

    public function test_reminder_lead_bisa_ditentukan(): void
    {
        $r = $this->kirim('/api/n8n/reminders', [
            'title' => 'Uji lead 1h',
            'due_at' => $this->nanti(5, '14:30'),
            'reminder' => '1h',
        ]);

        $r->assertStatus(201);
        $this->assertSame('1h', $r->json('task.reminder'));
    }

    public function test_reminder_tanpa_due_at_ditolak_422(): void
    {
        $this->kirim('/api/n8n/reminders', ['title' => 'Uji tanpa waktu'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('due_at');
    }

    /**
     * `due_at` yang sudah lewat ditolak terang-terangan, bukan tersimpan
     * diam-diam: syarat `SendTaskReminders` adalah `$diff >= -60` detik, jadi
     * reminder di masa lalu tidak akan pernah berbunyi.
     */
    public function test_reminder_due_at_sudah_lewat_ditolak_422(): void
    {
        $r = $this->kirim('/api/n8n/reminders', [
            'title' => 'Uji waktu lampau',
            'due_at' => WaktuKantorAi::sekarang()->subHours(3)->format('Y-m-d\TH:i'),
        ]);

        $r->assertStatus(422)->assertJsonValidationErrors('due_at');
    }

    public function test_reminder_fire_at_sama_dengan_due_at(): void
    {
        $r = $this->kirim('/api/n8n/reminders', [
            'title' => 'Uji fire_at',
            'due_at' => $this->nanti(6, '08:15'),
        ]);

        $r->assertStatus(201);
        $this->assertSame($r->json('task.due_at'), $r->json('reminder.fire_at'));
    }

    public function test_reminder_weekly_mon_juga_mendarat_di_senin(): void
    {
        $r = $this->kirim('/api/n8n/reminders', [
            'title' => 'Uji reminder weekly MON',
            'due_at' => $this->nanti(3, '07:00'),
            'recurrence' => 'weekly:MON',
        ]);

        $r->assertStatus(201);
        $this->assertSame('weekly', $r->json('task.recurring'));
        $this->assertSame(1, WaktuKantorAi::parse($r->json('task.due_at'))->isoWeekday());
    }
}
