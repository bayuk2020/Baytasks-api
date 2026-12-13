<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiReminder;
use App\Models\Task;
use App\Services\KantorAi\Alat;
use App\Services\KantorAi\Penangkap;
use App\Services\KantorAi\TelegramKantorAi;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\TelegramPalsu;
use App\Support\WaktuKantorAi;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * FASE 7 / D-073 BAGIAN 3 — reminder agen.
 *
 * Yang diuji di sini sengaja bukan "apakah pesannya bagus" (itu dibuktikan
 * dengan kiriman nyata), tapi hal-hal yang diam-diam rusak dan tidak
 * kelihatan dari layar: ulangan yang tidak berhenti, pesan yang dikirim di
 * jam tidur, tombol lama yang menyelesaikan tugas dua kali, dan reminder
 * telat 3 jam yang tetap berbunyi.
 *
 * `DatabaseTransactions`, BUKAN `RefreshDatabase` (D-056).
 */
class KantorAiReminderTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'rahasia-uji-reminder';

    private const CHAT = '424242';

    private TelegramPalsu $tg;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tg = new TelegramPalsu;
        $this->app->instance(TelegramKantorAi::class, $this->tg);

        config([
            'kantor_ai.chat_diizinkan' => self::CHAT,
            'kantor_ai.telegram.chat_id' => self::CHAT,
        ]);
    }

    private function karyawan(): AiEmployee
    {
        $k = AiEmployee::create([
            'code' => 'uji-reminder-'.uniqid(),
            'name' => 'Uji Reminder',
            'role' => 'uji',
            'system_prompt' => 'Jawab JSON.',
            'model_primary' => 'deepseek-flash',
            'model_fallback' => null,
            'tools' => [Alat::CREATE_TASK, Alat::CREATE_REMINDER],
            'requires_approval' => false,
            'is_active' => true,
            'daily_job_limit' => 50,
        ]);

        config([
            'kantor_ai.bot.'.strtolower($k->code) => [
                'token' => 'token-palsu',
                'secret' => self::SECRET,
            ],
        ]);

        return $k;
    }

    /** Reminder lewat jalur Sekretaris yang sebenarnya. */
    private function buat(array $ubah = []): AiReminder
    {
        $hasil = app(Penangkap::class)->reminder(array_merge([
            'title' => 'Mandi',
            'due_at' => now()->addMinutes(2)->format('Y-m-d\TH:i'),
            'board_id' => 4,
            'bot' => 'uji',
            'chat_id' => self::CHAT,
        ], $ubah));

        return AiReminder::where('task_id', $hasil['task']['id'])->firstOrFail();
    }

    private function jalankanAgen(): void
    {
        $this->artisan('kantor-ai:reminder-agen')->assertSuccessful();
    }

    private function tekan(AiEmployee $k, string $mode, int $id)
    {
        return $this->withHeaders(['X-N8N-Key' => (string) config('services.n8n.key')])
            ->postJson('/api/n8n/tg/masuk', [
                'kode' => $k->code,
                'secret' => self::SECRET,
                'update' => [
                    'update_id' => random_int(100000, 999999),
                    'callback_query' => [
                        'id' => 'cb-'.$mode,
                        'data' => 'r|'.$mode.'|'.$id,
                        'message' => [
                            'message_id' => 7001,
                            'chat' => ['id' => (int) self::CHAT],
                        ],
                    ],
                ],
            ]);
    }

    // =============================================================
    // PEMBUATAN
    // =============================================================

    public function test_reminder_sekretaris_tidak_diambil_worker_lama(): void
    {
        $r = $this->buat();

        $this->assertSame(AiReminder::STATUS_MENUNGGU, $r->status);
        $this->assertNull(
            Task::find($r->task_id)->reminder,
            'tasks.reminder harus null: diisi, `baytasks:reminders` ikut mengirim '
            .'dan Bayu menerima dua pesan untuk satu pengingat.',
        );
    }

    // =============================================================
    // PENGIRIMAN
    // =============================================================

    public function test_tombolnya_bertiga_dan_dikirim_oleh_bot_pembuatnya(): void
    {
        $r = $this->buat(['bot' => 'sekretaris']);
        $r->update(['kirim_ke' => now()->subSeconds(5)]);

        $this->jalankanAgen();

        $this->assertCount(1, $this->tg->terkirim);
        $kirim = $this->tg->terkirim[0];

        $this->assertSame('sekretaris', $kirim['kode'], 'Reminder dikirim bot yang membuatnya (D-073).');
        $this->assertCount(3, $kirim['tombol'][0]);

        $data = array_column($kirim['tombol'][0], 'callback_data');
        $this->assertSame(
            ['r|ok|'.$r->id, 'r|tunda|'.$r->id, 'r|batal|'.$r->id],
            $data,
        );

        $r->refresh();
        $this->assertSame(1, $r->sudah_diingatkan);
        $this->assertNotNull($r->kalimat_terakhir);
    }

    public function test_berhenti_sesudah_empat_kali(): void
    {
        $r = $this->buat();

        for ($i = 0; $i < 6; $i++) {
            $r->update(['kirim_ke' => now()->subSeconds(5)]);
            $this->jalankanAgen();
            $r->refresh();
        }

        $this->assertSame(AiReminder::MAKS_INGAT, $r->sudah_diingatkan);
        $this->assertSame(AiReminder::STATUS_MENYERAH, $r->status,
            'Ulangan kelima tidak boleh ada: yang belum dijawab masuk rekap pagi, bukan terus berbunyi.');
        $this->assertCount(AiReminder::MAKS_INGAT, $this->tg->terkirim);
    }

    public function test_telat_lebih_dari_sejam_tidak_dikirim_susulan(): void
    {
        $r = $this->buat();
        $r->update(['kirim_ke' => now()->subHours(3)]);

        $this->jalankanAgen();

        $this->assertSame([], $this->tg->terkirim,
            'Scheduler yang baru hidup tidak boleh membanjiri Bayu dengan pengingat kemarin.');
        $this->assertSame(AiReminder::STATUS_MENYERAH, $r->fresh()->status);
    }

    public function test_tugas_yang_sudah_selesai_tidak_diingatkan(): void
    {
        $r = $this->buat();
        Task::where('id', $r->task_id)->update(['completed_at' => now()]);
        $r->update(['kirim_ke' => now()->subSeconds(5)]);

        $this->jalankanAgen();

        $this->assertSame([], $this->tg->terkirim);
        $this->assertSame(AiReminder::STATUS_SELESAI, $r->fresh()->status);
    }

    // =============================================================
    // TOMBOL
    // =============================================================

    public function test_sudah_menandai_tugas_selesai_di_papan(): void
    {
        $k = $this->karyawan();
        $r = $this->buat();

        $this->tekan($k, 'ok', $r->id)->assertOk()->assertJsonPath('mode', 'ok');

        $r->refresh();
        $this->assertSame(AiReminder::STATUS_SELESAI, $r->status);
        $this->assertNotNull($r->dijawab_pada);

        $task = Task::find($r->task_id);
        $this->assertNotNull($task->completed_at, '"Sudah" berarti pekerjaannya selesai, bukan cuma pengingatnya mati.');
        $this->assertSame('done', $task->column_key);
    }

    public function test_tunda_menggeser_sepuluh_menit_tanpa_menghabiskan_jatah(): void
    {
        $k = $this->karyawan();
        $r = $this->buat();
        $r->update(['sudah_diingatkan' => 1]);

        $this->tekan($k, 'tunda', $r->id)->assertOk();

        $r->refresh();
        $this->assertSame(AiReminder::STATUS_MENUNGGU, $r->status);
        $this->assertSame(1, $r->sudah_diingatkan);
        $this->assertEqualsWithDelta(
            AiReminder::TUNDA_MENIT,
            now()->diffInMinutes($r->kirim_ke, false),
            1.0,
        );
    }

    public function test_batal_menghentikan_tanpa_menyelesaikan_tugas(): void
    {
        $k = $this->karyawan();
        $r = $this->buat();

        $this->tekan($k, 'batal', $r->id)->assertOk();

        $this->assertSame(AiReminder::STATUS_BATAL, $r->fresh()->status);
        $this->assertNull(Task::find($r->task_id)->completed_at);
    }

    // =============================================================
    // RUTE PAPAN (D-073 BAGIAN 2)
    // =============================================================

    private function keluar(AiEmployee $k, array $hasil, string $pesan = 'kerjakan ini')
    {
        $job = \App\Models\AiJob::create([
            'employee_id' => $k->id,
            'status' => \App\Models\AiJob::STATUS_RUNNING,
            'source' => 'telegram',
            'input' => [
                'tg' => ['chat_id' => self::CHAT, 'message_id' => 5555],
                'rute' => 'biasa',
                'pesan' => $pesan,
            ],
        ]);

        return [$job, $this->withHeaders(['X-N8N-Key' => (string) config('services.n8n.key')])
            ->postJson('/api/n8n/tg/keluar', [
                'job_id' => $job->id,
                'hasil' => array_merge([
                    'ambigu' => false,
                    'balasan' => '',
                    'due_at' => '',
                    'recurrence' => '',
                    'project_code' => '',
                    'kontak' => '',
                    'confidence' => 0.9,
                ], $hasil),
                'model' => 'deepseek-flash',
            ])];
    }

    public function test_tugas_ragu_papannya_ditanya_dan_belum_disimpan(): void
    {
        $k = $this->karyawan();
        $sebelum = Task::count();

        [$job, $r] = $this->keluar($k, [
            'type' => 'tugas',
            'title' => 'Beresin arsip',
            'ranah' => '',
        ]);

        $r->assertOk()->assertJsonPath('tipe', 'tanya_papan');

        $this->assertSame($sebelum, Task::count(),
            'Tugas BELUM boleh tersimpan sebelum papannya dipilih: memindahkannya nanti berarti dua baris atau satu baris di papan yang salah.');

        $kirim = $this->tg->terkirim[0];
        $this->assertSame(
            ['b|kerjaan|'.$job->id, 'b|pribadi|'.$job->id],
            array_column($kirim['tombol'][0], 'callback_data'),
        );

        $job->refresh();
        $this->assertSame(\App\Models\AiJob::STATUS_WAITING_INPUT, $job->status);
        $this->assertSame('Beresin arsip', (($job->output ?? [])['tertahan'] ?? [])['title'] ?? null);
    }

    public function test_jawaban_tombol_papan_menyimpan_dengan_jam_yang_sudah_dihitung(): void
    {
        $k = $this->karyawan();
        $besok = now()->addDay()->format('Y-m-d').'T10:00';

        [$job] = $this->keluar($k, [
            'type' => 'tugas',
            'title' => 'Follow up customer jersey',
            'due_at' => $besok,
            'ranah' => '',
        ], 'follow up customer jersey besok jam 10');

        $jawab = $this->withHeaders(['X-N8N-Key' => (string) config('services.n8n.key')])
            ->postJson('/api/n8n/tg/masuk', [
                'kode' => $k->code,
                'secret' => self::SECRET,
                'update' => [
                    'update_id' => random_int(100000, 999999),
                    'callback_query' => [
                        'id' => 'cb-papan',
                        'data' => 'b|kerjaan|'.$job->id,
                        'message' => ['message_id' => 7101, 'chat' => ['id' => (int) self::CHAT]],
                    ],
                ],
            ]);

        $jawab->assertOk()->assertJsonPath('ranah', 'kerjaan');

        $task = Task::orderByDesc('id')->first();
        $this->assertSame('Follow up customer jersey', $task->title);
        $this->assertSame((int) config('kantor_ai.board.kerjaan'), $task->board_id);
        $this->assertSame(
            $besok.':00',
            \Illuminate\Support\Carbon::parse($task->due_at)->format('Y-m-d\TH:i:s'),
            'Jam hasil hitungan TIDAK boleh hilang gara-gara Bayu menekan tombol papan.',
        );

        // Tugas berjam ikut dapat pengingat (BAGIAN 3).
        $this->assertSame(1, AiReminder::where('task_id', $task->id)->count());
    }

    public function test_tombol_papan_hanya_bisa_dipakai_sekali(): void
    {
        $k = $this->karyawan();

        [$job] = $this->keluar($k, ['type' => 'tugas', 'title' => 'Sekali saja', 'ranah' => '']);

        $tekan = fn () => $this->withHeaders(['X-N8N-Key' => (string) config('services.n8n.key')])
            ->postJson('/api/n8n/tg/masuk', [
                'kode' => $k->code,
                'secret' => self::SECRET,
                'update' => [
                    'update_id' => random_int(100000, 999999),
                    'callback_query' => [
                        'id' => 'cb-papan-2',
                        'data' => 'b|pribadi|'.$job->id,
                        'message' => ['message_id' => 7102, 'chat' => ['id' => (int) self::CHAT]],
                    ],
                ],
            ]);

        $tekan()->assertOk()->assertJsonPath('success', true);
        $sesudah = Task::count();

        $tekan()->assertOk()->assertJsonPath('alasan', 'sudah lewat');

        $this->assertSame($sesudah, Task::count(),
            'Tombol yang ditekan dua kali tidak boleh membuat dua tugas.');
    }

    public function test_reminder_tanpa_ranah_jatuh_ke_personal_tanpa_bertanya(): void
    {
        $k = $this->karyawan();

        [, $r] = $this->keluar($k, [
            'type' => 'reminder',
            'title' => 'Mandi',
            'due_at' => now()->addMinutes(5)->format('Y-m-d\TH:i'),
            'ranah' => '',
        ]);

        $r->assertOk()->assertJsonPath('tipe', 'reminder');

        $task = Task::orderByDesc('id')->first();
        $this->assertSame((int) config('kantor_ai.board.pribadi'), $task->board_id,
            'Reminder tidak ditanyai papannya: nilainya ada pada bunyinya, bukan pada kolomnya.');
        $this->assertStringContainsString('Papan: Personal', $this->tg->terkirim[0]['teks']);
    }

    public function test_tombol_lama_tidak_menyelesaikan_tugas_dua_kali(): void
    {
        $k = $this->karyawan();
        $r = $this->buat();

        $this->tekan($k, 'batal', $r->id)->assertOk();

        // Tugasnya sementara itu dibuka lagi dari papan.
        Task::where('id', $r->task_id)->update(['completed_at' => null, 'column_key' => 'todo']);

        $this->tekan($k, 'ok', $r->id)
            ->assertOk()
            ->assertJsonPath('alasan', 'sudah dijawab');

        $this->assertNull(
            Task::find($r->task_id)->completed_at,
            'Tombol dari pesan yang sudah dijawab tidak boleh menyelesaikan tugas yang sengaja dibuka lagi.',
        );
    }

    public function test_reminder_yang_menyerah_muncul_di_rekap_pagi(): void
    {
        $r = $this->buat(['title' => 'Mandi penanda rekap pagi']);
        $r->update([
            'status' => AiReminder::STATUS_MENYERAH,
            'sudah_diingatkan' => AiReminder::MAKS_INGAT,
            'kirim_ke' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()->subHours(3)),
        ]);

        $keluaran = $this->jalankanRekap();

        $this->assertStringContainsString(
            'Mandi penanda rekap pagi',
            $this->blokBelumDijawab($keluaran),
            'Pengingat yang menyerah tanpa dijawab HARUS muncul di rekap pagi -- itu satu-satunya '
            .'kesempatan berikutnya untuk melihatnya.',
        );
        $this->assertStringContainsString('BELUM DIJAWAB SEMALAM', $keluaran);
    }

    public function test_reminder_yang_sudah_dijawab_tidak_mengotori_rekap_pagi(): void
    {
        $r = $this->buat(['title' => 'Mandi yang sudah dijawab']);
        $r->update([
            'status' => AiReminder::STATUS_SELESAI,
            'sudah_diingatkan' => 2,
            'kirim_ke' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()->subHours(3)),
        ]);

        // Diperiksa HANYA di blok "belum dijawab", bukan di seluruh rekap:
        // tugasnya sendiri memang muncul di daftar tugas hari ini, dan itu
        // benar. Yang salah kalau ia ikut muncul sebagai pengingat terabaikan.
        $this->assertStringNotContainsString(
            'Mandi yang sudah dijawab',
            $this->blokBelumDijawab($this->jalankanRekap()),
            'Rekap pagi yang mengulang pengingat yang sudah dijawab akan diabaikan dalam seminggu.',
        );
    }

    /** Potong rekap pagi, ambil blok "BELUM DIJAWAB SEMALAM" saja. */
    private function blokBelumDijawab(string $rekap): string
    {
        $mulai = mb_strpos($rekap, 'BELUM DIJAWAB SEMALAM');

        if ($mulai === false) {
            return '';
        }

        $sisa = mb_substr($rekap, $mulai);
        $akhir = mb_strpos($sisa, 'TARGET HARI INI');

        return $akhir === false ? $sisa : mb_substr($sisa, 0, $akhir);
    }

    /**
     * Rekap pagi dijalankan kering; yang diperiksa isi pesannya, bukan kirimannya.
     *
     * Artisan::call, BUKAN $this->artisan(): yang kedua menulis ke buffer
     * miliknya sendiri, jadi Artisan::output() mengembalikan string kosong dan
     * setiap assertStringNotContainsString lolos tanpa memeriksa apa pun --
     * tes hijau yang tidak membuktikan apa-apa.
     */
    private function jalankanRekap(): string
    {
        $kode = Artisan::call('baytasks:morning-brief', ['--dry-run' => true]);
        $keluaran = Artisan::output();

        $this->assertSame(0, $kode, 'Rekap pagi gagal dijalankan.');
        $this->assertNotSame('', trim($keluaran), 'Rekap pagi tidak mengeluarkan satu baris pun.');

        return $keluaran;
    }
}
