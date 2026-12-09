<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Models\Approval;
use App\Services\KantorAi\Alat;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Angka yang dipakai halaman "Kantor AI".
 *
 * Yang diuji di sini bukan tampilannya, tapi hal yang membuat layar pantau
 * berguna atau menyesatkan: "hari ini" harus berarti hari yang sama dengan
 * pengaman `daily_job_limit`, biaya harus dijumlahkan per karyawan, dan job
 * yang belum selesai harus bisa dipisahkan dari yang sudah.
 */
class KantorAiPapanTest extends TestCase
{
    use DatabaseTransactions;

    private function karyawan(array $ubah = []): AiEmployee
    {
        return AiEmployee::create(array_merge([
            'code' => 'uji-papan-'.uniqid(),
            'name' => 'Uji Papan',
            'role' => 'uji',
            'system_prompt' => 'Jawab JSON.',
            'model_primary' => 'deepseek-flash',
            'model_settings' => ['rantai' => ['deepseek-flash', 'gemini-3.5-flash-lite'], 'thinking' => false],
            'tools' => [Alat::CREATE_TASK, Alat::KIRIM_WA],
            'requires_approval' => false,
            'is_active' => true,
            'daily_job_limit' => 5,
        ], $ubah));
    }

    private function job(AiEmployee $k, array $ubah = []): AiJob
    {
        return AiJob::create(array_merge([
            'employee_id' => $k->id,
            'source' => 'telegram',
            'status' => AiJob::STATUS_DONE,
            'input' => ['pesan' => 'beli lakban'],
            'output' => ['tugas' => ['task' => ['title' => 'Beli lakban']]],
            'model_used' => 'deepseek-flash',
            'provider_used' => 'deepseek',
            'tokens_in' => 1000,
            'tokens_cache_hit' => 800,
            'cost_usd' => 0.0001,
            'durasi_ms' => 2000,
        ], $ubah));
    }

    public function test_kartu_karyawan_memuat_alat_rantai_dan_biaya_hari_ini(): void
    {
        $k = $this->karyawan();
        $this->job($k);
        $this->job($k, ['cost_usd' => 0.0002, 'status' => AiJob::STATUS_FAILED, 'error' => 'uji']);

        $r = $this->getJson('/api/kantor-ai/karyawan')->assertOk();

        $kartu = collect($r->json('karyawan'))->firstWhere('code', $k->code);

        $this->assertNotNull($kartu);
        $this->assertSame(2, $kartu['job_hari_ini']);
        $this->assertSame(1, $kartu['job_gagal_hari_ini']);
        $this->assertSame(0.0003, $kartu['biaya_hari_ini']);
        $this->assertSame(5, $kartu['limit_harian']);
        $this->assertFalse($kartu['limit_tercapai']);
        $this->assertSame(['deepseek-flash', 'gemini-3.5-flash-lite'], $kartu['rantai']);

        // Alat tampil dengan labelnya, supaya kartu bisa dibaca tanpa membuka kode.
        $this->assertSame(
            [Alat::CREATE_TASK, Alat::KIRIM_WA],
            array_column($kartu['alat'], 'kode'),
        );
        $this->assertSame('Buat tugas', $kartu['alat'][0]['label']);

        // 800 dari 1000 token masukan, dua job: 1600/2000 = 80%.
        $this->assertSame(80, $kartu['cache_persen']);
    }

    public function test_alat_yang_tidak_dikenal_tidak_tampil_sebagai_izin(): void
    {
        $k = $this->karyawan(['tools' => [Alat::CREATE_TASK, 'bikin_kopi']]);

        $r = $this->getJson('/api/kantor-ai/karyawan')->assertOk();
        $kartu = collect($r->json('karyawan'))->firstWhere('code', $k->code);

        $this->assertSame([Alat::CREATE_TASK], array_column($kartu['alat'], 'kode'));
    }

