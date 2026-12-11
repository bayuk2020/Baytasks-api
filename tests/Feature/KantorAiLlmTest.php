<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Models\AiNotice;
use App\Services\KantorAi\BiayaLlm;
use App\Services\KantorAi\BudgetLlm;
use App\Services\KantorAi\LlmService;
use App\Services\KantorAi\SkemaSekretaris;
use App\Services\KantorAi\TelegramKantorAi;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * FASE 1 — otak bersama.
 *
 * `DatabaseTransactions`, BUKAN `RefreshDatabase` (D-056): phpunit.xml repo ini
 * menunjuk ke MySQL `baytasks` yang sebenarnya, dan migrasi hanya bisa
 * membangun 17 dari 47 tabel.
 *
 * Nol panggilan jaringan di berkas ini. LlmService diganti palsu lewat
 * container, jadi yang diuji di sini perilaku endpoint, bukan kemampuan
 * model. Bukti bahwa rantai aslinya benar-benar jalan (Gemini 429 lalu
 * DeepSeek menjawab, dan cache hit di panggilan kedua) diambil dari
 * panggilan NYATA, dan angkanya ada di D-065 — bukan dipalsukan di sini.
 */
class KantorAiLlmTest extends TestCase
{
    use DatabaseTransactions;

    private function header(): array
    {
        return ['X-N8N-Key' => (string) config('services.n8n.key')];
    }

    private function karyawan(array $ubah = []): AiEmployee
    {
        return AiEmployee::create(array_merge([
            'code' => 'uji-llm-'.uniqid(),
            'name' => 'Uji LLM',
            'role' => 'uji',
            'system_prompt' => 'Jawab JSON.',
            'model_primary' => 'deepseek-flash',
            'model_fallback' => 'gemini-3.5-flash-lite',
            'tools' => [],
            'requires_approval' => false,
            'is_active' => true,
            'daily_job_limit' => 50,
        ], $ubah));
    }

    /** LlmService palsu: tidak menyentuh jaringan, jawabannya ditentukan uji. */
    private function palsu(array $jawaban, ?array $tok = null, float $biaya = 0.0): void
    {
        $tok ??= ['masuk' => 1000, 'hit' => 900, 'miss' => 100, 'out' => 50, 'thinking' => 0];

        $fake = new class($jawaban, $tok, $biaya) extends LlmService
        {
            public int $dipanggil = 0;

            public array $petunjuk = [];

            public function __construct(private array $jawaban, private array $tok, private float $biaya)
            {
                parent::__construct(new BiayaLlm, app(BudgetLlm::class));
            }

            public function jalankan(
                AiEmployee $karyawan,
                string $isiPengguna,
                ?array $skemaGemini = null,
                ?string $modelPaksa = null,
                ?string $petunjukUlang = null,
            ): array {
                $this->dipanggil++;
                $this->petunjuk[] = $petunjukUlang;

                $json = $this->jawaban[min($this->dipanggil, count($this->jawaban)) - 1];

                return [
                    'ok' => true,
                    'json' => $json,
                    'mentah' => json_encode($json),
                    'model' => $modelPaksa ?: 'deepseek-flash',
                    'provider' => 'deepseek',
                    'tok' => $this->tok,
                    'biaya' => $this->biaya,
                    'tarif' => 'off-peak',
                    'ms' => 1234,
                    'percobaan' => 1,
                    'jejak' => [],
                    'error' => '',
                ];
            }
        };

        $this->app->instance(LlmService::class, $fake);
    }

    private function jawabanSah(array $ubah = []): array
    {
        return array_merge([
            'type' => 'tugas',
            'title' => 'Judul uji',
            'balasan' => '',
            'due_at' => '',
            'recurrence' => '',
            'project_code' => 'P1',
            'kontak' => '',
            'confidence' => 0.95,
        ], $ubah);
    }

    // =================================================================
    // Tarif dan biaya
    // =================================================================

