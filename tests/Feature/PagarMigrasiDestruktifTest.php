<?php

namespace Tests\Feature;

use Illuminate\Console\Events\CommandStarting;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Pagar di AppServiceProvider yang menolak `migrate:fresh` dan kerabatnya
 * terhadap database yang bukan database uji (D-054).
 *
 * Diuji dengan MENGIRIM EVENT-nya langsung, bukan dengan menjalankan
 * perintahnya. Kalau pagarnya rusak, uji yang menjalankan `migrate:fresh`
 * sungguhan akan menghapus 34 tabel yang tidak punya migrasi -- yaitu justru
 * bencana yang hendak dicegah pagar ini.
 */
class PagarMigrasiDestruktifTest extends TestCase
{
    private function picu(string $perintah): void
    {
        event(new CommandStarting($perintah, new ArrayInput([]), new NullOutput()));
    }

    /** @dataProvider perintahDestruktif */
    public function test_perintah_destruktif_ditolak(string $perintah): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/DITOLAK/');

        $this->picu($perintah);
    }

    public static function perintahDestruktif(): array
    {
        return [
            ['migrate:fresh'],
            ['migrate:refresh'],
            ['migrate:reset'],
            ['migrate:rollback'],
            ['db:wipe'],
        ];
    }

    /** @dataProvider perintahAman */
    public function test_perintah_aman_dibiarkan(string $perintah): void
    {
        $this->picu($perintah);

        // Sampai di sini berarti tidak ada exception. Itu yang diuji.
        $this->assertTrue(true);
    }

    public static function perintahAman(): array
    {
        return [
            ['migrate'],
            ['migrate:status'],
            ['db:seed'],
            ['test'],
            ['route:list'],
        ];
    }

    public function test_pesan_penolakan_menyebut_nama_database_dan_jalan_keluarnya(): void
    {
        try {
            $this->picu('migrate:fresh');
            $this->fail('seharusnya ditolak');
        } catch (RuntimeException $e) {
            $pesan = $e->getMessage();

            $this->assertStringContainsString('baytasks', $pesan);
            $this->assertStringContainsString('migrate:fresh', $pesan);
            // Harus memberi tahu apa yang mungkin dimaksud, bukan cuma menolak.
            $this->assertStringContainsString('php artisan migrate', $pesan);
            $this->assertStringContainsString('IZINKAN_MIGRASI_DESTRUKTIF', $pesan);
        }
    }

    public function test_database_uji_tidak_dipagari(): void
    {
        // Database yang namanya berakhiran _test dibiarkan bebas, supaya
        // RefreshDatabase tetap bisa dipakai di sana nanti.
        config(['database.connections.mysql.database' => 'baytasks_test']);
        app('db')->purge('mysql');

        try {
            $this->picu('migrate:fresh');
            $this->assertTrue(true);
        } finally {
            config(['database.connections.mysql.database' => env('DB_DATABASE', 'baytasks')]);
            app('db')->purge('mysql');
        }
    }
}
