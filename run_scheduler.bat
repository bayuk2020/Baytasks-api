@echo off
REM ============================================================================
REM Scheduler Laravel -- menjalankan `php artisan schedule:run` setiap ~60 detik.
REM
REM Pola kunci + denyut terpisah sama persis dengan run_worker.bat; alasan
REM lengkapnya ditulis di sana. Singkatnya: tanpa kunci ini, satu php yang
REM menggantung membuat log terkunci, watchdog mengira prosesnya hilang, lalu
REM menjalankan salinan baru tiap 5 menit sampai menumpuk puluhan.
REM ============================================================================

cd /d C:\laragon\www\Baytasks-api

set "PHP_BIN=C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"

REM KUNCI CMD DIHAPUS. Alasannya sama dengan run_worker.bat: handle ke
REM scheduler.lock tidak pernah kedaluwarsa, jadi loop lumpuh dari 25 November
REM memegangnya selamanya dan tiap salinan baru langsung keluar. Pengaman
REM tabrakan sekarang ada di tempat yang benar: tiap jadwal di Kernel memakai
REM ->withoutOverlapping(), yang kuncinya punya umur.
:loop

REM Tanpa redirect ke berkas: terukur 2026-12-13, scheduler_run.log dipegang
REM php yang menggantung sejak 25 Nov, dan di cmd redirect yang gagal membuat
REM perintahnya TIDAK DIJALANKAN SAMA SEKALI. Hasilnya schedule:run tidak
REM pernah jalan sejak 27 November -- 16 hari tanpa satu pun notifikasi --
REM sementara denyut di bawah tetap ditulis tiap menit dan watchdog bilang
REM "OK". Jejak scheduler tetap ada di storage/logs/*.log.
"%PHP_BIN%" artisan schedule:run >nul 2>&1

if errorlevel 1 echo [%date% %time%] schedule:run keluar dengan kode %errorlevel% >> scheduler_gagal.log

REM CATATAN: denyut (scheduler_heartbeat.txt) TIDAK ditulis di sini lagi.
REM Yang menulisnya sekarang jadwal `denyut-scheduler` di app/Console/Kernel.php,
REM jadi berkas itu hanya bisa segar kalau schedule:run benar-benar dieksekusi.

ping -n 61 127.0.0.1 >nul

goto loop
