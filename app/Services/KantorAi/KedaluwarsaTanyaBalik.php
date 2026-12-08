<?php

namespace App\Services\KantorAi;

use App\Models\AiJob;
use App\Support\WaktuKantorAi;
use Illuminate\Support\Facades\Log;

/**
 * Menutup pertanyaan tanya-balik yang tidak pernah dijawab (D-063).
 *
 * Kenapa perlu: saat Sekretaris tidak yakin, ia mengirim pertanyaan bertombol
 * ke Telegram dan job-nya diparkir di `waiting_input`. Kalau tombolnya tidak
 * pernah ditekan, job itu duduk di sana selamanya. Pada uji Langkah 6 ada enam
 * job sapaan yang menggantung seperti itu.
 *
 * Kenapa 24 jam, bukan 72 seperti approval: pertanyaan "ini yang mana?" hanya
 * berarti selama Bayu masih ingat pesan yang ia kirim. Approval aksi keluar
 * (aturan keras #4) tetap 72 jam -- itu status dan jalur yang berbeda.
 *
 * Dipanggil scheduler Laravel, BUKAN cron n8n (D-028).
 */
class KedaluwarsaTanyaBalik
{
    /**
     * @return array{diperiksa: int, dibatalkan: int, ids: array<int, int>}
     */
    public function jalankan(?int $jam = null): array
    {
        $jam = $jam ?? AiJob::KEDALUWARSA_WAITING_INPUT_JAM;

        // Id dikumpulkan dulu, baru diubah satu-satu. Kalau diubah sambil
        // di-chunk, barisnya keluar dari hasil query di tengah jalan karena
        // yang difilter justru kolom `status` yang sedang diubah.
        $ids = AiJob::tanyaBalikKedaluwarsa($jam)->orderBy('id')->pluck('id')->all();

        $dibatalkan = [];

        foreach ($ids as $id) {
            $job = AiJob::find($id);

            if (! $job) {
                continue;
            }

            $output = is_array($job->output) ? $job->output : [];
            $output['kedaluwarsa'] = [
                'sebab' => "tidak dijawab dalam {$jam} jam",
                'pada' => WaktuKantorAi::iso(WaktuKantorAi::sekarang()),
            ];

            // Atomik, pola yang sama dengan keputusan approval (aturan keras
            // #4): kalau Bayu menekan tombol pada detik yang sama, status
            // sudah bukan `waiting_input` dan nol baris berubah -- jawabannya
            // yang menang, bukan kedaluwarsanya.
            $berubah = AiJob::where('id', $id)
                ->where('status', AiJob::STATUS_WAITING_INPUT)
                ->update([
                    'status' => AiJob::STATUS_CANCELLED,
                    'output' => json_encode($output),
                    'finished_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
                    'updated_at' => now(),
                ]);

            if ($berubah === 1) {
                $dibatalkan[] = $id;
            }
        }

        if ($dibatalkan !== []) {
            Log::info('[KantorAi] tanya-balik kedaluwarsa jadi cancelled: '.implode(', ', $dibatalkan));
        }

        return [
            'diperiksa' => count($ids),
            'dibatalkan' => count($dibatalkan),
            'ids' => $dibatalkan,
        ];
    }
}
