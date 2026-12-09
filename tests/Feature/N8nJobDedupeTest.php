<?php

namespace Tests\Feature;

use App\Models\AiEmployee;
use App\Models\AiJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Perilaku anti-dobel POST /api/n8n/jobs (D-046).
 *
 * `DatabaseTransactions`, bukan `RefreshDatabase`: phpunit.xml di repo ini
 * menjalankan uji terhadap MySQL `baytasks` yang SEBENARNYA (baris sqlite
 * in-memory-nya dikomentari), jadi `RefreshDatabase` akan menghapus data asli
 * Bayu. Pola ini mengikuti FinanceContactCrudTest yang sudah ada: setiap uji
 * dibungkus transaksi dan di-rollback.
 */
class N8nJobDedupeTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-dedupe';

    protected function setUp(): void
    {
        parent::setUp();

        // Middleware membaca config, bukan env() -- jadi bisa diset di sini
        // tanpa menyentuh .env.
        config(['services.n8n.key' => self::KEY]);
    }

    private function kirim(array $isi)
    {
        return $this->withHeader('X-N8N-Key', self::KEY)
            ->postJson('/api/n8n/jobs', $isi);
    }

    private function sekretaris(): AiEmployee
    {
        $employee = AiEmployee::where('code', 'sekretaris')->first();

        if (! $employee) {
            $this->markTestSkipped('Karyawan `sekretaris` belum ada. Jalankan: php artisan db:seed --class=AiEmployeeSeeder');
        }

        return $employee;
    }

    public function test_dedupe_key_yang_sama_hanya_membuat_satu_job(): void
    {
        $this->sekretaris();
        $kunci = 'tg-999999-'.uniqid();

        $pertama = $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'dedupe_key' => $kunci,
            'input' => ['rute' => 'biasa'],
        ]);

        $pertama->assertStatus(201)
            ->assertJsonPath('duplikat', false)
            ->assertJsonPath('job.dedupe_key', $kunci);

        $kedua = $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'dedupe_key' => $kunci,
            'input' => ['rute' => 'biasa'],
        ]);

        // 200, bukan 201: tidak ada yang dibuat.
        $kedua->assertStatus(200)
            ->assertJsonPath('duplikat', true)
            ->assertJsonPath('job.id', $pertama->json('job.id'));

        $this->assertSame(1, AiJob::where('dedupe_key', $kunci)->count());
    }

    public function test_dedupe_key_berbeda_membuat_job_terpisah(): void
    {
        $this->sekretaris();
        $awalan = 'tg-999999-'.uniqid().'-';

        $a = $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'dedupe_key' => $awalan.'1',
        ]);
        $b = $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'dedupe_key' => $awalan.'2',
        ]);

        $a->assertStatus(201)->assertJsonPath('duplikat', false);
        $b->assertStatus(201)->assertJsonPath('duplikat', false);
        $this->assertNotSame($a->json('job.id'), $b->json('job.id'));
    }

    public function test_tanpa_dedupe_key_tidak_ada_anti_dobel(): void
    {
        $this->sekretaris();

        $a = $this->kirim(['employee_code' => 'sekretaris', 'source' => 'telegram']);
        $b = $this->kirim(['employee_code' => 'sekretaris', 'source' => 'telegram']);

        $a->assertStatus(201);
        $b->assertStatus(201);
        $this->assertNotSame($a->json('job.id'), $b->json('job.id'));
    }

    /**
     * Perubahan perilaku dari D-046: `n8n_execution_id` TIDAK lagi jadi kunci
     * anti-dobel. Kalau suatu saat seseorang mengembalikannya, uji ini yang
     * memberi tahu.
     */
    public function test_n8n_execution_id_bukan_lagi_kunci_anti_dobel(): void
    {
        $this->sekretaris();
        $exec = 'exec-'.uniqid();

        $a = $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'n8n_execution_id' => $exec,
        ]);
        $b = $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'n8n_execution_id' => $exec,
        ]);

        $a->assertStatus(201)->assertJsonPath('job.n8n_execution_id', $exec);
        $b->assertStatus(201)->assertJsonPath('duplikat', false);
        $this->assertNotSame($a->json('job.id'), $b->json('job.id'));
    }

    /**
     * Lapis kedua: unique index di MySQL. Ini yang menjamin saat dua webhook
     * kembar datang pada detik yang sama dan `firstOrCreate` kalah lomba.
     */
    public function test_unique_index_menolak_dedupe_key_kembar_di_level_database(): void
    {
        $employee = $this->sekretaris();
        $kunci = 'tg-999999-'.uniqid();

        AiJob::create([
            'employee_id' => $employee->id,
            'source' => 'telegram',
            'status' => AiJob::STATUS_QUEUED,
            'dedupe_key' => $kunci,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        AiJob::create([
            'employee_id' => $employee->id,
            'source' => 'telegram',
            'status' => AiJob::STATUS_QUEUED,
            'dedupe_key' => $kunci,
        ]);
    }

    public function test_dedupe_key_terlalu_panjang_ditolak(): void
    {
        $this->sekretaris();

        $this->kirim([
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'dedupe_key' => str_repeat('x', 121),
        ])->assertStatus(422)->assertJsonValidationErrors('dedupe_key');
    }

    public function test_tanpa_header_kunci_ditolak(): void
    {
        $this->postJson('/api/n8n/jobs', [
            'employee_code' => 'sekretaris',
            'source' => 'telegram',
            'dedupe_key' => 'tg-999999-tanpa-header',
        ])->assertStatus(401);

        $this->assertSame(0, AiJob::where('dedupe_key', 'tg-999999-tanpa-header')->count());
    }
}
