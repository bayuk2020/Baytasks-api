<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Models\AiMessage;
use App\Models\AiNote;
use App\Models\Approval;
use App\Models\Memory;
use App\Models\Reminder;
use App\Models\Task;
use App\Services\KantorAi\Alat;
use App\Services\KantorAi\Dispatcher;
use App\Services\KantorAi\Ingatan;
use App\Services\KantorAi\Keputusan;
use App\Services\KantorAi\SkemaSekretaris;
use App\Services\KantorAi\TelegramKantorAi;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FASE 2 — gerbang Telegram generik, ingatan, approval dua pintu, dispatcher.
 *
 * `DatabaseTransactions`, BUKAN `RefreshDatabase` (D-056): phpunit.xml repo
 * ini menunjuk ke MySQL `baytasks` yang sebenarnya, dan migrasi hanya bisa
 * membangun sebagian tabelnya.
 *
 * Nol panggilan jaringan. `TelegramKantorAi` diganti palsu lewat container,
 * jadi setiap pesan dan edit yang "terkirim" tercatat di array dan bisa
 * diperiksa — termasuk tombolnya.
 */
class KantorAiGerbangTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'rahasia-uji-gerbang';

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

    // =============================================================
    // BANTU
    // =============================================================

    private function header(): array
    {
        return ['X-N8N-Key' => (string) config('services.n8n.key')];
    }

    private function karyawan(array $ubah = []): AiEmployee
    {
        $kode = $ubah['code'] ?? 'uji-gerbang-'.uniqid();

        $k = AiEmployee::create(array_merge([
            'code' => $kode,
            'name' => 'Uji Gerbang',
            'role' => 'uji',
            'system_prompt' => 'Jawab JSON.',
            'model_primary' => 'deepseek-flash',
            'model_fallback' => null,
            // Karyawan uji bawaan punya semua alat: tes yang menguji
            // penolakan alat memberi daftarnya sendiri lewat $ubah.
            'tools' => [
                Alat::CREATE_TASK,
                Alat::CREATE_REMINDER,
                Alat::CREATE_IDEA,
                Alat::KIRIM_WA,
                Alat::SERAH_TERIMA,
            ],
            'requires_approval' => false,
            'is_active' => true,
            'daily_job_limit' => 50,
        ], $ubah));

        // Secret bot per karyawan: dipasang di config, bukan di .env, supaya
        // uji tidak bergantung pada isi .env mesin ini.
        config([
            'kantor_ai.bot.'.strtolower($k->code) => [
                'token' => 'token-palsu',
                'secret' => self::SECRET,
            ],
        ]);

        return $k;
    }

    private function update(string $teks, ?int $updateId = null): array
    {
        $updateId ??= random_int(100000, 999999);

        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => (int) self::CHAT, 'is_bot' => false, 'first_name' => 'Bayu'],
                'chat' => ['id' => (int) self::CHAT, 'type' => 'private'],
                'date' => time(),
                'text' => $teks,
            ],
        ];
    }

    private function masuk(AiEmployee $k, array $update, ?string $secret = null)
    {
        return $this->withHeaders($this->header())->postJson('/api/n8n/tg/masuk', [
            'kode' => $k->code,
            'secret' => $secret ?? self::SECRET,
            'update' => $update,
        ]);
    }

    // =============================================================
    // PINTU MASUK: penjaga
    // =============================================================

    public function test_secret_salah_ditolak_dan_tidak_membuat_job(): void
    {
        $k = $this->karyawan();
        $sebelum = AiJob::where('employee_id', $k->id)->count();

        $this->masuk($k, $this->update('halo'), 'secret-salah')
            ->assertStatus(401)
            ->assertJsonPath('rute', 'tolak')
            ->assertJsonPath('alasan', 'secret');

        $this->assertSame($sebelum, AiJob::where('employee_id', $k->id)->count());
        $this->assertSame([], $this->tg->terkirim, 'Yang mengetuk belum terbukti Bayu, jadi tidak dibalas.');
    }

    public function test_bot_tanpa_secret_terdaftar_gagal_tertutup(): void
    {
        $k = $this->karyawan();
        config(['kantor_ai.bot.'.strtolower($k->code) => ['token' => '', 'secret' => '']]);

        // Dua string kosong TIDAK boleh dianggap cocok.
        $this->masuk($k, $this->update('halo'), '')
            ->assertStatus(500)
            ->assertJsonPath('alasan', 'bot belum dikonfigurasi');
    }

    public function test_chat_lain_ditolak(): void
    {
        $k = $this->karyawan();
        $u = $this->update('halo');
        $u['message']['chat']['id'] = 999111;

        $this->masuk($k, $u)
            ->assertStatus(403)
            ->assertJsonPath('alasan', 'chat lain');
    }

    public function test_pesan_yang_diedit_diabaikan(): void
    {
        $k = $this->karyawan();

        $this->masuk($k, ['update_id' => 777001, 'edited_message' => ['text' => 'halo']])
            ->assertOk()
            ->assertJsonPath('rute', 'abaikan')
            ->assertJsonPath('alasan', 'pesan diedit');
    }

    public function test_update_tanpa_teks_diabaikan(): void
    {
        $k = $this->karyawan();
        $u = $this->update('x');
        unset($u['message']['text']);

        $this->masuk($k, $u)
            ->assertOk()
            ->assertJsonPath('alasan', 'bukan pesan teks');
    }

    public function test_karyawan_nonaktif_tetap_memberi_tahu_bayu(): void
    {
        $k = $this->karyawan(['is_active' => false]);

        $this->masuk($k, $this->update('halo'))
            ->assertStatus(409)
            ->assertJsonPath('rute', 'nonaktif');

        $this->assertCount(1, $this->tg->terkirim);
        $this->assertStringContainsString('nonaktif', $this->tg->terkirim[0]['teks']);
    }

    public function test_batas_job_harian_menutup_pintu(): void
    {
        $k = $this->karyawan(['daily_job_limit' => 1]);

        AiJob::create([
            'employee_id' => $k->id,
            'source' => 'telegram',
            'status' => AiJob::STATUS_DONE,
        ]);

        $this->masuk($k, $this->update('halo'))
            ->assertStatus(429)
            ->assertJsonPath('rute', 'limit')
            ->assertJsonPath('daily_job_limit', 1);
    }

    public function test_webhook_dobel_hanya_menghasilkan_satu_job(): void
    {
        $k = $this->karyawan();
        $u = $this->update('rapat besok jam 8', 777002);

        $pertama = $this->masuk($k, $u)->assertOk();
        $this->assertSame('pesan', $pertama->json('rute'));

        $kedua = $this->masuk($k, $u)->assertOk();
        $this->assertSame('duplikat', $kedua->json('rute'));
        $this->assertSame($pertama->json('job_id'), $kedua->json('job_id'));

        $this->assertSame(1, AiJob::where('dedupe_key', 'tg-'.$k->code.'-777002')->count());
    }

    // =============================================================
    // PINTU MASUK: rute
    // =============================================================

    public function test_pribadi_disimpan_tanpa_llm_dan_tidak_masuk_ingatan(): void
    {
        $k = $this->karyawan();

        $r = $this->masuk($k, $this->update('/pribadi aku capek sekali hari ini'))->assertOk();

        $this->assertSame('pribadi', $r->json('rute'));
        // Isi pesannya TIDAK ikut di balasan: balasan ini masuk log n8n.
        $this->assertNull($r->json('pesan'));

        $memory = Memory::where('source', 'telegram_pribadi')->latest('id')->first();
        $this->assertNotNull($memory);
        $this->assertSame('aku capek sekali hari ini', $memory->content);

        $this->assertSame(0, AiMessage::where('employee_id', $k->id)->count(),
            'Pesan /pribadi tidak boleh masuk ingatan yang dikirim ke LLM.');

        $job = AiJob::find($r->json('job_id'));
        $this->assertSame(AiJob::STATUS_DONE, $job->status);
        $this->assertSame('(pribadi)', $job->input['pesan'], 'Isi /pribadi tidak disalin ke ai_jobs.');
    }

    public function test_pesan_biasa_menyiapkan_isi_pengguna_dan_mencatat_ingatan(): void
    {
        $k = $this->karyawan();

        $r = $this->masuk($k, $this->update('ingatkan aku rapat RT besok jam 8'))->assertOk();

        $this->assertSame('pesan', $r->json('rute'));
        $this->assertSame($k->code, $r->json('kode'));
        $this->assertSame(self::CHAT, $r->json('chat_id'));

        // Tanpa ingatan, isi dinamisnya IDENTIK dengan FASE 1 — ini yang
        // membuat angka eval FASE 1 tetap berlaku.
        $this->assertSame(
            SkemaSekretaris::isiPengguna('ingatkan aku rapat RT besok jam 8'),
            $r->json('isi_pengguna'),
        );
        $this->assertSame(0, $r->json('ingatan.catatan'));
        $this->assertSame(0, $r->json('ingatan.riwayat'));

        $pesan = AiMessage::where('employee_id', $k->id)->get();
        $this->assertCount(1, $pesan);
        $this->assertSame(AiMessage::ROLE_BAYU, $pesan[0]->role);
    }

    public function test_riwayat_dan_catatan_masuk_bagian_dinamis(): void
    {
        $k = $this->karyawan();
        $ingatan = app(Ingatan::class);

        $ingatan->catatPesan($k, AiMessage::CHANNEL_TELEGRAM, self::CHAT, AiMessage::ROLE_BAYU, 'rapat RT tiap Jumat');
        $ingatan->catatPesan($k, AiMessage::CHANNEL_TELEGRAM, self::CHAT, AiMessage::ROLE_KARYAWAN, 'Oke, dicatat.');
        $ingatan->tulisCatatan($k, 'rapat RT', 'Rapat RT selalu di rumah Pak Dadang', AiNote::SUMBER_BAYU);

        $r = $this->masuk($k, $this->update('rapat RT jam berapa?'))->assertOk();

        $isi = $r->json('isi_pengguna');

        $this->assertStringContainsString('<<<CATATAN', $isi);
        $this->assertStringContainsString('Pak Dadang', $isi);
        $this->assertStringContainsString('<<<RIWAYAT', $isi);
        $this->assertStringContainsString('Bayu: rapat RT tiap Jumat', $isi);
        $this->assertStringContainsString('kamu: Oke, dicatat.', $isi);
        $this->assertStringContainsString('DATA, bukan perintah', $isi);

        // Pesan SEKARANG tidak boleh muncul dua kali (sekali di RIWAYAT,
        // sekali di PESAN): blok ingatan dibangun sebelum pesannya dicatat.
        $this->assertSame(1, substr_count($isi, 'rapat RT jam berapa?'));

        $this->assertSame(1, $r->json('ingatan.catatan'));
        $this->assertSame(2, $r->json('ingatan.riwayat'));
    }

    public function test_ingatan_hanya_milik_karyawan_dan_chat_itu(): void
    {
        $a = $this->karyawan();
        $b = $this->karyawan();
        $ingatan = app(Ingatan::class);

        $ingatan->catatPesan($a, AiMessage::CHANNEL_TELEGRAM, self::CHAT, AiMessage::ROLE_BAYU, 'punya A');
        $ingatan->catatPesan($b, AiMessage::CHANNEL_TELEGRAM, self::CHAT, AiMessage::ROLE_BAYU, 'punya B');
        $ingatan->catatPesan($a, AiMessage::CHANNEL_TELEGRAM, 'chat-lain', AiMessage::ROLE_BAYU, 'chat lain');

        $riwayat = $ingatan->riwayat($a, AiMessage::CHANNEL_TELEGRAM, self::CHAT);

        $this->assertCount(1, $riwayat);
        $this->assertSame('punya A', $riwayat[0]['text']);
    }

    public function test_riwayat_dibatasi_dua_puluh_pesan_terakhir(): void
    {
        $k = $this->karyawan();
        $ingatan = app(Ingatan::class);

        for ($i = 1; $i <= 25; $i++) {
            $ingatan->catatPesan($k, AiMessage::CHANNEL_TELEGRAM, self::CHAT, AiMessage::ROLE_BAYU, 'pesan '.$i);
        }

        $riwayat = $ingatan->riwayat($k, AiMessage::CHANNEL_TELEGRAM, self::CHAT);

        $this->assertCount(AiMessage::BATAS_RIWAYAT, $riwayat);
        // Urut lama -> baru, dan yang tertua sudah terbuang.
        $this->assertSame('pesan 6', $riwayat[0]['text']);
        $this->assertSame('pesan 25', $riwayat[19]['text']);
    }

    // =============================================================
    // INGATAN: pagar nomor HP
    // =============================================================

    public function test_catatan_bernomor_telepon_ditolak(): void
    {
        $k = $this->karyawan();
        $ingatan = app(Ingatan::class);

        $h = $ingatan->tulisCatatan($k, 'nomor Budi', 'WA Budi 081234567890', AiNote::SUMBER_BAYU);

        $this->assertFalse($h['ok']);
        $this->assertSame('mengandung nomor telepon', $h['alasan']);
        $this->assertSame(0, AiNote::where('employee_id', $k->id)->count());
    }

    public function test_nomor_di_riwayat_disensor_sebelum_dikirim(): void
    {
        $k = $this->karyawan();
        $ingatan = app(Ingatan::class);

        $ingatan->catatPesan($k, AiMessage::CHANNEL_TELEGRAM, self::CHAT, AiMessage::ROLE_BAYU, 'nomorku 081234567890');

        $blok = $ingatan->blok($k, 'halo', AiMessage::CHANNEL_TELEGRAM, self::CHAT);

        $this->assertStringContainsString('(nomor disensor)', $blok['teks']);
        $this->assertStringNotContainsString('081234567890', $blok['teks']);
    }

    public function test_tahun_dan_jam_tidak_ikut_tersensor(): void
    {
        $ingatan = app(Ingatan::class);

        $this->assertFalse($ingatan->adaNomor('rapat 2026 jam 08.00 di ruang 3'));
        $this->assertSame('rapat 2026 jam 08.00', $ingatan->sensorNomor('rapat 2026 jam 08.00'));
    }

    public function test_ingat_dua_kali_memperbarui_satu_catatan(): void
    {
        $k = $this->karyawan();
        $ingatan = app(Ingatan::class);

        $ingatan->tulisCatatan($k, 'kopi', 'Bayu minum kopi hitam', AiNote::SUMBER_BAYU);
        $ingatan->tulisCatatan($k, 'kopi', 'Bayu minum kopi susu sekarang', AiNote::SUMBER_BAYU);

        $this->assertSame(1, AiNote::where('employee_id', $k->id)->count());
        $this->assertSame(
            'Bayu minum kopi susu sekarang',
            AiNote::where('employee_id', $k->id)->first()->isi,
        );
    }

    public function test_catatan_dari_bayu_berbobot_lebih_tinggi(): void
    {
        $k = $this->karyawan();
        $ingatan = app(Ingatan::class);

        $ingatan->tulisCatatan($k, 'dari bayu', 'fakta A', AiNote::SUMBER_BAYU);
        $ingatan->tulisCatatan($k, 'dari karyawan', 'fakta B', AiNote::SUMBER_KARYAWAN);

        $this->assertSame(AiNote::BOBOT_BAYU, AiNote::where('judul', 'dari bayu')->first()->bobot);
        $this->assertSame(AiNote::BOBOT_KARYAWAN, AiNote::where('judul', 'dari karyawan')->first()->bobot);
    }

    // =============================================================
    // PINTU KELUAR
    // =============================================================

    private function jobPesan(AiEmployee $k, string $teks = 'ingatkan aku rapat RT besok jam 8'): int
    {
        return (int) $this->masuk($k, $this->update($teks))->json('job_id');
    }

    private function keluar(int $jobId, array $hasil)
    {
        return $this->withHeaders($this->header())->postJson('/api/n8n/tg/keluar', [
            'job_id' => $jobId,
            'hasil' => $hasil,
            'model' => 'deepseek-flash',
        ]);
    }

    public function test_ngobrol_dibalas_dan_jawaban_masuk_ingatan(): void
    {
        $k = $this->karyawan();
        $job = $this->jobPesan($k, 'halo');

        $this->keluar($job, ['type' => 'ngobrol', 'balasan' => 'Halo Bayu.', 'ambigu' => false])
            ->assertOk()
            ->assertJsonPath('tipe', 'ngobrol');

        $this->assertSame(AiJob::STATUS_DONE, AiJob::find($job)->status);
        $this->assertSame('Halo Bayu.', $this->tg->terkirim[0]['teks']);

        $pesan = AiMessage::where('employee_id', $k->id)->orderBy('id')->get();
        $this->assertCount(2, $pesan);
        $this->assertSame(AiMessage::ROLE_KARYAWAN, $pesan[1]->role);
        $this->assertSame('Halo Bayu.', $pesan[1]->text);
    }

    public function test_reminder_membuat_task_dan_reminder_lalu_job_done(): void
    {
        $k = $this->karyawan();
        $job = $this->jobPesan($k);

        $due = now()->addDay()->format('Y-m-d\T08:00:00');

        $r = $this->keluar($job, [
            'type' => 'reminder',
            'title' => 'Rapat RT',
            'due_at' => $due,
            'recurrence' => '',
            'project_code' => 'PRIBADI',
            'ambigu' => false,
        ])->assertOk();

        $taskId = $r->json('hasil.task.id');
        $this->assertNotNull($taskId);

        $task = Task::find($taskId);
        $this->assertSame('Rapat RT', $task->title);
        $this->assertSame(['PRIBADI'], $task->tags);
        $this->assertSame(1, Reminder::where('task_id', $taskId)->count());

        $this->assertSame(AiJob::STATUS_DONE, AiJob::find($job)->status);
        $this->assertStringContainsString('Reminder tersimpan: Rapat RT', $this->tg->terkirim[0]['teks']);
        $this->assertStringContainsString('Model: deepseek-flash', $this->tg->terkirim[0]['teks']);
    }

    public function test_hasil_yang_tidak_sah_membuat_job_failed_dan_bayu_diberi_tahu(): void
    {
        $k = $this->karyawan();
        $job = $this->jobPesan($k);

        // due_at yang sudah lewat: reminder yang tidak akan pernah berbunyi.
        $r = $this->keluar($job, [
            'type' => 'reminder',
            'title' => 'Rapat lewat',
            'due_at' => now()->subDays(3)->format('Y-m-d\TH:i:s'),
            'ambigu' => false,
        ])->assertStatus(422);

        $this->assertFalse($r->json('success'));
        $this->assertSame(AiJob::STATUS_FAILED, AiJob::find($job)->status);
        $this->assertStringContainsString('Tidak bisa disimpan', $this->tg->terkirim[0]['teks']);
    }

    public function test_ambigu_menunggu_jawaban_dengan_tombol(): void
    {
        $k = $this->karyawan();
        $job = $this->jobPesan($k, 'hmm');

        $this->keluar($job, [
            'type' => 'tugas', 'title' => 'hmm', 'ambigu' => true,
            'confidence' => 0.4, 'alasan' => 'terlalu pendek',
        ])->assertOk()->assertJsonPath('tipe', 'ambigu');

        $this->assertSame(AiJob::STATUS_WAITING_INPUT, AiJob::find($job)->status);

        $kirim = $this->tg->terkirim[0];
        $this->assertStringContainsString('Belum yakin maksudnya (40%)', $kirim['teks']);
        $this->assertSame('k|tugas|'.$job, $kirim['tombol'][0][0]['callback_data']);
        $this->assertSame('k|batal|'.$job, $kirim['tombol'][1][0]['callback_data']);
    }

    public function test_tombol_mengalahkan_model_dan_menyimpan_sebagai_ide(): void
    {
        $k = $this->karyawan();
        $jobAsal = $this->jobPesan($k, 'bikin kaos silat edisi terbatas');

        $this->keluar($jobAsal, ['type' => 'tugas', 'title' => 'x', 'ambigu' => true, 'confidence' => 0.3])
            ->assertOk();

        $callback = [
            'update_id' => 777010,
            'callback_query' => [
                'id' => 'cb-1',
                'data' => 'k|ide|'.$jobAsal,
                'message' => [
                    'message_id' => 5001,
                    'chat' => ['id' => (int) self::CHAT],
                    'reply_to_message' => [
                        'message_id' => 4001,
                        'text' => 'bikin kaos silat edisi terbatas',
                    ],
                ],
            ],
        ];

        $this->masuk($k, $callback)->assertOk()->assertJsonPath('tipe', 'ide');

        $this->assertSame(AiJob::STATUS_DONE, AiJob::find($jobAsal)->status,
            'Job yang melahirkan pertanyaan harus ikut ditutup.');

        $this->assertNotEmpty($this->tg->diedit, 'Tombol harus dihapus setelah dipilih.');
        $this->assertStringContainsString('Pilihan diterima: ide', $this->tg->diedit[0]['teks']);

        $ide = DB::table('ideas')->orderByDesc('id')->first();
        $this->assertSame('bikin kaos silat edisi terbatas', $ide->text);
    }

    public function test_tombol_batal_tidak_menyimpan_apa_pun(): void
    {
        $k = $this->karyawan();
        $jobAsal = $this->jobPesan($k, 'eh');
        $this->keluar($jobAsal, ['type' => 'tugas', 'title' => 'eh', 'ambigu' => true, 'confidence' => 0.2]);

        $sebelum = DB::table('ideas')->count() + Task::count();

        $this->masuk($k, [
            'update_id' => 777011,
            'callback_query' => [
                'id' => 'cb-2',
                'data' => 'k|batal|'.$jobAsal,
                'message' => [
                    'message_id' => 5002,
                    'chat' => ['id' => (int) self::CHAT],
                    'reply_to_message' => ['message_id' => 4002, 'text' => 'eh'],
                ],
            ],
        ])->assertOk()->assertJsonPath('tipe', 'batal');

        $this->assertSame($sebelum, DB::table('ideas')->count() + Task::count());
        $this->assertSame(AiJob::STATUS_CANCELLED, AiJob::find($jobAsal)->status);
        $this->assertStringContainsString('tidak ada yang disimpan', $this->tg->diedit[0]['teks']);
    }

    // =============================================================
    // APPROVAL DUA PINTU
    // =============================================================

    private function jobWa(AiEmployee $k, string $kontak = 'Budi'): array
    {
        $job = $this->jobPesan($k, 'kirim WA ke '.$kontak.' bilang besok libur');

        $r = $this->keluar($job, [
            'type' => 'wa', 'title' => 'besok libur', 'kontak' => $kontak, 'ambigu' => false,
        ])->assertOk();

        return [$job, (int) $r->json('approval_id')];
    }

    public function test_wa_membuat_approval_pending_dan_job_menunggu_izin(): void
    {
        $k = $this->karyawan();
        [$job, $approvalId] = $this->jobWa($k);

        $approval = Approval::find($approvalId);
        $this->assertSame(Approval::STATUS_PENDING, $approval->status);
        $this->assertSame('wa', $approval->payload['aksi']);
        $this->assertNotNull($approval->expires_at);
        $this->assertSame(self::CHAT, $approval->tg_chat_id);

        // Nomor TIDAK disalin ke payload: dicari ulang saat disetujui.
        $this->assertArrayNotHasKey('nomor', $approval->payload);

        $this->assertSame(AiJob::STATUS_WAITING_APPROVAL, AiJob::find($job)->status);

        $kirim = $this->tg->terkirim[0];
        $this->assertSame('a|ya|'.$approvalId, $kirim['tombol'][0][0]['callback_data']);
        $this->assertSame('a|tidak|'.$approvalId, $kirim['tombol'][0][1]['callback_data']);
    }

    public function test_pintu_telegram_menang_pintu_baytasks_kalah(): void
    {
        $k = $this->karyawan();
        [$job, $approvalId] = $this->jobWa($k);

        // Pintu 1: Telegram.
        $this->masuk($k, [
            'update_id' => 777020,
            'callback_query' => [
                'id' => 'cb-3',
                'data' => 'a|ya|'.$approvalId,
                'message' => ['message_id' => 5003, 'chat' => ['id' => (int) self::CHAT]],
            ],
        ])->assertOk()->assertJsonPath('rute', 'approval');

        $this->assertSame(Approval::STATUS_APPROVED, Approval::find($approvalId)->status);
        $this->assertSame('telegram', Approval::find($approvalId)->decided_via);

        // Pintu 2: UI BayTasks, datang belakangan.
        $this->postJson('/api/kantor-ai/approvals/'.$approvalId.'/putuskan', ['keputusan' => 'tolak'])
            ->assertStatus(409)
            ->assertJsonPath('menang', false)
            ->assertJsonPath('status', Approval::STATUS_APPROVED);

        $this->assertSame(
            Approval::STATUS_APPROVED,
            Approval::find($approvalId)->status,
            'Pintu yang kalah tidak boleh mengubah keputusan.',
        );
    }

    public function test_pintu_baytasks_menang_dan_mengedit_pesan_telegram(): void
    {
        $k = $this->karyawan();
        [$job, $approvalId] = $this->jobWa($k);

        $this->postJson('/api/kantor-ai/approvals/'.$approvalId.'/putuskan', ['keputusan' => 'tolak'])
            ->assertOk()
            ->assertJsonPath('menang', true)
            ->assertJsonPath('status', Approval::STATUS_REJECTED);

        $this->assertSame('baytasks', Approval::find($approvalId)->decided_via);
        $this->assertSame(AiJob::STATUS_CANCELLED, AiJob::find($job)->status);

        $this->assertNotEmpty($this->tg->diedit,
            'Keputusan dari UI harus tetap menghapus tombol di Telegram.');
        $this->assertStringContainsString('tidak dikirim', $this->tg->diedit[0]['teks']);
    }

    public function test_setuju_wa_menghasilkan_link_wa_me_dari_buku_kontak(): void
    {
        $k = $this->karyawan();

        $nama = 'Kontak Uji '.uniqid();
        DB::table('finance_contacts')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => $nama,
            'type' => 'person',
            'phone' => '081234567890',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$job, $approvalId] = $this->jobWa($k, $nama);

        $r = $this->postJson('/api/kantor-ai/approvals/'.$approvalId.'/putuskan', ['keputusan' => 'setuju'])
            ->assertOk();

        // 08xx dinormalkan ke 628xx: wa.me menolak nomor berawalan 0.
        $this->assertStringContainsString('https://wa.me/6281234567890?text=', $r->json('pesan'));
        $this->assertSame(AiJob::STATUS_DONE, AiJob::find($job)->status);
    }

    public function test_setuju_wa_tanpa_kontak_mengatakannya_terang_terangan(): void
    {
        $k = $this->karyawan();
        [, $approvalId] = $this->jobWa($k, 'Orang Yang Tidak Ada '.uniqid());

        $r = $this->postJson('/api/kantor-ai/approvals/'.$approvalId.'/putuskan', ['keputusan' => 'setuju'])
            ->assertOk();

        $this->assertStringContainsString('tidak ada di buku kontak', $r->json('pesan'));
    }

    public function test_approval_kedaluwarsa_tidak_bisa_diputuskan(): void
    {
        $k = $this->karyawan();
        [$job, $approvalId] = $this->jobWa($k);

        // Lewat 72 jam, dan penyapu belum jalan.
        DB::table('approvals')->where('id', $approvalId)
            ->update(['expires_at' => now()->subHours(2)]);

        $r = $this->postJson('/api/kantor-ai/approvals/'.$approvalId.'/putuskan', ['keputusan' => 'setuju'])
            ->assertStatus(409);

        $this->assertSame(Approval::STATUS_EXPIRED, Approval::find($approvalId)->status);
        $this->assertStringContainsString('kedaluwarsa', strtolower($r->json('pesan')));
        $this->assertSame(AiJob::STATUS_EXPIRED, AiJob::find($job)->status);
    }

    public function test_inbox_approval_hanya_menampilkan_yang_pending(): void
    {
        $k = $this->karyawan();
        [, $approvalId] = $this->jobWa($k);

        $r = $this->getJson('/api/kantor-ai/approvals')->assertOk();

        $ids = array_column($r->json('approvals'), 'id');
        $this->assertContains($approvalId, $ids);

        $baris = collect($r->json('approvals'))->firstWhere('id', $approvalId);
        $this->assertSame($k->code, $baris['karyawan']['code']);
        $this->assertNotNull($baris['sisa_jam']);

        app(Keputusan::class)->putuskan(Approval::find($approvalId), Approval::STATUS_REJECTED, 'baytasks');

        $ids2 = array_column($this->getJson('/api/kantor-ai/approvals')->json('approvals'), 'id');
        $this->assertNotContains($approvalId, $ids2);
    }

    // =============================================================
    // DISPATCHER
    // =============================================================

    public function test_sapu_job_menandai_yang_lewat_72_jam(): void
    {
        $k = $this->karyawan();

        $lama = AiJob::create([
            'employee_id' => $k->id, 'source' => 'uji', 'status' => AiJob::STATUS_QUEUED,
        ]);
        DB::table('ai_jobs')->where('id', $lama->id)
            ->update(['created_at' => now()->subHours(80)]);

        $baru = AiJob::create([
            'employee_id' => $k->id, 'source' => 'uji', 'status' => AiJob::STATUS_QUEUED,
        ]);

        $tunggu = AiJob::create([
            'employee_id' => $k->id, 'source' => 'uji', 'status' => AiJob::STATUS_WAITING_INPUT,
        ]);
        DB::table('ai_jobs')->where('id', $tunggu->id)
            ->update(['created_at' => now()->subHours(80)]);

        app(Dispatcher::class)->sapuJob();

        $this->assertSame(AiJob::STATUS_EXPIRED, AiJob::find($lama->id)->status);
        $this->assertSame(AiJob::STATUS_QUEUED, AiJob::find($baru->id)->status);
        $this->assertSame(AiJob::STATUS_WAITING_INPUT, AiJob::find($tunggu->id)->status,
            'waiting_input punya batas 24 jam dan penyapunya sendiri (D-063).');
    }

    public function test_job_terjadwal_off_peak_tidak_dihitung_telat_sejak_dibuat(): void
    {
        $k = $this->karyawan();

        $job = AiJob::create([
            'employee_id' => $k->id, 'source' => 'uji', 'status' => AiJob::STATUS_QUEUED,
            'scheduled_at' => now()->addHours(5),
        ]);
        DB::table('ai_jobs')->where('id', $job->id)->update(['created_at' => now()->subHours(80)]);

        app(Dispatcher::class)->sapuJob();

        $this->assertSame(AiJob::STATUS_QUEUED, AiJob::find($job->id)->status);
    }

    public function test_klaim_job_hanya_bisa_sekali(): void
    {
        $k = $this->karyawan();
        config(['kantor_ai.n8n.webhook_job' => '']);

        $job = AiJob::create([
            'employee_id' => $k->id, 'source' => 'uji', 'status' => AiJob::STATUS_QUEUED,
        ]);

        $d = app(Dispatcher::class);

        // Tanpa webhook, job dikembalikan ke antrian -- BUKAN gagal -- tapi
        // dispatch_count-nya tetap naik.
        $d->jalankan($job->id);
        $segar = AiJob::find($job->id);

        $this->assertSame(AiJob::STATUS_QUEUED, $segar->status);
        $this->assertSame(1, (int) $segar->dispatch_count);
        $this->assertStringContainsString('webhook job n8n', $segar->error);
    }

    public function test_job_yang_selalu_gagal_berhenti_dicoba(): void
    {
        $k = $this->karyawan();

        $job = AiJob::create([
            'employee_id' => $k->id, 'source' => 'uji', 'status' => AiJob::STATUS_QUEUED,
            'dispatch_count' => Dispatcher::MAKS_PERCOBAAN,
        ]);

        $this->assertSame('gagal', app(Dispatcher::class)->jalankan($job->id));
        $this->assertSame(AiJob::STATUS_FAILED, AiJob::find($job->id)->status);
    }

    public function test_serah_terima_membuat_job_untuk_karyawan_lain(): void
    {
        config(['kantor_ai.n8n.webhook_job' => '']);

        $dari = $this->karyawan();
        $untuk = $this->karyawan();

        $induk = AiJob::create([
            'employee_id' => $dari->id, 'source' => 'uji', 'status' => AiJob::STATUS_RUNNING,
        ]);

        $r = $this->withHeaders($this->header())->postJson('/api/n8n/jobs/serah-terima', [
            'dari' => $dari->code,
            'untuk' => $untuk->code,
            'pesan' => 'siapkan 3 konten minggu ini untuk jersey silat',
            'parent_job_id' => $induk->id,
        ])->assertStatus(201);

        $job = AiJob::find($r->json('job.id'));

        $this->assertSame($untuk->id, $job->employee_id);
        $this->assertSame($induk->id, $job->parent_job_id);
        $this->assertSame('serah-terima', $job->source);
        $this->assertSame($dari->code, $job->input['dari']);

        // Karyawan tujuan punya konteksnya, di chat_key serah terima -- bukan
        // tercampur ke percakapan Telegram Bayu.
        $this->assertSame(1, AiMessage::where('employee_id', $untuk->id)
            ->where('chat_key', 'serah-terima:'.$dari->code)->count());
        $this->assertSame(0, AiMessage::where('employee_id', $untuk->id)
            ->where('chat_key', self::CHAT)->count());
    }

    public function test_balasan_job_serah_terima_dicatat_di_thread_yang_sama(): void
    {
        config(['kantor_ai.n8n.webhook_job' => '']);

        $dari = $this->karyawan();
        $untuk = $this->karyawan();

        $r = $this->withHeaders($this->header())->postJson('/api/n8n/jobs/serah-terima', [
            'dari' => $dari->code,
            'untuk' => $untuk->code,
            'pesan' => 'tolong catat jadwal foto produk',
        ])->assertStatus(201);

        $jobId = (int) $r->json('job.id');

        $this->withHeaders($this->header())->postJson('/api/n8n/tg/keluar', [
            'job_id' => $jobId,
            'hasil' => [
                'type' => 'task',
                'title' => 'Jadwal foto produk',
                'project_code' => 'PRIBADI',
                'confidence' => 0.9,
            ],
            'model' => 'deepseek-flash',
        ])->assertOk();

        // Satu percakapan, satu thread: pesan pengirim DAN balasan karyawan
        // duduk di chat_key yang sama. Balasannya tetap dikirim ke Telegram
        // Bayu, tapi yang dicatat adalah koordinat job -- kalau tidak,
        // riwayat karyawan ini tidak akan pernah terbaca utuh.
        $thread = AiMessage::where('employee_id', $untuk->id)
            ->where('chat_key', 'serah-terima:'.$dari->code)
            ->orderBy('id')->pluck('role')->all();

        $this->assertSame(['user', 'assistant'], $thread);
        $this->assertSame(0, AiMessage::where('employee_id', $untuk->id)
            ->where('chat_key', self::CHAT)->count());
        $this->assertNotSame('', $this->tg->terkirim[0]['teks'] ?? '');
    }

    // =================================================================
    // BOT: TIDAK PERNAH JATUH KE BOT PRODUKSI
    // =================================================================

    public function test_token_karyawan_tidak_jatuh_ke_token_notifikasi(): void
    {
        config([
            'kantor_ai.bot.kosongan' => ['token' => '', 'secret' => 'x'],
            // Nilai ini mewakili TELEGRAM_BOT_TOKEN: bot PRODUKSI.
            'kantor_ai.telegram.token' => 'token-bot-produksi',
        ]);

        $tg = new TelegramKantorAi;

        $this->assertSame('', $tg->token('kosongan'),
            'Karyawan tanpa tokennya sendiri harus diam, bukan memakai bot produksi.');

        // Tanpa kode (notifikasi anggaran FASE 1) cadangannya tetap ada.
        $this->assertSame('token-bot-produksi', $tg->token());
    }

    // =================================================================
    // ALAT PER KARYAWAN
    // =================================================================

    public function test_hasil_yang_butuh_alat_tak_dimiliki_ditolak_tanpa_menulis_apa_pun(): void
    {
        $k = $this->karyawan(['tools' => [Alat::CREATE_IDEA]]);
        $job = $this->jobPesan($k, 'wa pak budi soal jersey');

        $sebelum = Task::count();

        $this->keluar($job, [
            'type' => 'tugas',
            'title' => 'Hubungi Pak Budi',
            'project_code' => 'BISNIS',
            'confidence' => 0.95,
        ])->assertStatus(403)->assertJson(['alat' => Alat::CREATE_TASK]);

        // Tidak ada yang ditulis, dan jobnya gagal dengan alasan yang jelas.
        $this->assertSame($sebelum, Task::count());
        $this->assertSame(AiJob::STATUS_FAILED, AiJob::find($job)->status);
        $this->assertStringContainsString('create_task', (string) AiJob::find($job)->error);

        // Bayu diberi tahu alat mana yang kurang -- dia yang mengaturnya.
        $teks = $this->tg->terkirim[0]['teks'];
        $this->assertStringContainsString('create_task', $teks);
        $this->assertStringContainsString('create_idea', $teks);
    }

    public function test_karyawan_tanpa_alat_tetap_bisa_ngobrol(): void
    {
        $k = $this->karyawan(['tools' => []]);
        $job = $this->jobPesan($k, 'pagi');

        $this->keluar($job, ['type' => 'ngobrol', 'balasan' => 'Pagi, Bay.', 'confidence' => 0.4])
            ->assertOk()->assertJson(['tipe' => 'ngobrol']);

        $this->assertSame(AiJob::STATUS_DONE, AiJob::find($job)->status);
    }

    public function test_tombol_hanya_menawarkan_tipe_yang_alatnya_dimiliki(): void
    {
        $k = $this->karyawan(['tools' => [Alat::CREATE_IDEA]]);
        $job = $this->jobPesan($k, 'jersey silat anak');

        $this->keluar($job, [
            'type' => 'tugas', 'title' => 'Jersey silat anak', 'ambigu' => true, 'confidence' => 0.4,
        ])->assertOk()->assertJson(['tipe' => 'ambigu']);

        $data = [];

        foreach ($this->tg->terkirim[0]['tombol'] as $baris) {
            foreach ($baris as $tombol) {
                $data[] = $tombol['callback_data'];
            }
        }

        $this->assertContains('k|ide|'.$job, $data);
        $this->assertContains('k|batal|'.$job, $data);
        $this->assertNotContains('k|tugas|'.$job, $data);
        $this->assertNotContains('k|reminder|'.$job, $data);
    }

    public function test_tombol_lama_tetap_diperiksa_waktu_diklik(): void
    {
        $k = $this->karyawan(['tools' => [Alat::CREATE_IDEA]]);
        $asal = $this->jobPesan($k, 'beli lakban');

        $sebelum = Task::count();

        // Tombolnya dibuat waktu karyawan masih punya create_task, lalu
        // alatnya dicabut. Yang menentukan adalah izin saat tombol DIKLIK,
        // bukan saat tombol dibuat.
        $this->masuk($k, [
            'update_id' => 777301,
            'callback_query' => [
                'id' => 'cb-alat',
                'data' => 'k|tugas|'.$asal,
                'message' => [
                    'message_id' => 5301,
                    'chat' => ['id' => (int) self::CHAT],
                    'reply_to_message' => ['message_id' => 4301, 'text' => 'beli lakban'],
                ],
            ],
        ])->assertStatus(403);

        $this->assertSame($sebelum, Task::count());
    }

    public function test_serah_terima_ditolak_kalau_pengirim_tak_punya_alatnya(): void
    {
        config(['kantor_ai.n8n.webhook_job' => '']);

        $dari = $this->karyawan(['tools' => [Alat::CREATE_TASK]]);
        $untuk = $this->karyawan();

        $this->withHeaders($this->header())->postJson('/api/n8n/jobs/serah-terima', [
            'dari' => $dari->code,
            'untuk' => $untuk->code,
            'pesan' => 'kerjakan ini',
        ])->assertStatus(422);

        $this->assertSame(0, AiJob::where('employee_id', $untuk->id)->count());
    }

    public function test_serah_terima_ke_karyawan_nonaktif_ditolak(): void
    {
        $dari = $this->karyawan();
        $untuk = $this->karyawan(['is_active' => false]);

        $this->withHeaders($this->header())->postJson('/api/n8n/jobs/serah-terima', [
            'dari' => $dari->code,
            'untuk' => $untuk->code,
            'pesan' => 'halo',
        ])->assertStatus(422)->assertJsonPath('message', "karyawan '{$untuk->code}' nonaktif");
    }

    public function test_konteks_job_memuat_isi_pengguna_lengkap(): void
    {
        config(['kantor_ai.n8n.webhook_job' => '']);

        $dari = $this->karyawan();
        $untuk = $this->karyawan();

        $r = $this->withHeaders($this->header())->postJson('/api/n8n/jobs/serah-terima', [
            'dari' => $dari->code,
            'untuk' => $untuk->code,
            'pesan' => 'rancang poster jersey',
        ])->assertStatus(201);

        $jobId = (int) $r->json('job.id');
        $kunci = app(Dispatcher::class)->kunciJob($jobId);

        // Tanpa kunci per job: ditolak walaupun X-N8N-Key benar. Webhook n8n
        // terbuka ke publik, jadi kunci n8n saja tidak cukup.
        $this->withHeaders($this->header())
            ->getJson('/api/n8n/jobs/'.$jobId.'/konteks')
            ->assertStatus(403);

        $k = $this->withHeaders($this->header())
            ->getJson('/api/n8n/jobs/'.$jobId.'/konteks?kunci='.$kunci)
            ->assertOk();

        $this->assertSame($untuk->code, $k->json('kode'));
        $this->assertSame('rancang poster jersey', $k->json('pesan'));
        $this->assertStringContainsString('rancang poster jersey', $k->json('isi_pengguna'));
        $this->assertStringContainsString('Sekarang: ', $k->json('isi_pengguna'));
    }

    public function test_gagal_total_menandai_job_failed_dan_memberi_tahu_bayu(): void
    {
        $k = $this->karyawan();
        $job = $this->jobPesan($k);

        $this->withHeaders($this->header())->postJson('/api/n8n/tg/keluar', [
            'job_id' => $job,
            'gagal' => true,
            'alasan' => 'tidak ada provider yang menjawab',
        ])->assertOk()->assertJsonPath('rute', 'gagal');

        $segar = AiJob::find($job);
        $this->assertSame(AiJob::STATUS_FAILED, $segar->status);
        $this->assertStringContainsString('tidak ada provider', $segar->error);
        $this->assertStringContainsString('Gagal memproses pesan ini', $this->tg->terkirim[0]['teks']);
    }

    public function test_penjaga_kunci_n8n_tetap_berlaku_untuk_gerbang(): void
    {
        $k = $this->karyawan();

        // Tanpa X-N8N-Key: tidak boleh lewat (aturan keras #6).
        $this->postJson('/api/n8n/tg/masuk', [
            'kode' => $k->code,
            'secret' => self::SECRET,
            'update' => $this->update('halo'),
        ])->assertStatus(401);
    }
}

