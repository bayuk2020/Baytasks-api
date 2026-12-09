<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Support\WaktuKantorAi;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PATCH /api/n8n/jobs/{id} dan GET /api/n8n/jobs/macet.
 *
 * `/jobs/macet` adalah jaring pengaman D-053: pesan Telegram yang masuk selagi
 * n8n mati memang hilang, tapi job yang SUDAH masuk `ai_jobs` harus tetap bisa
 * dipungut menyusul. Kalau endpoint ini salah, antrian itu menggantung diam-diam.
 *
 * POST /jobs sendiri sudah diuji terpisah di N8nJobDedupeTest (D-046).
 */
class N8nJobUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-job-update-2c47';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.n8n.key' => self::KEY]);
    }

    private function ubah(int $id, array $isi)
    {
        return $this->withHeader('X-N8N-Key', self::KEY)->patchJson("/api/n8n/jobs/{$id}", $isi);
    }

    private function macet(array $query = [])
    {
        $qs = $query ? '?'.http_build_query($query) : '';

        return $this->withHeader('X-N8N-Key', self::KEY)->getJson('/api/n8n/jobs/macet'.$qs);
    }

    private function sekretaris(): AiEmployee
    {
        $e = AiEmployee::where('code', 'sekretaris')->first();

        if (! $e) {
            $this->markTestSkipped('Karyawan `sekretaris` belum ada. Jalankan: php artisan db:seed --class=AiEmployeeSeeder');
        }

        return $e;
    }

    private function buatJob(array $ubah = []): AiJob
    {
        return AiJob::create(array_merge([
            'employee_id' => $this->sekretaris()->id,
            'source' => 'telegram',
            'status' => AiJob::STATUS_QUEUED,
            'input' => ['teks' => 'uji job update'],
            'dedupe_key' => 'tg-uji-update-'.uniqid(),
        ], $ubah));
    }

    // =====================================================================
    // PATCH
    // =====================================================================

    public function test_job_tidak_ada_balas_404(): void
    {
        $this->ubah(999000111, ['status' => 'done'])
            ->assertStatus(404)
            ->assertJson(['success' => false]);
    }

    public function test_status_bisa_diperbarui(): void
    {
        $job = $this->buatJob();

        $r = $this->ubah($job->id, ['status' => 'running']);

        $r->assertStatus(200)->assertJson([
            'success' => true,
            'job' => ['id' => $job->id, 'status' => 'running'],
        ]);
    }

    /**
     * Stempel waktu diisi server kalau n8n tidak mengirimnya, supaya antrian
     * job di UI selalu punya durasi yang bisa ditampilkan.
     */
    public function test_status_running_mengisi_started_at_sendiri(): void
    {
        $job = $this->buatJob();
        $this->assertNull($job->started_at);

        $r = $this->ubah($job->id, ['status' => 'running']);

        $r->assertStatus(200);
        $this->assertNotNull($r->json('job.started_at'), 'started_at tidak diisi sendiri');
        $this->assertNull($r->json('job.finished_at'));
    }

    public function test_status_selesai_mengisi_finished_at_sendiri(): void
    {
        foreach (['done', 'failed', 'expired'] as $status) {
            $job = $this->buatJob();

            $r = $this->ubah($job->id, ['status' => $status]);

            $r->assertStatus(200);
            $this->assertNotNull($r->json('job.finished_at'), "finished_at tidak diisi untuk status {$status}");
        }
    }

    /** Status `waiting_approval` BUKAN selesai -- approval-nya masih menggantung. */
    public function test_waiting_approval_tidak_mengisi_finished_at(): void
    {
        $job = $this->buatJob();

        $r = $this->ubah($job->id, ['status' => 'waiting_approval']);

        $r->assertStatus(200);
        $this->assertNull($r->json('job.finished_at'), 'job yang menunggu approval ditandai selesai');
    }

    public function test_stempel_waktu_kiriman_n8n_dihormati(): void
    {
        $job = $this->buatJob();
        $mulai = WaktuKantorAi::sekarang()->subMinutes(4)->format('Y-m-d\TH:i:00');

        $r = $this->ubah($job->id, ['status' => 'running', 'started_at' => $mulai]);

        $r->assertStatus(200);
        $this->assertSame($mulai.'+07:00', $r->json('job.started_at'));
    }

    public function test_hasil_dan_pemakaian_token_tersimpan(): void
    {
        $job = $this->buatJob();

        $r = $this->ubah($job->id, [
            'status' => 'done',
            'output' => ['type' => 'tugas', 'title' => 'rapat ULD'],
            'model_used' => 'gemini-3.5-flash',
            'tokens_in' => 120,
            'tokens_out' => 45,
        ]);

        $r->assertStatus(200);

        $segar = AiJob::find($job->id);

        $this->assertSame(['type' => 'tugas', 'title' => 'rapat ULD'], $segar->output);
        $this->assertSame('gemini-3.5-flash', $segar->model_used);
        $this->assertSame(120, $segar->tokens_in);
        $this->assertSame(45, $segar->tokens_out);
    }

    public function test_pesan_error_tersimpan(): void
    {
        $job = $this->buatJob();

        $r = $this->ubah($job->id, ['status' => 'failed', 'error' => 'Gemini 503 dua kali']);

        $r->assertStatus(200);
        $this->assertSame('Gemini 503 dua kali', AiJob::find($job->id)->error);
    }

    public function test_body_kosong_ditolak_422(): void
    {
        $job = $this->buatJob();

        $this->ubah($job->id, [])
            ->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_status_di_luar_daftar_ditolak_422(): void
    {
        $job = $this->buatJob();

        $this->ubah($job->id, ['status' => 'kayaknya-beres'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_token_negatif_ditolak_422(): void
    {
        $job = $this->buatJob();

        $this->ubah($job->id, ['tokens_in' => -5])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tokens_in');
    }

    /**
     * `dedupe_key` tidak boleh bisa diubah lewat PATCH. Kalau bisa, kunci
     * anti-dobel bisa dipindah dan satu `update_id` bisa masuk dua kali (D-046).
     */
    public function test_dedupe_key_tidak_bisa_diubah_lewat_patch(): void
    {
        $job = $this->buatJob();
        $asli = $job->dedupe_key;

        $this->ubah($job->id, ['status' => 'done', 'dedupe_key' => 'tg-dibajak-1'])
            ->assertStatus(200);

        $this->assertSame($asli, AiJob::find($job->id)->dedupe_key, 'dedupe_key bisa ditimpa lewat PATCH');
    }

    // =====================================================================
    // MACET
    // =====================================================================

    /** Job `queued` yang lebih tua dari N menit harus terpungut. */
    public function test_job_queued_lama_terpungut(): void
    {
        $job = $this->buatJob();

        // created_at digeser ke belakang lewat query, supaya tidak ditimpa
        // timestamp Eloquent.
        DB::table('ai_jobs')->where('id', $job->id)
            ->update(['created_at' => now()->subMinutes(30)]);

        $r = $this->macet(['menit' => 5]);

        $r->assertStatus(200)->assertJson(['success' => true]);

        $id = collect($r->json('jobs'))->pluck('id')->all();
        $this->assertContains($job->id, $id, 'job queued berumur 30 menit tidak terpungut');
    }

    /** Job yang baru masuk BUKAN macet -- n8n mungkin sedang mengerjakannya. */
    public function test_job_queued_baru_tidak_terpungut(): void
    {
        $job = $this->buatJob();

        $r = $this->macet(['menit' => 5]);

        $id = collect($r->json('jobs'))->pluck('id')->all();
        $this->assertNotContains($job->id, $id, 'job yang baru masuk dianggap macet');
    }

    /** Hanya `queued`. Job `running`, `done`, atau `failed` bukan urusan pemungut. */
    public function test_status_selain_queued_tidak_terpungut(): void
    {
        foreach ([AiJob::STATUS_RUNNING, AiJob::STATUS_DONE, AiJob::STATUS_FAILED] as $status) {
            $job = $this->buatJob(['status' => $status]);

            DB::table('ai_jobs')->where('id', $job->id)
                ->update(['created_at' => now()->subMinutes(30)]);

            $id = collect($this->macet(['menit' => 5])->json('jobs'))->pluck('id')->all();

            $this->assertNotContains($job->id, $id, "job berstatus {$status} ikut terpungut");
        }
    }

    public function test_jumlah_cocok_dengan_isi_jobs(): void
    {
        $r = $this->macet(['menit' => 5]);

        $r->assertStatus(200);
        $this->assertSame(count($r->json('jobs')), $r->json('jumlah'));
    }

    /** Batas dipagari 100, supaya satu panggilan tidak menarik seluruh antrian. */
    public function test_limit_dipagari_seratus(): void
    {
        $r = $this->macet(['menit' => 0, 'limit' => 5000]);

        $r->assertStatus(200);
        $this->assertLessThanOrEqual(100, count($r->json('jobs')));
    }

    public function test_employee_code_ikut_dibawa(): void
    {
        $job = $this->buatJob();

        DB::table('ai_jobs')->where('id', $job->id)
            ->update(['created_at' => now()->subMinutes(30)]);

        $baris = collect($this->macet(['menit' => 5])->json('jobs'))
            ->firstWhere('id', $job->id);

        $this->assertNotNull($baris);
        $this->assertSame('sekretaris', $baris['employee_code'], 'employee_code tidak ikut -- n8n tidak tahu workflow mana yang harus jalan');
    }

    /** Waktu keluar ISO +07:00, bukan epoch ms seperti endpoint web lama. */
    public function test_waktu_keluar_iso_bukan_epoch(): void
    {
        $job = $this->buatJob();

        $r = $this->ubah($job->id, ['status' => 'running']);

        $r->assertStatus(200);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+07:00$/',
            $r->json('job.created_at'),
            'created_at bukan ISO +07:00'
        );
    }
}
