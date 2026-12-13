@echo off
REM ============================================================================
REM Worker reminder BayTasks -- menjalankan `php artisan baytasks:reminders`
REM setiap ~30 detik.
REM
REM KENAPA ADA KUNCI SATU-INSTANCE DI SINI
REM Pada 17-18 Nov 2026 proses ini menumpuk sampai 44 salinan sekaligus
REM (scheduler 31 salinan). Rantai kejadiannya:
REM   1. MySQL sempat menolak koneksi, `php artisan baytasks:reminders`
REM      menggantung, dan cmd menahan handle ke worker_log.txt selamanya.
REM   2. Karena worker_log.txt terkunci, salinan berikutnya tidak bisa menulis
REM      apa pun -- termasuk tanda "saya hidup".
REM   3. start_stack.ps1 menilai workernya mati (log tidak berubah) lalu
REM      menjalankan salinan baru SETIAP 5 MENIT. Salinan baru itu juga
REM      langsung macet di berkas yang sama. Begitu seterusnya.
REM
REM Dua hal diperbaiki di bawah:
REM   - KUNCI: cmd membuka target redirect tanpa izin tulis bersama, jadi
REM     instance kedua gagal membuka worker.lock dan langsung keluar. Berapa
REM     kali pun dipanggil, yang hidup tetap satu.
REM   - DENYUT TERPISAH: tanda hidup ditulis ke worker_heartbeat.txt dengan
REM     handle berumur pendek (`>` bukan `>>`), bukan ke log besar yang bisa
REM     ikut terkunci kalau php menggantung.
REM ============================================================================

REM ============================================================================
REM KEJADIAN 24 NOV 2026 -- KUNCI LOG MEMBUNUH WORKER TANPA SUARA
REM
REM Satu php.exe sisa dari 23 Nov 14:27 menggantung sambil memegang handle
REM worker_run.log. Akibatnya baris `php ... >> worker_run.log` GAGAL DIBUKA,
REM dan di cmd, redirect yang gagal membuat perintahnya TIDAK DIJALANKAN SAMA
REM SEKALI. Jadi selama 22 jam: loop tetap berputar, denyut tetap ditulis,
REM watchdog tetap melaporkan "OK", tapi tidak satu pun reminder dikirim.
REM
REM PENGAMAN LAMA YANG TERNYATA TIDAK CUKUP (2026-12-13)
REM   1. "LOG PER HARI" tidak pernah berganti hari. Nama berkasnya dihitung
REM      SEKALI saat loop mulai, lalu dipakai selamanya. Loop yang menyala
REM      25 Nov masih menulis ke worker_run_20261125.log pada 13 Des -- dan
REM      berkas itulah yang handle-nya dipegang php yang menggantung.
REM   2. "DENYUT HANYA KALAU PHP JALAN" juga tidak menahan apa-apa: denyut
REM      tetap segar tiap menit sementara php tidak pernah lahir (diamati
REM      36 detik, nol php.exe baru) dan log terakhir tertanggal 26 Nov.
REM      Watchdog membaca denyut itu dan bilang "OK" selama 16 hari. Semua
REM      reminder, habit, dan rekap harian mati senyap.
REM
REM PERBAIKANNYA: HILANGKAN BERKAS YANG BISA NYANGKUT.
REM   - Keluaran php tidak lagi di-redirect ke berkas pada jalur normal.
REM     Tidak ada handle untuk dipegang, jadi tidak ada lagi keadaan "php
REM     tidak dijalankan karena lognya terkunci". Jejaknya tetap lengkap:
REM     `baytasks:reminders` menulis sendiri ke storage/logs/laravel-*.log.
REM   - Denyut ditulis PHP dari dalam command, bukan oleh cmd. Berkas yang
REM     ditulis php tidak bisa berbohong soal php yang tidak jalan.
REM   - Kalau php mengembalikan kode bukan 0, BARU satu baris dicatat ke log
REM     harian. Gagal mencatat di situ pun tidak lagi menghalangi php.
REM   - KUNCI SATU-INSTANCE PINDAH KE PHP. Kunci cmd lewat handle ke
REM     worker.lock tidak pernah kedaluwarsa: loop lumpuh dari 25 November
REM     memegangnya, dan setiap salinan baru yang dijalankan watchdog langsung
REM     keluar dengan "Instance worker lain masih jalan" (tercatat 13.51,
REM     13.55, 13.56 pada 13 Des). Kuncinya sendiri yang menghalangi
REM     perbaikan. Sekarang `baytasks:reminders` memakai Cache::lock 110
REM     detik: pemegang yang mati melepaskannya sendiri.
REM ============================================================================

cd /d C:\laragon\www\Baytasks-api

set "PHP_BIN=C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"

:loop

REM Tanpa redirect: tidak ada berkas yang bisa menyandera php.
"%PHP_BIN%" artisan baytasks:reminders >nul 2>&1

REM Hanya kegagalan yang dicatat, dan catatannya tidak menghalangi apa pun:
REM php sudah terlanjur jalan sebelum baris ini.
if errorlevel 1 echo [%date% %time%] baytasks:reminders keluar dengan kode %errorlevel% >> worker_gagal.log

REM CATATAN: denyut (worker_heartbeat.txt) TIDAK ditulis di sini lagi.
REM Yang menulisnya sekarang `SendTaskReminders::handle()` sendiri, supaya
REM denyut berarti "php benar-benar jalan" dan bukan "loop cmd masih hidup".

REM `timeout` butuh console dan gagal saat dijalankan Task Scheduler
REM (loop jadi berputar tanpa jeda). `ping` bekerja di kedua kondisi.
ping -n 31 127.0.0.1 >nul

goto loop