    public function test_jam_peak_deepseek_sesuai_dokumentasi(): void
    {
        $b = new BiayaLlm;

        // Senin 2026-12-07. 02.00 UTC = dalam 01-04 -> peak.
        $this->assertTrue($b->peak(strtotime('2026-12-07 02:00:00 UTC')));
        // 05.00 UTC = celah antara dua jendela -> off-peak.
        $this->assertFalse($b->peak(strtotime('2026-12-07 05:00:00 UTC')));
        // 09.00 UTC = dalam 06-10 -> peak.
        $this->assertTrue($b->peak(strtotime('2026-12-07 09:00:00 UTC')));
        // 10.00 UTC = tepat batas atas, sudah off-peak.
        $this->assertFalse($b->peak(strtotime('2026-12-07 10:00:00 UTC')));
        // Sabtu jam peak pun tetap off-peak.
        $this->assertFalse($b->peak(strtotime('2026-12-12 02:00:00 UTC')));
    }

    public function test_biaya_cache_hit_jauh_lebih_murah_daripada_miss(): void
    {
        $b = new BiayaLlm;

        $semuaHit = $b->hitung('deepseek-flash', ['hit' => 1_000_000, 'miss' => 0, 'out' => 0], false);
        $semuaMiss = $b->hitung('deepseek-flash', ['hit' => 0, 'miss' => 1_000_000, 'out' => 0], false);

        $this->assertEquals(0.003, $semuaHit);
        $this->assertEquals(0.15, $semuaMiss);
        // 50x, persis seperti di halaman tarif resmi.
        $this->assertEquals(50.0, round($semuaMiss / $semuaHit, 1));
    }

    public function test_tarif_peak_dua_kali_off_peak(): void
    {
        $b = new BiayaLlm;
        $tok = ['hit' => 10_000, 'miss' => 5_000, 'out' => 500];

        $this->assertEquals(
            2 * $b->hitung('deepseek-v4-pro', $tok, false),
            $b->hitung('deepseek-v4-pro', $tok, true)
        );
    }

    public function test_model_tanpa_tarif_dihitung_nol_dan_tidak_berbayar(): void
    {
        $b = new BiayaLlm;

        $this->assertEquals(0.0, $b->hitung('gemini-3.5-flash-lite', ['miss' => 999_999, 'out' => 999]));
        $this->assertFalse($b->berbayar('gemini-3.5-flash-lite'));
        $this->assertTrue($b->berbayar('deepseek-flash'));
    }

    // =================================================================
    // Budget
    // =================================================================

    public function test_budget_terpakai_dihitung_dari_ai_jobs_hari_ini(): void
    {
        $e = $this->karyawan();

        // Diukur sebagai SELISIH, bukan angka mutlak: `ai_jobs` di database
        // ini berisi job nyata hari ini juga, dan uji yang memaku angka
        // mutlak akan merah besok pagi tanpa ada yang rusak.
        $budget = app(BudgetLlm::class);
        $awal = $budget->terpakai();

        AiJob::create([
            'employee_id' => $e->id, 'source' => 'uji', 'status' => 'done',
            'cost_usd' => '0.05000000',
        ]);
        AiJob::create([
            'employee_id' => $e->id, 'source' => 'uji', 'status' => 'done',
            'cost_usd' => '0.02500000',
        ]);
        // Kemarin tidak ikut dihitung.
        $tua = AiJob::create([
            'employee_id' => $e->id, 'source' => 'uji', 'status' => 'done',
            'cost_usd' => '9.00000000',
        ]);
        $tua->forceFill(['created_at' => now()->subDay()])->save();

        $this->assertEquals(0.075, round($budget->terpakai() - $awal, 6));
    }

    public function test_budget_habis_begitu_terpakai_melewati_batas(): void
    {
        config(['kantor_ai.budget.harian_usd' => 0.10]);
        $e = $this->karyawan();

        AiJob::create([
            'employee_id' => $e->id, 'source' => 'uji', 'status' => 'done',
            'cost_usd' => '0.10000000',
        ]);

        $this->assertTrue(app(BudgetLlm::class)->habis());
    }

