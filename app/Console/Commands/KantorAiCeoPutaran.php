<?php

namespace App\Console\Commands;

use App\Services\KantorAi\Ceo;
use Illuminate\Console\Command;

/**
 * Satu putaran CEO untuk setiap tujuan yang sudah waktunya (FASE 3).
 *
 * Dijalankan scheduler tiap 15 menit. Bukan tiap 5 menit seperti dispatcher
 * job: satu putaran CEO memakai `deepseek-v4-pro` dengan thinking nyala, dan
 * yang menahan jadwalnya sudah `ai_goals.scheduled_at` (30 menit antar
 * putaran). Memeriksa lebih sering tidak membuat apa pun lebih cepat.
 */
class KantorAiCeoPutaran extends Command
{
    protected $signature = 'kantor-ai:ceo-putaran {--batas=3 : Berapa tujuan maksimal per putaran}';

    protected $description = 'Jalankan satu putaran CEO untuk tujuan yang sudah waktunya';

    public function handle(Ceo $ceo): int
    {
        $ids = $ceo->siapJalan((int) $this->option('batas'));

        if ($ids === []) {
            $this->line('tidak ada tujuan yang siap jalan');

            return self::SUCCESS;
        }

        foreach ($ids as $id) {
            $r = $ceo->putaran($id);

            $this->line(sprintf(
                'tujuan #%d  ok=%s  aksi=%s  %s',
                $id,
                $r['ok'] ? 'ya' : 'tidak',
                $r['aksi'] !== '' ? $r['aksi'] : '-',
                $r['alasan'],
            ));
        }

        return self::SUCCESS;
    }
}