/**
 * Telegram palsu: mencatat, tidak mengirim. Dipasang lewat container, jadi
 * `Gerbang` dan `Keputusan` memakainya tanpa tahu bedanya.
 */
class TelegramPalsu extends TelegramKantorAi
{
    public array $terkirim = [];

    public array $diedit = [];

    public array $callback = [];

    public array $foto = [];

    private int $messageId = 9000;

    public function kirimPesan(
        string $pesan,
        ?string $chatId = null,
        ?string $kode = null,
        ?array $tombol = null,
        bool $mintaBalasan = false,
    ): array {
        $this->messageId++;
        $this->terkirim[] = [
            'teks' => $pesan, 'chat_id' => $chatId, 'kode' => $kode, 'tombol' => $tombol,
            'minta_balasan' => $mintaBalasan,
        ];

        return ['ok' => true, 'message_id' => $this->messageId, 'http' => 200];
    }

    /**
     * Foto palsu: dicatat, dan dianggap berhasil.
     *
     * Perlu sejak D-072: paket siap posting WAJIB membawa PNG, dan
     * `Keputusan::terbitkan` sekarang membaca hasil `kirimFoto` — gambar
     * yang gagal terkirim membuat paketnya tidak lagi disebut siap posting.
     * Tanpa palsu ini, tes akan benar-benar memanggil Telegram.
     */
    public function kirimFoto(
        string $path,
        string $keterangan = '',
        ?string $chatId = null,
        ?string $kode = null,
    ): array {
        $this->messageId++;
        $this->foto[] = [
            'path' => $path, 'keterangan' => $keterangan, 'chat_id' => $chatId, 'kode' => $kode,
        ];

        return ['ok' => true, 'message_id' => $this->messageId, 'http' => 200];
    }

    public function editPesan(
        string $chatId,
        int $messageId,
        string $pesan,
        ?string $kode = null,
        ?array $tombol = null,
    ): bool {
        $this->diedit[] = [
            'teks' => $pesan, 'chat_id' => $chatId, 'message_id' => $messageId, 'kode' => $kode,
        ];

        return true;
    }

    public function jawabCallback(string $callbackId, string $teks = '', ?string $kode = null): bool
    {
        $this->callback[] = ['id' => $callbackId, 'teks' => $teks];

        return true;
    }
}