    public function test_notifikasi_budget_hanya_sekali_sehari(): void
    {
        $tg = new class extends TelegramKantorAi
        {
            public int $n = 0;

            public function kirim(string $pesan, ?string $chatId = null): bool
            {
                $this->n++;

                return true;
            }
        };

        $budget = app(BudgetLlm::class);

        $this->assertTrue($budget->beriTahuSekali($tg));
        $this->assertFalse($budget->beriTahuSekali($tg));
        $this->assertFalse($budget->beriTahuSekali($tg));

        $this->assertSame(1, $tg->n);
        $this->assertSame(1, AiNotice::where('code', AiNotice::BUDGET_HABIS)
            ->where('tanggal', now()->format('Y-m-d'))->count());
    }

    // =================================================================
    // Rantai model
    // =================================================================

    public function test_rantai_dibaca_dari_model_settings_bukan_hardcode(): void
    {
        $e = $this->karyawan(['model_settings' => [
            'rantai' => ['deepseek-flash', 'glm-4.7-flash', 'gemini-3.5-flash-lite'],
        ]]);

        $rantai = app(LlmService::class)->rantai($e);

        $this->assertSame([
            ['deepseek-flash', 'deepseek'],
            ['glm-4.7-flash', 'zai'],
            ['gemini-3.5-flash-lite', 'gemini'],
        ], $rantai);
    }

    public function test_rantai_jatuh_ke_model_primary_kalau_settings_kosong(): void
    {
        $e = $this->karyawan(['model_settings' => null]);

        $this->assertSame([
            ['deepseek-flash', 'deepseek'],
            ['gemini-3.5-flash-lite', 'gemini'],
        ], app(LlmService::class)->rantai($e));
    }

    public function test_budget_habis_membuang_model_berbayar_tapi_menyisakan_yang_gratis(): void
    {
        $e = $this->karyawan(['model_settings' => [
            'rantai' => ['deepseek-flash', 'deepseek-v4-pro', 'gemini-3.5-flash-lite'],
        ]]);

        $rantai = app(LlmService::class)->rantai($e, null, true);

        $this->assertSame([['gemini-3.5-flash-lite', 'gemini']], $rantai);
    }

    public function test_model_tanpa_provider_dilewati_bukan_bikin_error(): void
    {
        $e = $this->karyawan(['model_settings' => [
            'rantai' => ['model-karangan-yang-tidak-ada', 'deepseek-flash'],
        ]]);

        $this->assertSame([['deepseek-flash', 'deepseek']], app(LlmService::class)->rantai($e));
    }

    // =================================================================
    // Endpoint
    // =================================================================

    public function test_tanpa_header_n8n_key_ditolak(): void
    {
        $this->postJson('/api/n8n/llm', ['employee_code' => 'sekretaris', 'pesan' => 'halo'])
            ->assertStatus(401);
    }

