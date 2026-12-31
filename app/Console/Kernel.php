<?php

namespace App\Console;

use App\Models\AppSetting;
use App\Services\RecurringTaskService;
use App\Services\DailyBriefing;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */

    protected function schedule(Schedule $schedule): void
    {
        // Jam kirim dibaca dari halaman Setting, tidak lagi beku di sini.
        //
        // Method ini dieksekusi ulang SETIAP `schedule:run` (sekali per menit),
        // jadi mengubah jam di web langsung berlaku pada menit berikutnya --
        // tidak perlu merestart apa pun.
        //
        // Pembacaannya WAJIB tidak boleh melempar exception: kalau gagal di
        // sini, seluruh scheduler berhenti dan semua notifikasi mati senyap.
        // AppSetting::ambil() sudah menelan error database dan memulangkan
        // nilai bawaan; try/catch ini lapis kedua kalau ada yang tak terduga.
        $jam = function (string $kunci, string $bawaan): string {
            try {
                return AppSetting::rapikanJam((string) AppSetting::ambil($kunci)) ?? $bawaan;
            } catch (\Throwable $e) {
                return $bawaan;
            }
        };

        /**
         * DENYUT SCHEDULER — ditulis PHP, bukan cmd, dan DIDAFTARKAN PALING AWAL.
         *
         * Kenapa ada: terukur 2026-12-13, `scheduler_heartbeat.txt` berumur
         * satu menit sementara `scheduler_run.log` terakhir ditulis 27
         * November. `run_scheduler.bat` menulis denyut TANPA SYARAT sesudah
         * barisnya memanggil php, jadi ketika redirect ke log gagal (handle-nya
         * dipegang php yang menggantung sejak 25 November) php TIDAK PERNAH
         * jalan sementara denyutnya tetap segar. Watchdog membaca denyut itu
         * dan melaporkan "OK" selama 16 hari, sementara reminder, habit,
         * Morning Quest Log, Nightly Summary, dan Daily Briefing mati semua.
         * Denyut yang ditulis dari DALAM php tidak bisa berbohong.
         */
        $schedule
            ->call(function () {
                @file_put_contents(
                    base_path('scheduler_heartbeat.txt'),
                    now()->format('Y-m-d H:i:s')."\n",
                );
            })
            ->name('denyut-scheduler')
            ->everyMinute();

        /**
         * Menjalankan command untuk mengirim reminder tugas dan pulse check.
         * Command ini akan dieksekusi setiap menit oleh scheduler.
         * Logika di dalam command (SendTaskReminders.php) akan menentukan
         * apakah pulse check (tiap 15 menit) atau reminder tugas perlu dikirim.
         */
        // DIHAPUS DARI SCHEDULER DENGAN SENGAJA — jangan dipasang ulang di sini.
        //
        // `run_worker.bat` sudah menjalankan `php artisan baytasks:reminders` dalam
        // loop sendiri setiap ~60 detik, dan itu jalur yang benar-benar bekerja
        // (lihat worker_log.txt + reminders.log). Entri scheduler ini adalah SALINAN
        // KEDUA dari command yang sama, dan ia merugikan:
        //
        //   `->command()` menjalankan command sebagai PROSES ANAK. Di mesin ini
        //   CreateProcess gagal secara sporadis (~11 dari 60 percobaan per jam),
        //   dan setiap kegagalan menulis stacktrace ~4,5 KB "Unable to launch a new
        //   process" ke laravel.log. Itulah yang menggelembungkan laravel.log sampai
        //   500 MB — sekitar 6,5 MB per hari dari error yang tidak berguna.
        //
        // Reminder-nya sendiri tidak hilang: run_worker.bat tetap pemiliknya.
        // Kalau nanti ingin reminder dikembalikan ke scheduler, hentikan dulu
        // run_worker.bat supaya tidak dobel.

        // CATATAN: `baytasks:habit-reminders` SENGAJA tidak lagi dijadwalkan di sini.
        // Logikanya sudah digabung ke dalam `baytasks:reminders` (SendTaskReminders.php,
        // "PENGKONDISIAN C"). Command HabitReminders.php sebelumnya TIDAK punya
        // cache-lock sama sekali, jadi menjadwalkan keduanya bersamaan setiap menit
        // berisiko mengirim reminder habit yang sama berkali-kali dalam window
        // toleransi 60 detik. File & signature-nya masih ada untuk dipanggil manual
        // (`php artisan baytasks:habit-reminders`) kalau perlu debug terpisah.
        /**
         * Menjalankan service untuk membuat ulang tugas-tugas yang berulang (recurring).
         * Misalnya, tugas harian atau mingguan.
         */
        $schedule
            ->call(function () {
                try {
                    app(RecurringTaskService::class)->run();
                } catch (\Throwable $e) {
                    // Mencatat error yang lebih detail ke log utama Laravel
                    \Illuminate\Support\Facades\Log::channel('stack')->error(
                        'RecurringTaskService failed: ' . $e->getMessage(),
                        [
                            'file' => $e->getFile(),
                            'line' => $e->getLine(),
                        ]
                    );
                    // Tetap lemparkan exception agar scheduler menandainya sebagai FAIL
                    throw $e;
                }
            })->name('recurring-tasks')
            ->everyMinute()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/recurring.log'));

        /**
         * Menjalankan service untuk mengirim rangkuman harian (daily briefing).
         * Dieksekusi setiap hari pada jam 10:00 pagi.
         */
        $schedule
            ->call(fn() => app(DailyBriefing::class)->run())
            ->name('daily-briefing')
            ->dailyAt($jam('notif.daily_briefing.time', '10:00'))
            ->timezone('Asia/Jakarta')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/daily.log'));

        /**
         * Morning Quest Log (habit + task hari ini) -- setiap hari jam 08:00 WIB.
         *
         * `->call()`, BUKAN `->command()`. Ini dua entri terakhir yang masih
         * memakai proses anak, dan keduanya memang yang paling lama tidak
         * pernah sampai: panel Setting mencatat Morning Quest Log terakhir
         * terkirim 25 November dan Nightly Summary juga 25 November.
         *
         * Terukur 2026-12-13 jam 13.51: `schedule:run` (php 21728) melahirkan
         * cmd 15788 yang melahirkan php 18704, lalu seluruh rantai itu
         * menggantung belasan menit tanpa satu pun query ke MySQL. Pola yang
         * sama persis membunuh reminder pada 17-18 November. Di mesin ini
         * CreateProcess memang gagal sporadis -- jadi jangan melahirkan proses
         * kalau tidak perlu.
         */
        $schedule
            ->call(function () {
                try {
                    app(\Illuminate\Contracts\Console\Kernel::class)->call('baytasks:morning-brief');
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::channel('stack')->error(
                        'baytasks:morning-brief gagal: '.$e->getMessage(),
                    );
                }
            })
            ->name('morning-brief')
            ->dailyAt($jam('notif.morning_brief.time', '08:00'))
            ->timezone('Asia/Jakarta')
            ->withoutOverlapping();

        /**
         * Nightly Summary (rekap habit/task/subtask selesai hari ini) -- setiap
         * hari jam 21:00 WIB. NOTE: signature command-nya `baytasks:nightly-summary`
         * (SendNightlySummary.php) -- bukan `baytasks:nightly-brief`, yang tidak ada.
         */
        $schedule
            ->call(function () {
                try {
                    app(\Illuminate\Contracts\Console\Kernel::class)->call('baytasks:nightly-summary');
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::channel('stack')->error(
                        'baytasks:nightly-summary gagal: '.$e->getMessage(),
                    );
                }
            })
            ->name('nightly-summary')
            ->dailyAt($jam('notif.nightly_summary.time', '21:00'))
            ->timezone('Asia/Jakarta')
            ->withoutOverlapping();

    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(
            __DIR__ .
                '/Commands'
        );

        require base_path(
            'routes/console.php'
        );
    }
}