    public function test_hari_ini_sama_dengan_pengaman_limit_harian(): void
    {
        $k = $this->karyawan(['daily_job_limit' => 2]);

        // Job kemarin TIDAK boleh ikut dihitung: kalau ikut, kartu akan
        // menunjukkan limit tercapai padahal job masih boleh jalan -- atau
        // sebaliknya, dan Bayu tidak akan tahu mana yang benar.
        $kemarin = $this->job($k);
        $kemarin->forceFill(['created_at' => now('Asia/Jakarta')->subDay()])->save();

        $this->job($k);
        $this->job($k);

        $r = $this->getJson('/api/kantor-ai/karyawan')->assertOk();
        $kartu = collect($r->json('karyawan'))->firstWhere('code', $k->code);

        $this->assertSame(2, $kartu['job_hari_ini']);
        $this->assertSame($k->fresh()->jobsToday(), $kartu['job_hari_ini']);
        $this->assertTrue($kartu['limit_tercapai']);
    }

    public function test_ringkasan_membawa_anggaran_dan_jumlah_yang_menunggu(): void
    {
        config(['kantor_ai.budget.harian_usd' => 0.1]);

        $k = $this->karyawan();
        $this->job($k, ['cost_usd' => 0.05]);
        $this->job($k, ['status' => AiJob::STATUS_WAITING_APPROVAL, 'cost_usd' => 0.03]);

        Approval::create([
            'job_id' => AiJob::where('employee_id', $k->id)->latest('id')->first()->id,
            'summary' => 'Kirim WhatsApp ke uji',
            'payload' => ['aksi' => 'wa'],
            'status' => Approval::STATUS_PENDING,
            'expires_at' => now()->addHours(72),
        ]);

        $ringkasan = $this->getJson('/api/kantor-ai/karyawan')->assertOk()->json('ringkasan');

        $this->assertSame(0.1, $ringkasan['anggaran_harian']);

        // Ringkasan menjumlah SELURUH job hari ini, bukan hanya karyawan uji,
        // dan uji ini jalan di database yang sama dengan yang dipakai Bayu
        // (D-056: belum ada database uji terpisah). Jadi yang diperiksa
        // batasnya, bukan angka pastinya: 0,08 dari 0,1 sudah >= 80%, dan
        // angka itulah yang membuat layar berguna sebelum anggaran habis.
        $this->assertGreaterThanOrEqual(80, $ringkasan['anggaran_persen']);
        $this->assertGreaterThanOrEqual(0.08, $ringkasan['biaya_hari_ini']);
        $this->assertGreaterThanOrEqual(1, $ringkasan['approval_pending']);
        $this->assertGreaterThanOrEqual(1, $ringkasan['job_terbuka']);
    }

    public function test_antrian_job_meringkas_hasil_dan_menandai_yang_belum_selesai(): void
    {
        $k = $this->karyawan();

        $this->job($k, [
            'status' => AiJob::STATUS_WAITING_APPROVAL,
            'output' => ['wa' => ['kontak' => 'mas rizal', 'approval_id' => 1]],
        ]);

        $jobs = $this->getJson('/api/kantor-ai/jobs')->assertOk()->json('jobs');
        $baris = collect($jobs)->firstWhere('karyawan.code', $k->code);

        $this->assertSame('WA ke mas rizal', $baris['ringkas']);
        $this->assertTrue($baris['terbuka']);
        $this->assertSame('beli lakban', $baris['pesan']);
    }

    public function test_antrian_bisa_disaring_hanya_yang_terbuka(): void
    {
        $k = $this->karyawan();
        $this->job($k); // done
        $this->job($k, ['status' => AiJob::STATUS_QUEUED]);

        $jobs = $this->getJson('/api/kantor-ai/jobs?status=terbuka')->assertOk()->json('jobs');
        $punyaKaryawanIni = collect($jobs)->where('karyawan.code', $k->code);

        $this->assertCount(1, $punyaKaryawanIni);
        $this->assertSame(AiJob::STATUS_QUEUED, $punyaKaryawanIni->first()['status']);
    }

    public function test_job_fase_1_yang_bentuk_outputnya_lain_tetap_terbaca(): void
    {
        $k = $this->karyawan();
        $this->job($k, ['output' => ['llm' => ['hasil' => ['type' => 'reminder']]]]);

        $jobs = $this->getJson('/api/kantor-ai/jobs')->assertOk()->json('jobs');
        $baris = collect($jobs)->firstWhere('karyawan.code', $k->code);

        $this->assertSame('Reminder', $baris['ringkas']);
    }
}
