<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Services\KantorAi\KedaluwarsaTanyaBalik;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Status `waiting_input` / `cancelled` dan kedaluwarsa 24 jam (D-063).
 *
 * Yang dijaga di sini persis lubang yang ditemukan di uji Langkah 6: enam job
 * sapaan duduk di `waiting_approval` selamanya. Dua hal yang harus benar
 * sekaligus -- statusnya terpisah dari approval aksi keluar, DAN ada yang
 * menutupnya kalau tidak pernah dijawab.
 *
 * `DatabaseTransactions`, BUKAN `RefreshDatabase` (D-056): phpunit.xml menunjuk
 * ke MySQL `baytasks` yang sebenarnya.
 */
class KantorAiTanyaBalikTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-tanya-balik-9f31';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.n8n.key' => self::KEY]);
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
            'status' => AiJob::STATUS_WAITING_INPUT,
            'input' => ['teks' => 'halo'],
            'output' => ['ambigu' => true, 'alasan' => ''],
            'dedupe_key' => 'tg-uji-tanya-'.uniqid(),
        ], $ubah));
    }

    private function ubah(int $id, array $isi)
    {
        return $this->withHeader('X-N8N-Key', self::KEY)->patchJson("/api/n8n/jobs/{$id}", $isi);
    }

    private function tuakan(AiJob $job, int $jam): void
    {
        // `created_at` yang dipakai scope, jadi itu yang dimundurkan.
        AiJob::where('id', $job->id)->update(['created_at' => now()->subHours($jam)]);
    }

    // =====================================================================
    // Endpoint menerima status baru
    // =====================================================================

    public function test_patch_menerima_waiting_input(): void
    {
        $job = $this->buatJob(['status' => AiJob::STATUS_RUNNING]);

        $this->ubah($job->id, ['status' => 'waiting_input'])
            ->assertOk()
            ->assertJsonPath('job.status', 'waiting_input');
    }

    public function test_patch_menerima_cancelled_dan_mengisi_finished_at(): void
    {
        $job = $this->buatJob();

        $this->ubah($job->id, ['status' => 'cancelled'])->assertOk();

        $segar = $job->fresh();

        $this->assertSame('cancelled', $segar->status);
        $this->assertNotNull($segar->finished_at, 'cancelled itu status selesai, finished_at wajib terisi');
    }

    /** `waiting_input` BELUM selesai -- jawabannya masih ditunggu. */
    public function test_waiting_input_tidak_mengisi_finished_at(): void
    {
        $job = $this->buatJob(['status' => AiJob::STATUS_RUNNING]);

        $this->ubah($job->id, ['status' => 'waiting_input'])->assertOk();

        $this->assertNull($job->fresh()->finished_at);
    }

    public function test_status_di_luar_daftar_ditolak_422(): void
    {
        $job = $this->buatJob();

        $this->ubah($job->id, ['status' => 'menggantung'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->assertSame(AiJob::STATUS_WAITING_INPUT, $job->fresh()->status);
    }

    // =====================================================================
    // Kedaluwarsa 24 jam
    // =====================================================================

    public function test_waiting_input_lewat_24_jam_jadi_cancelled(): void
    {
        $job = $this->buatJob();
        $this->tuakan($job, 25);

        $hasil = app(KedaluwarsaTanyaBalik::class)->jalankan();

        $segar = $job->fresh();

        $this->assertContains($job->id, $hasil['ids']);
        $this->assertSame(AiJob::STATUS_CANCELLED, $segar->status);
        $this->assertNotNull($segar->finished_at);
    }

    public function test_sebabnya_dicatat_di_output_tanpa_menghapus_isi_lama(): void
    {
        $job = $this->buatJob(['output' => ['ambigu' => true, 'alasan' => 'reminder tanpa due_at']]);
        $this->tuakan($job, 30);

        app(KedaluwarsaTanyaBalik::class)->jalankan();

        $out = $job->fresh()->output;

        $this->assertTrue($out['ambigu'], 'isi output lama tidak boleh ikut terhapus');
        $this->assertSame('reminder tanpa due_at', $out['alasan']);
        $this->assertArrayHasKey('kedaluwarsa', $out);
        $this->assertStringContainsString('24 jam', $out['kedaluwarsa']['sebab']);
    }

    public function test_waiting_input_yang_masih_baru_tidak_disentuh(): void
    {
        $job = $this->buatJob();
        $this->tuakan($job, 2);

        $hasil = app(KedaluwarsaTanyaBalik::class)->jalankan();

        $this->assertNotContains($job->id, $hasil['ids']);
        $this->assertSame(AiJob::STATUS_WAITING_INPUT, $job->fresh()->status);
    }

    /**
     * Inti pemisahan status: approval aksi keluar punya batas sendiri 72 jam
     * (aturan keras #4) dan TIDAK boleh ikut ditutup oleh kedaluwarsa 24 jam.
     * Kalau uji ini jatuh, permintaan kirim WhatsApp bisa hilang diam-diam.
     */
    public function test_waiting_approval_tidak_ikut_kedaluwarsa(): void
    {
        $job = $this->buatJob([
            'status' => AiJob::STATUS_WAITING_APPROVAL,
            'output' => ['type' => 'wa', 'title' => 'Kabari revisi web prodi sudah live'],
        ]);
        $this->tuakan($job, 48);

        app(KedaluwarsaTanyaBalik::class)->jalankan();

        $this->assertSame(AiJob::STATUS_WAITING_APPROVAL, $job->fresh()->status);
    }

    public function test_batas_jam_bisa_ditimpa(): void
    {
        $job = $this->buatJob();
        $this->tuakan($job, 3);

        // 24 jam: belum lewat.
        app(KedaluwarsaTanyaBalik::class)->jalankan();
        $this->assertSame(AiJob::STATUS_WAITING_INPUT, $job->fresh()->status);

        // 2 jam: sudah lewat.
        app(KedaluwarsaTanyaBalik::class)->jalankan(2);
        $this->assertSame(AiJob::STATUS_CANCELLED, $job->fresh()->status);
    }

    /**
     * Balapan antara Bayu menekan tombol dan kedaluwarsa berjalan: yang menang
     * harus jawaban Bayu. Disimulasikan dengan mengubah status lebih dulu,
     * lalu menjalankan kedaluwarsa atas job yang sudah tidak `waiting_input`.
     */
    public function test_job_yang_sudah_dijawab_tidak_ditimpa_jadi_cancelled(): void
    {
        $job = $this->buatJob();
        $this->tuakan($job, 40);

        AiJob::where('id', $job->id)->update(['status' => AiJob::STATUS_DONE]);

        $hasil = app(KedaluwarsaTanyaBalik::class)->jalankan();

        $this->assertNotContains($job->id, $hasil['ids']);
        $this->assertSame(AiJob::STATUS_DONE, $job->fresh()->status);
    }

    public function test_command_kering_tidak_mengubah_apa_pun(): void
    {
        $job = $this->buatJob();
        $this->tuakan($job, 26);

        $this->artisan('kantor-ai:kedaluwarsa-tanya-balik', ['--kering' => true])
            ->assertExitCode(0);

        $this->assertSame(AiJob::STATUS_WAITING_INPUT, $job->fresh()->status);
    }

    public function test_command_tanpa_kering_menutup_job(): void
    {
        $job = $this->buatJob();
        $this->tuakan($job, 26);

        $this->artisan('kantor-ai:kedaluwarsa-tanya-balik')->assertExitCode(0);

        $this->assertSame(AiJob::STATUS_CANCELLED, $job->fresh()->status);
    }

    // =====================================================================
    // Daftar status
    // =====================================================================

    public function test_cancelled_terhitung_selesai_dan_bukan_terbuka(): void
    {
        $this->assertContains(AiJob::STATUS_CANCELLED, AiJob::STATUS_SELESAI);
        $this->assertNotContains(AiJob::STATUS_CANCELLED, AiJob::STATUS_TERBUKA);
        $this->assertContains(AiJob::STATUS_WAITING_INPUT, AiJob::STATUS_TERBUKA);
        $this->assertNotContains(AiJob::STATUS_WAITING_INPUT, AiJob::STATUS_SELESAI);
    }
}
