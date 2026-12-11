<?php

namespace App\Console\Commands;

use App\Services\KantorAi\JagaN8n;
use Illuminate\Console\Command;

/**
 * Periksa gerbang dan workflow job n8n, aktifkan ulang kalau mati (D-072).
 *
 * Dijalankan scheduler Laravel tiap 5 menit, dan bisa dijalankan tangan
 * kapan saja untuk melihat keadaan sekarang tanpa menunggu.
 *
 * Aturan keras #10 melarang cron REMINDER di n8n; penjaga ini justru
 * kebalikannya — ia ada di Laravel, dan yang dijaganya n8n.
 */
class KantorAiJagaN8n extends Command
{
    protected $signature = 'kantor-ai:jaga-n8n';

    protected $description = 'Pastikan workflow gerbang dan job n8n aktif; aktifkan ulang kalau mati';

    public function handle(JagaN8n $jaga): int
    {
        $r = $jaga->putaran();

        if (! $r['aktif']) {
            $this->warn('Penjaga dimatikan (KANTOR_AI_JAGA_N8N=false).');

            return self::SUCCESS;
        }

        foreach ($r['hasil'] as $h) {
            $baris = '  '.str_pad((string) $h['nama'], 20)
                .str_pad((string) $h['keadaan'], 16)
                .'http '.$h['http'];

            if (isset($h['sesudah'])) {
                $baris .= ' -> sesudah diaktifkan: '.$h['sesudah'];
            }

            $h['keadaan'] === 'hidup' ? $this->info($baris) : $this->error($baris);

            if (($h['catatan'] ?? '') !== '') {
                $this->line('      '.$h['catatan']);
            }
        }

        if ($r['mati']) {
            $this->error('n8n tidak bisa dihubungi.');

            return self::FAILURE;
        }

        $this->line('');
        $this->line('Perbaikan: '.$r['perbaikan']);

        return self::SUCCESS;
    }
}
