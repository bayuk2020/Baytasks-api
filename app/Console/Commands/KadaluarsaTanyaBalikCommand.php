<?php

namespace App\Console\Commands;

use App\Models\AiJob;
use App\Services\KantorAi\KedaluwarsaTanyaBalik;
use Illuminate\Console\Command;

/**
 * Menutup pertanyaan tanya-balik Sekretaris yang tidak pernah dijawab (D-063).
 *
 * Dijadwalkan di Kernel dengan `->call()`, BUKAN `->command()`: di mesin ini
 * CreateProcess gagal sporadis dan setiap kegagalan menulis stacktrace ~4,5 KB
 * ke laravel.log (lihat catatan panjang di Kernel::schedule). Command ini ada
 * untuk dijalankan tangan saat perlu memeriksa:
 *
 *   php artisan kantor-ai:kedaluwarsa-tanya-balik --jam=24 --kering
 */
class KadaluarsaTanyaBalikCommand extends Command
{
    protected $signature = 'kantor-ai:kedaluwarsa-tanya-balik
        {--jam= : Batas umur dalam jam (bawaan '.AiJob::KEDALUWARSA_WAITING_INPUT_JAM.')}
        {--kering : Hanya tampilkan, jangan ubah apa pun}';

    protected $description = 'Tutup job waiting_input yang lewat batas jadi cancelled';

    public function handle(KedaluwarsaTanyaBalik $layanan): int
    {
        $jam = $this->option('jam') !== null
            ? max(1, (int) $this->option('jam'))
            : AiJob::KEDALUWARSA_WAITING_INPUT_JAM;

        if ($this->option('kering')) {
            $jobs = AiJob::tanyaBalikKedaluwarsa($jam)->orderBy('id')->get(['id', 'created_at']);

            $this->info("{$jobs->count()} job waiting_input lewat {$jam} jam (tidak diubah):");

            foreach ($jobs as $job) {
                $this->line("  #{$job->id}  dibuat {$job->created_at}");
            }

            return self::SUCCESS;
        }

        $hasil = $layanan->jalankan($jam);

        $this->info("Diperiksa {$hasil['diperiksa']}, dibatalkan {$hasil['dibatalkan']}.");

        if ($hasil['ids'] !== []) {
            $this->line('  id: '.implode(', ', $hasil['ids']));
        }

        return self::SUCCESS;
    }
}
