<?php

namespace App\Console\Commands;

use App\Services\KantorAi\LaporanHarian;
use Illuminate\Console\Command;

/**
 * Laporan harian CEO, 07.00 WIB (FASE 3).
 *
 * `--kering` menyusun laporannya dan mencetaknya tanpa mengirim ke Telegram,
 * supaya isinya bisa diperiksa tanpa membunyikan ponsel Bayu.
 */
class KantorAiLaporanHarian extends Command
{
    protected $signature = 'kantor-ai:laporan-harian
        {--tanggal= : Tanggal laporan (Y-m-d, WIB). Default hari ini}
        {--kering : Cetak saja, jangan kirim ke Telegram}';

    protected $description = 'Susun dan kirim laporan harian Kantor AI (selesai, macet, approval, biaya)';

    public function handle(LaporanHarian $laporan): int
    {
        $tanggal = $this->option('tanggal') ?: null;

        if ($this->option('kering')) {
            $l = $laporan->susun($tanggal);
            $this->line($l['teks']);
            $this->newLine();
            $this->line('angka: '.json_encode($l['angka']));

            return self::SUCCESS;
        }

        $r = $laporan->kirim($tanggal);

        $this->line($r['terkirim'] ? 'terkirim' : 'TIDAK terkirim: '.$r['alasan']);
        $this->line('angka: '.json_encode($r['angka']));

        // Tetap SUCCESS kalau tokennya belum ada: itu keadaan yang sudah
        // diketahui (C1), bukan kegagalan yang perlu membuat scheduler
        // berteriak tiap pagi.
        return self::SUCCESS;
    }
}