    public function test_karyawan_tidak_ada_404_dan_nonaktif_409(): void
    {
        $this->postJson('/api/n8n/llm', [
            'employee_code' => 'tidak-ada-sama-sekali', 'pesan' => 'halo',
        ], $this->header())->assertStatus(404);

        $e = $this->karyawan(['is_active' => false]);

        $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'halo',
        ], $this->header())->assertStatus(409);
    }

    public function test_pesan_wajib_ada(): void
    {
        $e = $this->karyawan();

        $this->postJson('/api/n8n/llm', ['employee_code' => $e->code], $this->header())
            ->assertStatus(422);
    }

    public function test_panggilan_sukses_mencatat_token_biaya_dan_tarif_ke_ai_jobs(): void
    {
        $e = $this->karyawan();
        $this->pakaiSkemaSekretaris($e);
        $this->palsu([$this->jawabanSah()], null, 0.00012345);

        $r = $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'bikin hero section portfolio', 'source' => 'uji',
        ], $this->header())->assertOk();

        $job = AiJob::find($r->json('job_id'));

        $this->assertNotNull($job);
        $this->assertSame('deepseek-flash', $job->model_used);
        $this->assertSame('deepseek', $job->provider_used);
        $this->assertSame(1000, $job->tokens_in);
        $this->assertSame(900, $job->tokens_cache_hit);
        $this->assertSame(100, $job->tokens_cache_miss);
        $this->assertSame(50, $job->tokens_out);
        $this->assertSame('0.00012345', $job->cost_usd);
        $this->assertSame('off-peak', $job->tarif);
        $this->assertSame(AiJob::STATUS_DONE, $job->status);
        $this->assertTrue($r->json('cache_hit'));
    }

    public function test_karyawan_tanpa_schema_tidak_divalidasi_sebagai_sekretaris(): void
    {
        // Karyawan yang codenya bukan `sekretaris` tidak punya entri schema,
        // jadi jawabannya TIDAK dilewatkan whitelist SkemaSekretaris.
        $e = $this->karyawan();
        $this->palsu([['apa' => 'saja']]);

        $r = $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'apa saja',
        ], $this->header())->assertOk();

        // Tanpa `type`, Laravel tidak tahu ini perbuatan apa, jadi `hasil`
        // tetap kosong dan jawabannya disimpan apa adanya di `mentah`
        // sebagai TEKS -- bukan array (D-070 bagian 8). Dulu `mentah` diisi
        // array yang sudah diurai, jadi jawaban yang gagal diurai hilang
        // tanpa jejak.
        $this->assertNull($r->json('hasil'));
        $this->assertSame('{"apa":"saja"}', $r->json('mentah'));
    }

    public function test_karyawan_tanpa_schema_dengan_type_mendapat_hasil_apa_adanya(): void
    {
        // FASE 4: Designer dan Publisher tidak punya entri schema, tapi
        // jawabannya tetap harus sampai ke pintu keluar. Yang memeriksanya
        // SkemaDesainer/SkemaPublisher di pintu keluar, bukan di sini.
        $e = $this->karyawan();
        $this->palsu([['type' => 'desain', 'title' => 'Kartu', 'html' => '<html></html>']]);

        $r = $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'bikin kartu',
        ], $this->header())->assertOk();

        $this->assertSame('desain', $r->json('hasil.type'));
        $this->assertSame('<html></html>', $r->json('hasil.html'));
        $this->assertNull($r->json('mentah'), 'yang sudah terurai tidak perlu disalin dua kali');
    }

    public function test_job_yang_sudah_dijawab_tidak_dibayar_dua_kali(): void
    {
        $e = $this->karyawan();
        $job = AiJob::create([
            'employee_id' => $e->id, 'source' => 'telegram', 'status' => 'running',
        ]);

        $this->palsu([$this->jawabanSah()], null, 0.00005);

        // `sekarang` yang BERBEDA di panggilan kedua: itu persis keadaan
        // nyatanya. Webhook Telegram yang diulang beberapa detik kemudian
        // membawa pesan yang sama tapi jam yang berbeda, dan versi pertama
        // pagar ini menghitung sidik dari isi dinamis -- jadi tidak pernah
        // menyala sekali pun sampai dibuktikan lewat panggilan nyata.
        $kirim = fn (string $sekarang) => $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code,
            'pesan' => 'pesan yang sama',
            'job_id' => $job->id,
            'sekarang' => $sekarang,
        ], $this->header());

        $pertama = $kirim('Senin, 2026-12-07T08:00:00+07:00')->assertOk();
        $this->assertEquals(0.00005, $pertama->json('biaya_usd'));

        $kedua = $kirim('Senin, 2026-12-07T08:00:04+07:00')->assertOk();

        // Webhook Telegram yang dikirim dua kali tidak boleh menagih dua kali.
        $this->assertEquals(0.0, $kedua->json('biaya_usd'));
        $this->assertSame('job yang sudah dijawab', $kedua->json('diambil_dari'));
        $this->assertSame(1, AiJob::where('employee_id', $e->id)->count());
    }

    // =================================================================
    // Validasi keluaran dan satu kali ulang
    // =================================================================

    public function test_type_di_luar_enum_jadi_ambigu(): void
    {
        $h = SkemaSekretaris::periksa(['type' => 'karangan', 'confidence' => 0.99], 'teks apa pun');

        $this->assertSame('ambigu', $h['type']);
        $this->assertTrue($h['ambigu']);
        $this->assertStringContainsString('type tidak dikenal', $h['alasan']);
    }

    public function test_ngobrol_tidak_kena_ambang_keyakinan(): void
    {
        $h = SkemaSekretaris::periksa([
            'type' => 'ngobrol', 'balasan' => 'Halo, siap bantu.', 'confidence' => 0.1,
        ], 'halo');

        $this->assertSame('ngobrol', $h['type']);
        $this->assertFalse($h['ambigu']);
        $this->assertSame('Halo, siap bantu.', $h['balasan']);
    }

    public function test_butuh_ulang_hanya_untuk_kesalahan_yang_bisa_diperbaiki(): void
    {
        $ulang = function (array $mentah, string $teks = 'x') {
            return SkemaSekretaris::butuhUlang($mentah, SkemaSekretaris::periksa($mentah, $teks), $teks);
        };

        // type di luar enum -> ulang, kode bentuk
        $this->assertSame('bentuk', $ulang(['type' => 'karangan', 'confidence' => 0.9])['kode']);

        // wa tanpa kontak -> ulang
        $perlu = $ulang(['type' => 'wa', 'kontak' => '', 'confidence' => 0.9, 'title' => 'x']);
        $this->assertSame('wa_tanpa_kontak', $perlu['kode']);
        $this->assertStringContainsString('kontak', $perlu['pesan']);

        // ambigu BUKAN alasan mengulang: itu jawaban yang sah
        $this->assertNull($ulang(['type' => 'ambigu', 'confidence' => 0.2, 'title' => 'x']));

        // tugas biasa yang benar -> tidak perlu ulang
        $this->assertNull($ulang($this->jawabanSah()));
    }

    public function test_pemicu_mungkin_wa_mati_secara_bawaan(): void
    {
        $tugas = $this->jawabanSah(['type' => 'tugas']);
        $teks = 'wa pak kaprodi bilang revisi web prodi udh live';

        $this->assertNull(SkemaSekretaris::butuhUlang(
            $tugas, SkemaSekretaris::periksa($tugas, $teks), $teks
        ));
    }

    /**
     * Pemicu `mungkin_wa` harus menyala untuk kelima sampel `wa` di
     * eval/samples.csv, dan DIAM untuk pesan kerja biasa. Daftar kata di
     * SkemaSekretaris memakai batas kata justru karena dua baris terakhir di
     * bawah: "chatbot" dan "blm dikirim" pernah jadi jebakan yang jelas.
     */
    public function test_pemicu_mungkin_wa_menyala_untuk_pesan_kirim_pesan(): void
    {
        // Pemicunya MATI secara bawaan (diukur: tidak menambah skor, hanya
        // menambah ongkos). Yang diuji di sini perilakunya saat dinyalakan.
        config(['kantor_ai.schema.sekretaris.ulang_mungkin_wa' => true]);

        $tugas = $this->jawabanSah(['type' => 'tugas']);
        $kode = function (string $teks) use ($tugas) {
            $p = SkemaSekretaris::butuhUlang($tugas, SkemaSekretaris::periksa($tugas, $teks), $teks);

            return $p['kode'] ?? null;
        };

        foreach ([
            'wa pak kaprodi bilang revisi web prodi udh live',
            'kabari mas admin ULD konten ig minggu ini blm dikirim',
            'chat klien jersey bilang dp masuk, produksi mulai senin',
            'wa temen sirute servernya tak restart jam 10 malem',
            'kirim ke grup bimbingan link jurnal yg kemarin',
        ] as $teks) {
            $this->assertSame('mungkin_wa', $kode($teks), "seharusnya menyala: {$teks}");
        }

        foreach ([
            'ide konten linkedin: cerita bikin chatbot RAG kampus',
            'cariin 10 jurnal sinta ttg sistem pakar buat anak bimbingan',
            'cek payment cikal sm nanti sore ingetin follow up kabyra',
            'bikin skema db pencatatan kas RT',
        ] as $teks) {
            $this->assertNull($kode($teks), "seharusnya DIAM: {$teks}");
        }
    }

    public function test_ulangan_mungkin_wa_hanya_dipakai_kalau_membenarkan_dugaan(): void
    {
        // Model bertahan: jawaban kedua tetap tugas -> ulangan DITOLAK,
        // jawaban pertama yang dipakai.
        $tetapTugas = $this->jawabanSah(['type' => 'tugas']);
        $this->assertFalse(SkemaSekretaris::terimaUlangan(
            'mungkin_wa', $tetapTugas, SkemaSekretaris::periksa($tetapTugas, 'x')
        ));

        // Model membenarkan: wa dengan kontak -> ulangan dipakai.
        $jadiWa = $this->jawabanSah(['type' => 'wa', 'kontak' => 'pak kaprodi', 'project_code' => '']);
        $this->assertTrue(SkemaSekretaris::terimaUlangan(
            'mungkin_wa', $jadiWa, SkemaSekretaris::periksa($jadiWa, 'x')
        ));

        // wa tanpa kontak -> tetap ditolak, karena tidak terpakai di hilir.
        $waKosong = $this->jawabanSah(['type' => 'wa', 'kontak' => '']);
        $this->assertFalse(SkemaSekretaris::terimaUlangan(
            'mungkin_wa', $waKosong, SkemaSekretaris::periksa($waKosong, 'x')
        ));
    }

    /**
     * Karyawan uji diberi schema Sekretaris lewat config, BUKAN dengan
     * memakai code `sekretaris` -- baris itu milik produksi dan codenya
     * unique, jadi uji tidak boleh menumpanginya.
     */
    private function pakaiSkemaSekretaris(AiEmployee $e): void
    {
        config(['kantor_ai.schema.'.$e->code => config('kantor_ai.schema.sekretaris')]);
    }

    public function test_wa_tanpa_kontak_diulang_sekali_dan_hasil_kedua_dipakai(): void
    {
        $e = $this->karyawan();
        $this->pakaiSkemaSekretaris($e);

        $this->palsu([
            $this->jawabanSah(['type' => 'wa', 'kontak' => '', 'project_code' => '']),
            $this->jawabanSah(['type' => 'wa', 'kontak' => 'pak kaprodi', 'project_code' => '']),
        ]);

        $r = $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'wa pak kaprodi bilang revisi udh live',
        ], $this->header())->assertOk();

        $this->assertSame('wa', $r->json('hasil.type'));
        $this->assertSame('pak kaprodi', $r->json('hasil.kontak'));
        $this->assertSame('wa_tanpa_kontak (jawaban kedua dipakai)', $r->json('diulang_karena'));
        // Dua panggilan, dua kali token: biayanya dijumlahkan, bukan ditimpa.
        $this->assertSame(2000, $r->json('tokens.masuk'));
        $this->assertSame(2, $r->json('percobaan'));
    }

    public function test_ulang_bisa_dimatikan_pemanggil(): void
    {
        $e = $this->karyawan();
        $this->pakaiSkemaSekretaris($e);

        $this->palsu([
            $this->jawabanSah(['type' => 'wa', 'kontak' => '']),
            $this->jawabanSah(['type' => 'wa', 'kontak' => 'seharusnya tidak dipakai']),
        ]);

        $r = $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'wa seseorang', 'ulang' => false,
        ], $this->header())->assertOk();

        $this->assertSame('', $r->json('hasil.kontak'));
        $this->assertNull($r->json('diulang_karena'));
        $this->assertSame(1, $r->json('percobaan'));
    }

    public function test_catat_false_tidak_menulis_ai_jobs(): void
    {
        $e = $this->karyawan();
        $sebelum = AiJob::count();
        $this->palsu([$this->jawabanSah()], null, 0.001);

        $this->postJson('/api/n8n/llm', [
            'employee_code' => $e->code, 'pesan' => 'halo', 'catat' => false,
        ], $this->header())->assertOk()->assertJsonPath('job_id', null);

        $this->assertSame($sebelum, AiJob::count());
    }
}
