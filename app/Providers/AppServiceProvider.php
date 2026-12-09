<?php

namespace App\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Perintah yang MENGHAPUS skema atau data. Dilarang dijalankan terhadap
     * database yang bukan database uji.
     */
    private const PERINTAH_DESTRUKTIF = [
        'migrate:fresh',
        'migrate:refresh',
        'migrate:reset',
        'migrate:rollback',
        'db:wipe',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Migrasi Kantor AI tinggal di subfolder sendiri supaya jelas mana yang
        // ditambahkan Kantor AI dan mana milik aplikasi lama. Laravel tidak
        // memindai subfolder, jadi path-nya didaftarkan di sini -- dengan ini
        // `php artisan migrate` biasa sudah mencakup keduanya, dan `--path`
        // tidak lagi wajib (D-054, menggantikan cara kerja D-031).
        $this->loadMigrationsFrom(database_path('migrations/kantor_ai'));

        $this->jagaPerintahDestruktif();
    }

    /**
     * Pagar untuk `migrate:fresh` dan kerabatnya.
     *
     * KENAPA PERLU: sampai 2026-12-07, `php artisan migrate` biasa selalu gagal
     * di create_users_table, jadi tidak ada orang yang terbiasa mengetik
     * perintah migrasi di sini. Setelah 13 migrasi lama dibereskan, perintah
     * migrasi jadi wajar diketik -- dan `migrate:fresh` hanya beda tiga huruf.
     *
     * KENAPA BERBAHAYA DI SINI, LEBIH DARI BIASANYA: dari 44 tabel di
     * `baytasks`, hanya 17 yang punya berkas migrasi. 34 sisanya -- termasuk
     * `finance_transactions` (1.126 baris), `memories` (311), `boards`,
     * `projects`, `subtasks`, `telegram_settings`, dan lima view `vw_*` --
     * dibuat di luar migrasi. Jadi `migrate:fresh` di sini tidak "membangun
     * ulang database": ia MENGHAPUS 34 tabel itu dan tidak bisa
     * mengembalikannya. Laravel 11 punya `prohibitDestructiveCommands()` untuk
     * ini; repo ini Laravel 10, jadi pagarnya ditulis sendiri.
     *
     * Database uji (namanya berakhiran `_test`, atau sqlite) dibiarkan bebas,
     * supaya `RefreshDatabase` tetap bisa dipakai di sana nanti.
     *
     * Jalan keluar kalau suatu saat memang diniatkan: isi
     * IZINKAN_MIGRASI_DESTRUKTIF=1 di .env, jalankan, lalu kosongkan lagi.
     */
    private function jagaPerintahDestruktif(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        Event::listen(function (CommandStarting $event) {
            if (! in_array((string) $event->command, self::PERINTAH_DESTRUKTIF, true)) {
                return;
            }

            if ((string) env('IZINKAN_MIGRASI_DESTRUKTIF') === '1') {
                return;
            }

            $nama = (string) DB::connection()->getDatabaseName();
            $driver = (string) DB::connection()->getDriverName();

            $databaseUji = $driver === 'sqlite'
                || $nama === ':memory:'
                || str_ends_with($nama, '_test');

            if ($databaseUji) {
                return;
            }

            throw new RuntimeException(
                "DITOLAK: `{$event->command}` terhadap database '{$nama}'.\n"
                ."\n"
                ."Dari 44 tabel di database ini, hanya 17 yang punya berkas migrasi.\n"
                ."34 tabel lain -- termasuk finance_transactions, memories, boards,\n"
                ."projects, subtasks, telegram_settings, dan lima view vw_* -- dibuat\n"
                ."di luar migrasi. Perintah ini akan menghapusnya TANPA bisa\n"
                ."membangunnya kembali.\n"
                ."\n"
                ."Yang mungkin kamu maksud:\n"
                ."  php artisan migrate            (menjalankan migrasi yang belum jalan)\n"
                ."  php artisan migrate:status     (melihat daftarnya)\n"
                ."\n"
                ."Kalau benar-benar diniatkan: backup dulu dengan scripts\\backup.ps1,\n"
                ."lalu isi IZINKAN_MIGRASI_DESTRUKTIF=1 di .env."
            );
        });
    }
}
