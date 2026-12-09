<?php

namespace App\Console\Commands;

use App\Services\KantorAi\Dispatcher;
use Illuminate\Console\Command;

/**
 * Satu putaran dispatcher (FASE 2): sapu approval dan job yang telat, lalu
 * jalankan antrian.
 *
 * Dipanggil scheduler tiap 5 menit lewat `->call()`, bukan `->command()` —
 * alasan yang sama dengan penyapu lain di Kernel: `->command()` menjalankan
 * proses anak dan CreateProcess gagal sporadis di mesin ini. Perintah ini
 * tetap ada supaya bisa dijalankan tangan waktu diperiksa.
 */
class KantorAiDispatch extends Command
{
    protected $signature = 'kantor-ai:dispatch {--batas=10 : Berapa job maksimal per putaran}';

    protected $description = 'Sapu approval/job kedaluwarsa dan jalankan antrian job Kantor AI';

    public function handle(Dispatcher $dispatcher): int
    {
        $h = $dispatcher->putaran((int) $this->option('batas'));

        $this->line(sprintf(
            'approval kedaluwarsa=%d  job kedaluwarsa=%d  dijalankan=%d  gagal=%d',
            $h['kedaluwarsa_approval'],
            $h['kedaluwarsa_job'],
            $h['dijalankan'],
            $h['gagal'],
        ));

        return self::SUCCESS;
    }
}
