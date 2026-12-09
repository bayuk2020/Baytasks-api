<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Penjaga header `X-N8N-Key` di seluruh route /api/n8n/* (D-025, aturan keras #6).
 *
 * Ini uji yang paling penting dari semuanya: kalau penjaganya bocor, sembilan
 * endpoint tulis terbuka untuk siapa pun yang menemukan `api.kabyra.my.id`,
 * karena seluruh route API lain di aplikasi ini memang tanpa autentikasi.
 *
 * `DatabaseTransactions`, bukan `RefreshDatabase` (D-056): phpunit.xml menunjuk
 * ke MySQL `baytasks` yang SEBENARNYA.
 */
class N8nPenjagaKunciTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-penjaga-9f3a';

    /** Kesembilan route yang dijaga, apa adanya dari routes/api.php. */
    private const ROUTE = [
        ['get', '/api/n8n/employees'],
        ['get', '/api/n8n/employees/sekretaris'],
        ['post', '/api/n8n/jobs'],
        ['get', '/api/n8n/jobs/macet'],
        ['patch', '/api/n8n/jobs/1'],
        ['post', '/api/n8n/tasks'],
        ['post', '/api/n8n/reminders'],
        ['post', '/api/n8n/ideas'],
        ['post', '/api/n8n/private'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.n8n.key' => self::KEY]);
    }

    private function panggil(string $metode, string $path, array $header = [])
    {
        return $this->withHeaders($header)->json(strtoupper($metode), $path, []);
    }

    public function test_tanpa_header_semua_route_n8n_ditolak_401(): void
    {
        foreach (self::ROUTE as [$metode, $path]) {
            $r = $this->panggil($metode, $path);

            $this->assertSame(401, $r->status(), "{$metode} {$path} seharusnya 401 tanpa header");
            $r->assertJson(['success' => false]);
        }
    }

    public function test_header_salah_ditolak_401(): void
    {
        foreach (self::ROUTE as [$metode, $path]) {
            $r = $this->panggil($metode, $path, ['X-N8N-Key' => 'kunci-ngawur']);

            $this->assertSame(401, $r->status(), "{$metode} {$path} seharusnya 401 dengan kunci salah");
        }
    }

    /**
     * Kunci yang benar panjangnya sama tapi beda satu karakter terakhir.
     * Panjang yang sama penting: `hash_equals` memang menolak panjang berbeda
     * lebih awal, jadi uji dengan panjang berbeda tidak membuktikan apa pun
     * tentang perbandingannya.
     */
    public function test_header_beda_satu_karakter_tetap_ditolak(): void
    {
        $hampir = substr(self::KEY, 0, -1).'X';
        $this->assertSame(strlen(self::KEY), strlen($hampir));

        $r = $this->panggil('get', '/api/n8n/employees', ['X-N8N-Key' => $hampir]);

        $r->assertStatus(401);
    }

    public function test_header_kosong_ditolak_401(): void
    {
        $r = $this->panggil('get', '/api/n8n/employees', ['X-N8N-Key' => '']);

        $r->assertStatus(401);
    }

    /**
     * GAGAL TERTUTUP. Kalau `N8N_KEY` belum diisi, dua string kosong TIDAK
     * boleh dianggap cocok -- itu akan membuka endpoint tulis ke publik.
     */
    public function test_kunci_belum_dikonfigurasi_balas_503_bukan_lolos(): void
    {
        config(['services.n8n.key' => '']);

        // Tanpa header,
        $this->panggil('get', '/api/n8n/employees')->assertStatus(503);

        // dan dengan header kosong, yang akan "cocok" kalau dibandingkan `!==`.
        $this->panggil('get', '/api/n8n/employees', ['X-N8N-Key' => ''])->assertStatus(503);

        // Juga di endpoint tulis, bukan cuma yang baca.
        $this->panggil('post', '/api/n8n/private', ['X-N8N-Key' => ''])->assertStatus(503);
    }

    public function test_header_benar_lolos_penjaga(): void
    {
        $r = $this->panggil('get', '/api/n8n/employees', ['X-N8N-Key' => self::KEY]);

        $r->assertStatus(200)->assertJson(['success' => true]);
    }

    /**
     * Penjaga ini hanya boleh menempel di grup `n8n`. Kalau sampai ikut ke grup
     * `api`, frontend BayTasks dan bot Telegram produksi mati seketika.
     */
    public function test_route_lama_tetap_terbuka_tanpa_header_apa_pun(): void
    {
        $lama = [
            '/api/test',
            '/api/tasks',
            '/api/boards',
            '/api/habits',
            '/api/app-settings',
            '/api/finance/accounts',
        ];

        foreach ($lama as $path) {
            $r = $this->getJson($path);

            $this->assertNotSame(401, $r->status(), "{$path} tidak boleh jadi 401 -- penjaga n8n bocor ke grup api");
            $this->assertNotSame(503, $r->status(), "{$path} tidak boleh jadi 503 -- penjaga n8n bocor ke grup api");
            $this->assertSame(200, $r->status(), "{$path} seharusnya tetap 200 tanpa header");
        }
    }
}
