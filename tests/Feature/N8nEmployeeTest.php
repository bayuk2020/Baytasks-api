<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * GET /api/n8n/employees dan /api/n8n/employees/{code} (D-004).
 *
 * Yang dijaga di sini: workflow n8n membaca `model_primary`, `model_fallback`,
 * dan `limit_tercapai` dari sini -- tidak di-hardcode di node. Kalau bentuk
 * response berubah, workflow-nya rusak diam-diam.
 */
class N8nEmployeeTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-employee-71bc';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.n8n.key' => self::KEY]);
    }

    private function ambil(string $path)
    {
        return $this->withHeader('X-N8N-Key', self::KEY)->getJson($path);
    }

    private function sekretaris(): AiEmployee
    {
        $e = AiEmployee::where('code', 'sekretaris')->first();

        if (! $e) {
            $this->markTestSkipped('Karyawan `sekretaris` belum ada. Jalankan: php artisan db:seed --class=AiEmployeeSeeder');
        }

        return $e;
    }

    public function test_daftar_karyawan_memuat_sekretaris(): void
    {
        $this->sekretaris();

        $r = $this->ambil('/api/n8n/employees');

        $r->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure([
                'employees' => [['code', 'name', 'role', 'is_active', 'jobs_today', 'daily_job_limit']],
            ]);

        $kode = collect($r->json('employees'))->pluck('code')->all();
        $this->assertContains('sekretaris', $kode);
    }

    /**
     * Daftar ringkas TIDAK boleh membawa `system_prompt`. Prompt bisa panjang
     * dan ikut tersimpan di log eksekusi n8n untuk setiap karyawan sekaligus.
     */
    public function test_daftar_karyawan_tidak_membawa_system_prompt(): void
    {
        $this->sekretaris();

        $r = $this->ambil('/api/n8n/employees');

        foreach ($r->json('employees') as $e) {
            $this->assertArrayNotHasKey('system_prompt', $e);
        }
    }

    public function test_profil_sekretaris_membawa_field_yang_dipakai_workflow(): void
    {
        $this->sekretaris();

        $r = $this->ambil('/api/n8n/employees/sekretaris');

        $r->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonStructure([
                'employee' => [
                    'id', 'code', 'name', 'role', 'system_prompt',
                    'model_primary', 'model_fallback', 'tools',
                    'requires_approval', 'is_active',
                    'daily_job_limit', 'jobs_today', 'limit_tercapai',
                ],
            ]);

        $e = $r->json('employee');

        $this->assertSame('sekretaris', $e['code']);
        $this->assertNotEmpty($e['system_prompt'], 'system_prompt kosong -- Gemini akan dipanggil tanpa instruksi');
        $this->assertNotEmpty($e['model_primary']);
        $this->assertNotEmpty($e['model_fallback']);
        $this->assertIsArray($e['tools']);
    }

    public function test_karyawan_tidak_ada_balas_404(): void
    {
        $r = $this->ambil('/api/n8n/employees/tukang-kebun');

        $r->assertStatus(404)->assertJson(['success' => false]);
    }

    /**
     * Karyawan nonaktif harus 200 dengan `is_active: false`, BUKAN 404 -- supaya
     * n8n bisa membedakan "tidak ada" dari "sengaja dimatikan" dan berhenti
     * dengan pesan yang benar.
     */
    public function test_karyawan_nonaktif_balas_200_dengan_is_active_false(): void
    {
        $nonaktif = AiEmployee::where('is_active', false)->first();

        if (! $nonaktif) {
            $this->markTestSkipped('Tidak ada karyawan nonaktif. Jalankan: php artisan db:seed --class=AiEmployeeSeeder');
        }

        $r = $this->ambil('/api/n8n/employees/'.$nonaktif->code);

        $r->assertStatus(200)->assertJson([
            'success' => true,
            'employee' => ['is_active' => false],
        ]);
    }

    /**
     * `limit_tercapai` dihitung server, bukan di node IF n8n. Diuji dengan
     * menurunkan `daily_job_limit` ke jumlah job hari ini, supaya tidak perlu
     * membuat ratusan baris.
     */
    public function test_limit_tercapai_ikut_jumlah_job_hari_ini(): void
    {
        $e = $this->sekretaris();
        $asli = $e->daily_job_limit;

        AiJob::create([
            'employee_id' => $e->id,
            'source' => 'telegram',
            'status' => AiJob::STATUS_QUEUED,
            'input' => ['uji' => 'limit'],
            'dedupe_key' => 'tg-uji-limit-'.uniqid(),
        ]);

        $jumlah = $e->jobsToday();
        $this->assertGreaterThanOrEqual(1, $jumlah);

        // Batas di atas jumlah -> belum tercapai.
        $e->update(['daily_job_limit' => $jumlah + 1]);
        $r = $this->ambil('/api/n8n/employees/sekretaris');
        $r->assertStatus(200)->assertJson(['employee' => ['limit_tercapai' => false]]);
        $this->assertSame($jumlah, $r->json('employee.jobs_today'));

        // Batas sama dengan jumlah -> tercapai.
        $e->update(['daily_job_limit' => $jumlah]);
        $r = $this->ambil('/api/n8n/employees/sekretaris');
        $r->assertStatus(200)->assertJson(['employee' => ['limit_tercapai' => true]]);

        $e->update(['daily_job_limit' => $asli]);
    }
}
