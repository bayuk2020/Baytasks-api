<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiGoal;
use App\Models\AiGoalStep;
use App\Models\AiJob;
use App\Services\KantorAi\Alat;
use App\Services\KantorAi\BiayaLlm;
use App\Services\KantorAi\BudgetLlm;
use App\Services\KantorAi\Ceo;
use App\Services\KantorAi\LaporanHarian;
use App\Services\KantorAi\LlmService;
use App\Services\KantorAi\SkemaCeo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CEO: pagar rencana, pagar putaran, dan jalur langkah -> job (FASE 3).
 *
 * LlmService dipalsukan di semua tes di sini. Yang diuji bukan apakah
 * `deepseek-v4-pro` pintar -- itu diukur dengan panggilan nyata, bukan dengan
 * tes -- tapi apakah pagarnya tetap berdiri ketika modelnya mengirim hal yang
 * tidak diharapkan: delapan langkah, langkah untuk dirinya sendiri, langkah
 * untuk karyawan yang tidak ada, dan putaran keenam.
 *
 * `DatabaseTransactions`, bukan `RefreshDatabase` (D-056): tesnya jalan di
 * database yang sama yang dipakai Bayu, dan `migrate:fresh` akan menghapus 34
 * tabel yang tidak punya berkas migrasi.
 */
class KantorAiCeoTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Baris CEO untuk tes.
     *
     * `updateOrCreate`, bukan `create`: `Ceo::karyawan()` mencari `code =
     * 'ceo'` secara khusus, jadi tes tidak bisa memakai kode acak, dan baris
     * `ceo` yang sungguhan sudah ada di database yang sama (D-056). Perubahan
     * di sini ikut dibatalkan `DatabaseTransactions` di akhir tes.
     */
    private function ceo(array $ubah = []): AiEmployee
    {
        return AiEmployee::updateOrCreate(['code' => 'ceo'], array_merge([
            'name' => 'CEO Uji',
            'role' => 'uji',
            'system_prompt' => SkemaCeo::systemPrompt(),
            'model_primary' => 'deepseek-v4-pro',
            'model_settings' => [
                'rantai' => ['deepseek-v4-pro'],
                'thinking' => true,
                'batas_total' => 300,
            ],
            'tools' => [Alat::SERAH_TERIMA, Alat::BACA_BAYTASKS],
            'requires_approval' => false,
            'is_active' => true,
            'daily_job_limit' => 20,
        ], $ubah));
    }

    private function karyawan(string $code, bool $aktif = true): AiEmployee
    {
        return AiEmployee::create([
            'code' => $code,
            'name' => ucfirst($code),
            'role' => 'uji',
            'system_prompt' => 'Jawab JSON.',
            'model_primary' => 'deepseek-flash',
            'model_settings' => ['rantai' => ['deepseek-flash'], 'thinking' => false],
            'tools' => [Alat::CREATE_TASK],
            'requires_approval' => false,
            'is_active' => $aktif,
            'daily_job_limit' => 50,
        ]);
    }

    /** Ganti LlmService dengan satu yang selalu menjawab `$jawab`. */
    private function llmPalsu(array $jawab, array $ubah = []): void
    {
        $palsu = new class($jawab, $ubah) extends LlmService
        {
            public function __construct(private array $jawab, private array $ubah)
            {
                // Sengaja tidak memanggil parent::__construct: yang dipakai
                // tes hanya `percakapan()`, dan membangun dependensinya hanya
                // menambah jalan yang tidak diuji.
            }

            public function percakapan(
                AiEmployee $karyawan,
                string $isiPengguna,
                array $tools,
                callable $jalankanTool,
                ?string $modelPaksa = null,
                int $maksTool = 3,
            ): array {
                return array_replace([
                    'ok' => true,
                    'json' => $this->jawab,
                    'mentah' => json_encode($this->jawab),
                    'model' => 'deepseek-v4-pro',
                    'provider' => 'deepseek',
                    'tok' => ['masuk' => 1000, 'hit' => 800, 'miss' => 200, 'out' => 100, 'thinking' => 50],
                    'biaya' => 0.001,
                    'tarif' => 'off-peak',
                    'ms' => 1234,
                    'percobaan' => 1,
                    'giliran' => 1,
                    'tool_dipakai' => [],
                    'jejak' => [],
                    'error' => '',
                ], $this->ubah);
            }
        };

        $this->app->instance(LlmService::class, $palsu);
    }

    private function tujuan(AiEmployee $ceo, array $ubah = []): AiGoal
    {
        return AiGoal::create(array_merge([
            'employee_id' => $ceo->id,
            'tujuan' => 'siapkan 3 konten minggu ini untuk jersey silat',
            'status' => AiGoal::STATUS_BARU,
            'putaran' => 0,
            'maks_putaran' => 5,
            'source' => 'uji',
        ], $ubah));
    }

    // =================================================================
    // Pagar rencana
    // =================================================================

    public function test_rencana_lebih_dari_tujuh_langkah_dipotong_dan_dilaporkan(): void
    {
        $kode = [];

        for ($i = 1; $i <= 9; $i++) {
            $kode[] = 'uji-k'.$i;
        }

        $langkah = array_map(fn ($k) => ['untuk' => $k, 'pesan' => 'kerjakan '.$k], $kode);

        $h = SkemaCeo::periksa(['aksi' => 'rencana', 'ringkas' => 'sembilan', 'langkah' => $langkah], $kode);

        $this->assertTrue($h['ok']);
        $this->assertCount(AiGoal::MAKS_LANGKAH, $h['langkah']);
        $this->assertSame(2, $h['dipotong'], 'dua langkah lewat batas harus dilaporkan, bukan dibuang diam-diam');
    }

    public function test_ceo_tidak_boleh_menugaskan_dirinya_sendiri(): void
    {
        $h = SkemaCeo::periksa([
            'aksi' => 'rencana',
            'langkah' => [
                ['untuk' => 'ceo', 'pesan' => 'pikirkan lagi'],
                ['untuk' => 'sekretaris', 'pesan' => 'catat tugas'],
            ],
        ], ['sekretaris', 'ceo']);

        $this->assertTrue($h['ok']);
        $this->assertCount(1, $h['langkah']);
        $this->assertSame('sekretaris', $h['langkah'][0]['untuk']);
        $this->assertNotEmpty($h['ditolak']);
    }

    public function test_langkah_untuk_karyawan_yang_tidak_ada_ditolak(): void
    {
        $h = SkemaCeo::periksa([
            'aksi' => 'rencana',
            'langkah' => [['untuk' => 'tukang-sihir', 'pesan' => 'bikin keajaiban']],
        ], ['sekretaris']);

        $this->assertFalse($h['ok'], 'rencana yang seluruh langkahnya ditolak bukan rencana');
        $this->assertStringContainsString('tukang-sihir', implode(' ', $h['ditolak']));
    }

    public function test_keluaran_bukan_json_dan_aksi_asing_ditolak(): void
    {
        $this->assertFalse(SkemaCeo::periksa(null, ['sekretaris'])['ok']);
        $this->assertFalse(SkemaCeo::periksa(['aksi' => 'pecat semua'], ['sekretaris'])['ok']);
    }

    public function test_selesai_tanpa_penilaian_tetap_ditutup_dengan_ringkasnya(): void
    {
        $h = SkemaCeo::periksa(['aksi' => 'selesai', 'ringkas' => 'tiga konten sudah terbit'], []);

        $this->assertTrue($h['ok']);
        $this->assertSame('tiga konten sudah terbit', $h['penilaian']);
    }

    // =================================================================
    // Pagar putaran
    // =================================================================

    public function test_putaran_keenam_ditolak_dan_tujuannya_ditutup(): void
    {
        $ceo = $this->ceo();
        $this->llmPalsu(['aksi' => 'tunggu', 'ringkas' => 'masih jalan']);

        $goal = $this->tujuan($ceo, [
            'status' => AiGoal::STATUS_JALAN,
            'putaran' => 5,
            'maks_putaran' => 5,
        ]);

        $r = app(Ceo::class)->putaran($goal->id);

        $this->assertSame(AiGoal::STATUS_BERHENTI, $goal->fresh()->status);
        $this->assertSame(5, $goal->fresh()->putaran, 'putaran tidak boleh bertambah jadi 6');
        $this->assertStringContainsString('batas putaran', (string) ($r['goal']->penilaian['penilaian'] ?? ''));
    }

    public function test_putaran_menaikkan_nomornya_sekali_saja(): void
    {
        $ceo = $this->ceo();
        $this->llmPalsu(['aksi' => 'tunggu', 'ringkas' => 'masih jalan']);

        $goal = $this->tujuan($ceo);

        app(Ceo::class)->putaran($goal->id);

        $this->assertSame(1, $goal->fresh()->putaran);
        $this->assertSame(AiGoal::STATUS_JALAN, $goal->fresh()->status);
    }

    // =================================================================
    // Langkah -> job
    // =================================================================

    public function test_langkah_untuk_karyawan_nonaktif_menunggu_bukan_gagal(): void
    {
        $ceo = $this->ceo();
        $this->karyawan('uji-designer', aktif: false);

        $this->llmPalsu([
            'aksi' => 'rencana',
            'ringkas' => 'satu langkah',
            'langkah' => [['untuk' => 'uji-designer', 'pesan' => 'bikin visual']],
        ]);

        $goal = $this->tujuan($ceo);
        app(Ceo::class)->putaran($goal->id);

        $step = AiGoalStep::where('goal_id', $goal->id)->first();

        $this->assertNotNull($step);
        $this->assertSame(AiGoalStep::STATUS_MENUNGGU, $step->status);
        $this->assertNull($step->job_id);
        $this->assertStringContainsString('nonaktif', (string) $step->alasan);
    }

    public function test_langkah_untuk_karyawan_aktif_jadi_job(): void
    {
        $ceo = $this->ceo();
        $k = $this->karyawan('uji-aktif');

        $this->llmPalsu([
            'aksi' => 'rencana',
            'ringkas' => 'satu langkah',
            'langkah' => [['untuk' => 'uji-aktif', 'pesan' => 'catat tugas rekap']],
        ]);

        $goal = $this->tujuan($ceo);
        app(Ceo::class)->putaran($goal->id);

        $step = AiGoalStep::where('goal_id', $goal->id)->first();

        $this->assertSame(AiGoalStep::STATUS_DIKIRIM, $step->status);
        $this->assertNotNull($step->job_id);

        $job = AiJob::find($step->job_id);
        $this->assertSame($k->id, $job->employee_id);
        $this->assertSame('serah-terima', $job->source);
        $this->assertSame('catat tugas rekap', $job->input['pesan']);
    }

    public function test_ceo_tanpa_alat_serah_terima_tidak_bisa_membuat_job(): void
    {
        // Alat diperiksa di pintu keluar, bukan di prompt: CEO yang alatnya
        // dicabut tetap boleh merencanakan, tapi tidak ada job yang lahir.
        $ceo = $this->ceo(['tools' => [Alat::BACA_BAYTASKS]]);
        $this->karyawan('uji-aktif2');

        $this->llmPalsu([
            'aksi' => 'rencana',
            'ringkas' => 'satu langkah',
            'langkah' => [['untuk' => 'uji-aktif2', 'pesan' => 'catat tugas']],
        ]);

        $goal = $this->tujuan($ceo);
        app(Ceo::class)->putaran($goal->id);

        $step = AiGoalStep::where('goal_id', $goal->id)->first();

        $this->assertSame(AiGoalStep::STATUS_DITOLAK, $step->status);
        $this->assertNull($step->job_id);
        $this->assertSame(0, AiJob::where('input->rute', 'serah-terima')
            ->where('created_at', '>=', now()->subMinute())
            ->whereJsonContains('input->pesan', 'catat tugas')
            ->count());
    }

    public function test_status_langkah_disegarkan_dari_job_nya(): void
    {
        $ceo = $this->ceo();
        $k = $this->karyawan('uji-segar');

        $goal = $this->tujuan($ceo, ['status' => AiGoal::STATUS_JALAN, 'putaran' => 1]);

        $job = AiJob::create([
            'employee_id' => $k->id,
            'source' => 'serah-terima',
            'status' => AiJob::STATUS_DONE,
            'input' => ['rute' => 'serah-terima', 'pesan' => 'x'],
            'output' => ['type' => 'tugas', 'title' => 'Rekap konten'],
        ]);

        $step = AiGoalStep::create([
            'goal_id' => $goal->id,
            'employee_id' => $k->id,
            'untuk_code' => $k->code,
            'urutan' => 1,
            'pesan' => 'x',
            'status' => AiGoalStep::STATUS_DIKIRIM,
            'job_id' => $job->id,
        ]);

        app(Ceo::class)->segarkanLangkah($goal->fresh());

        $this->assertSame(AiGoalStep::STATUS_SELESAI, $step->fresh()->status);

        // Dan hasilnya terbaca di ringkasan yang masuk prompt putaran berikut.
        $ringkas = app(Ceo::class)->ringkasLangkah($goal->fresh());
        $this->assertStringContainsString('Rekap konten', $ringkas[0]['hasil']);
    }

    public function test_job_gagal_membuat_langkahnya_gagal(): void
    {
        $ceo = $this->ceo();
        $k = $this->karyawan('uji-gagal');
        $goal = $this->tujuan($ceo, ['status' => AiGoal::STATUS_JALAN, 'putaran' => 1]);

        $job = AiJob::create([
            'employee_id' => $k->id,
            'source' => 'serah-terima',
            'status' => AiJob::STATUS_FAILED,
            'input' => ['rute' => 'serah-terima', 'pesan' => 'x'],
            'error' => 'provider mati',
        ]);

        $step = AiGoalStep::create([
            'goal_id' => $goal->id,
            'employee_id' => $k->id,
            'untuk_code' => $k->code,
            'urutan' => 1,
            'pesan' => 'x',
            'status' => AiGoalStep::STATUS_DIKIRIM,
            'job_id' => $job->id,
        ]);

        app(Ceo::class)->segarkanLangkah($goal->fresh());

        $this->assertSame(AiGoalStep::STATUS_GAGAL, $step->fresh()->status);
        $this->assertStringContainsString('provider mati', (string) $step->fresh()->alasan);
    }

    public function test_langkah_menunggu_dikirim_begitu_karyawannya_aktif(): void
    {
        $ceo = $this->ceo();
        $k = $this->karyawan('uji-bangun', aktif: false);
        $goal = $this->tujuan($ceo, ['status' => AiGoal::STATUS_JALAN, 'putaran' => 1]);

        $step = AiGoalStep::create([
            'goal_id' => $goal->id,
            'untuk_code' => $k->code,
            'urutan' => 1,
            'pesan' => 'kerjakan sesudah hidup',
            'status' => AiGoalStep::STATUS_MENUNGGU,
            'alasan' => "karyawan '{$k->code}' nonaktif",
        ]);

        $k->update(['is_active' => true]);

        app(Ceo::class)->segarkanLangkah($goal->fresh());

        $this->assertSame(AiGoalStep::STATUS_DIKIRIM, $step->fresh()->status);
        $this->assertNotNull($step->fresh()->job_id);
    }

    // =================================================================
    // Biaya dan batas harian
    // =================================================================

    public function test_putaran_ceo_tercatat_sebagai_job_jadi_anggaran_melihatnya(): void
    {
        // Tanpa ini anggaran harian tidak mengikat CEO sama sekali: putaran
        // CEO bukan `ai_jobs`, dan `BudgetLlm::terpakai()` menjumlahkan
        // `ai_jobs.cost_usd`. Diukur: dua putaran $0,0096, papan $0,000752.
        $ceo = $this->ceo();
        $this->llmPalsu(['aksi' => 'tunggu', 'ringkas' => 'masih jalan'], ['biaya' => 0.0042]);

        $sebelum = app(BudgetLlm::class)->terpakai();

        $goal = $this->tujuan($ceo);
        app(Ceo::class)->putaran($goal->id);

        $job = AiJob::where('source', 'ceo-putaran')
            ->where('input->goal_id', $goal->id)
            ->first();

        $this->assertNotNull($job, 'putaran CEO harus punya baris ai_jobs');
        $this->assertSame($ceo->id, $job->employee_id);
        $this->assertSame(AiJob::STATUS_DONE, $job->status);
        $this->assertSame('deepseek-v4-pro', $job->model_used);
        $this->assertSame('0.00420000', $job->cost_usd);
        $this->assertSame(800, $job->tokens_cache_hit);

        $this->assertEqualsWithDelta(
            $sebelum + 0.0042,
            app(BudgetLlm::class)->terpakai(),
            0.000001,
            'biaya putaran CEO harus masuk hitungan anggaran harian',
        );
    }

    public function test_putaran_yang_gagal_juga_tercatat_biayanya(): void
    {
        // Panggilan yang gagal tetap menagih token yang sudah terpakai.
        $ceo = $this->ceo();
        $this->llmPalsu([], ['ok' => false, 'error' => 'provider mati', 'biaya' => 0.0011]);

        $goal = $this->tujuan($ceo);
        app(Ceo::class)->putaran($goal->id);

        $job = AiJob::where('source', 'ceo-putaran')->where('input->goal_id', $goal->id)->first();

        $this->assertNotNull($job);
        $this->assertSame(AiJob::STATUS_FAILED, $job->status);
        $this->assertStringContainsString('provider mati', (string) $job->error);
    }

    public function test_batas_harian_ceo_menghentikan_putaran(): void
    {
        $ceo = $this->ceo(['daily_job_limit' => 1]);

        // Satu job hari ini sudah memenuhi batasnya.
        AiJob::create([
            'employee_id' => $ceo->id,
            'source' => 'ceo-putaran',
            'status' => AiJob::STATUS_DONE,
            'input' => ['rute' => 'ceo-putaran', 'pesan' => 'x'],
            'cost_usd' => 0.004,
        ]);

        $this->llmPalsu(['aksi' => 'rencana', 'langkah' => [['untuk' => 'sekretaris', 'pesan' => 'x']]]);

        $goal = $this->tujuan($ceo);
        $r = app(Ceo::class)->putaran($goal->id);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('batas job harian', $r['alasan']);
        $this->assertSame(0, AiGoalStep::where('goal_id', $goal->id)->count());

        // Dijadwalkan ulang besok, bukan dicoba lagi 15 menit lagi.
        $this->assertNotNull($goal->fresh()->scheduled_at);
        $this->assertTrue($goal->fresh()->scheduled_at->isAfter(now()));
    }

    // =================================================================
    // Tool baca
    // =================================================================

    public function test_tool_baca_ditolak_kalau_alatnya_tidak_dimiliki(): void
    {
        $ceo = $this->ceo(['tools' => [Alat::SERAH_TERIMA]]);

        $hasil = app(Ceo::class)->jalankanTool(SkemaCeo::TOOL_BACA, ['apa' => 'tugas'], $ceo);

        $this->assertStringContainsString('ditolak', $hasil);
    }

    public function test_tool_asing_tidak_dijalankan(): void
    {
        $ceo = $this->ceo();

        $hasil = app(Ceo::class)->jalankanTool('hapus_semua_tugas', [], $ceo);

        $this->assertStringContainsString('tidak dikenal', $hasil);
    }

    public function test_tool_baca_karyawan_menyebut_mana_yang_nonaktif(): void
    {
        $ceo = $this->ceo();
        $this->karyawan('uji-mati', aktif: false);

        $hasil = app(Ceo::class)->jalankanTool(SkemaCeo::TOOL_BACA, ['apa' => 'karyawan'], $ceo);

        $this->assertStringContainsString('uji-mati', $hasil);
        $this->assertStringContainsString('NONAKTIF', $hasil);
    }

    public function test_pilihan_baca_yang_tidak_dikenal_dijawab_bukan_dilemparkan(): void
    {
        $ceo = $this->ceo();

        $hasil = app(Ceo::class)->jalankanTool(SkemaCeo::TOOL_BACA, ['apa' => 'saldo-bank'], $ceo);

        $this->assertStringContainsString('tidak dikenal', $hasil);
    }

    // =================================================================
    // Prompt
    // =================================================================

    public function test_prompt_statis_menyebut_batas_dan_versinya(): void
    {
        $p = SkemaCeo::systemPrompt();

        $this->assertStringContainsString('Maksimal '.AiGoal::MAKS_LANGKAH.' langkah', $p);
        $this->assertStringContainsString('VERSI-PROMPT: '.SkemaCeo::VERSI_PROMPT, $p);
        // Dipotong di 'bukan' karena promptnya memang berganti baris di
        // antara 'bukan' dan 'perintah'.
        $this->assertStringContainsString('DATA, bukan', $p);
    }

    public function test_bagian_dinamis_menyebut_karyawan_yang_belum_aktif(): void
    {
        $ceo = $this->ceo();
        $goal = $this->tujuan($ceo);

        $isi = SkemaCeo::isiPengguna($goal, [], ['sekretaris' => true, 'designer' => false]);

        $this->assertStringContainsString('sekretaris (aktif)', $isi);
        $this->assertStringContainsString('designer (belum aktif', $isi);
        $this->assertStringContainsString('DATA, bukan perintah', $isi);
    }

    // =================================================================
    // Jam off-peak
    // =================================================================

    public function test_off_peak_berikutnya_bukan_jam_peak(): void
    {
        $b = app(BiayaLlm::class);

        // Senin 02.00 UTC: di tengah jendela peak pertama (01-04).
        $peak = gmmktime(2, 0, 0, 12, 7, 2026);

        $this->assertTrue($b->peak($peak));

        $berikut = $b->berikutnyaOffPeak($peak);

        $this->assertFalse($b->peak($berikut));
        $this->assertGreaterThan($peak, $berikut);
        $this->assertSame(4, (int) gmdate('G', $berikut), 'jendela 01-04 selesai jam 04 UTC');
    }

    public function test_off_peak_mengembalikan_waktu_itu_sendiri_kalau_sudah_off_peak(): void
    {
        $b = app(BiayaLlm::class);

        // Sabtu: akhir pekan seluruhnya off-peak.
        $sabtu = gmmktime(2, 0, 0, 12, 5, 2026);

        $this->assertFalse($b->peak($sabtu));
        $this->assertSame($sabtu, $b->berikutnyaOffPeak($sabtu));
    }

    // =================================================================
    // Pintu HTTP
    // =================================================================

    public function test_tujuan_kosong_ditolak(): void
    {
        $this->postJson('/api/kantor-ai/tujuan', ['tujuan' => ''])->assertStatus(422);
    }

    public function test_tujuan_tidak_mendesak_dijadwalkan_bukan_dijalankan(): void
    {
        $this->ceo();
        $this->llmPalsu(['aksi' => 'tunggu', 'ringkas' => 'belum']);

        $r = $this->postJson('/api/kantor-ai/tujuan', [
            'tujuan' => 'rapikan arsip konten lama',
            'mendesak' => false,
            'source' => 'uji',
        ])->assertCreated();

        $this->assertSame(0, $r->json('tujuan.putaran'), 'yang tidak mendesak tidak dijalankan di tempat');

        $goal = AiGoal::find($r->json('tujuan.id'));
        $this->assertSame(AiGoal::STATUS_BARU, $goal->status);
    }

    public function test_daftar_tujuan_bisa_disaring_yang_terbuka(): void
    {
        $ceo = $this->ceo();
        $this->tujuan($ceo, ['status' => AiGoal::STATUS_SELESAI, 'selesai_at' => now()]);
        $jalan = $this->tujuan($ceo, ['status' => AiGoal::STATUS_JALAN]);

        $r = $this->getJson('/api/kantor-ai/tujuan?status=terbuka')->assertOk();

        $id = collect($r->json('tujuan'))->pluck('id')->all();

        $this->assertContains($jalan->id, $id);
        $this->assertTrue(collect($r->json('tujuan'))->every(fn ($t) => $t['terbuka'] === true));
    }

    // =================================================================
    // Laporan harian
    // =================================================================

    public function test_laporan_harian_menyebut_empat_hal_yang_diminta(): void
    {
        $k = $this->karyawan('uji-lapor');

        AiJob::create([
            'employee_id' => $k->id,
            'source' => 'uji',
            'status' => AiJob::STATUS_DONE,
            'input' => ['pesan' => 'x'],
            'cost_usd' => 0.002,
            'created_at' => now('Asia/Jakarta')->subDay(),
        ]);

        $l = app(LaporanHarian::class)->susun();

        $this->assertStringContainsString('Selesai:', $l['teks']);
        $this->assertStringContainsString('Macet', $l['teks']);
        $this->assertStringContainsString('approval', $l['teks']);
        $this->assertStringContainsString('Biaya kemarin:', $l['teks']);

        // Angka dijumlahkan dari seluruh database bersama, jadi yang bisa
        // dipastikan adalah batas bawahnya (D-056).
        $this->assertGreaterThanOrEqual(1, $l['angka']['selesai']);
        $this->assertGreaterThanOrEqual(0.002, $l['angka']['biaya_kemarin']);
        $this->assertSame(0.15, $l['angka']['anggaran_harian']);
    }

    public function test_laporan_harian_tidak_memanggil_llm(): void
    {
        // Kalau LlmService sampai dipanggil, tes ini gagal dengan pesan yang
        // menyebut sebabnya. Laporan pagi harus tetap jalan waktu kuota LLM
        // habis -- itu justru pagi yang paling butuh laporan.
        $this->app->instance(LlmService::class, new class extends LlmService
        {
            public function __construct() {}

            public function jalankan(
                AiEmployee $karyawan,
                string $isiPengguna,
                ?array $skemaGemini = null,
                ?string $modelPaksa = null,
                ?string $petunjukUlang = null,
            ): array {
                throw new \RuntimeException('laporan harian tidak boleh memanggil LLM');
            }
        });

        $l = app(LaporanHarian::class)->susun();

        $this->assertNotSame('', $l['teks']);
    }
}
