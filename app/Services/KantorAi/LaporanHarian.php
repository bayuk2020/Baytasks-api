<?php

namespace App\Services\KantorAi;

use App\Models\AiGoal;
use App\Models\AiJob;
use App\Models\Approval;
use Illuminate\Support\Facades\DB;

/**
 * Laporan harian CEO, 07.00 WIB (FASE 3).
 *
 * Isinya empat hal yang diminta perintah induk: yang selesai, yang macet, yang
 * butuh approval, dan biaya kemarin.
 *
 * TIDAK memanggil LLM. Semua angkanya hasil query, dan laporan yang paling
 * dibutuhkan justru di pagi hari ketika ada yang rusak -- termasuk ketika yang
 * rusak adalah kuota LLM-nya sendiri. Laporan yang ikut mati bersama DeepSeek
 * bukan laporan.
 *
 * "Kemarin" dan "hari ini" dihitung di WIB, sama seperti kartu karyawan di
 * halaman Kantor AI, supaya dua angka yang Bayu lihat berdampingan tidak
 * pernah memakai batas hari yang berbeda.
 */
class LaporanHarian
{
    public function __construct(
        private TelegramKantorAi $tg,
    ) {}

    /**
     * Susun laporan. Dipisah dari pengirimannya supaya bisa diuji tanpa
     * menyentuh Telegram.
     *
     * @return array{teks: string, angka: array<string, mixed>}
     */
    public function susun(?string $tanggal = null): array
    {
        $hariIni = $tanggal ?? now('Asia/Jakarta')->toDateString();
        $kemarin = now('Asia/Jakarta')->parse($hariIni)->subDay()->toDateString();

        $jobKemarin = AiJob::whereDate('created_at', $kemarin)
            ->select('status', DB::raw('COUNT(*) as n'))
            ->groupBy('status')
            ->pluck('n', 'status')
            ->all();

        $selesai = (int) ($jobKemarin[AiJob::STATUS_DONE] ?? 0);

        $gagal = (int) ($jobKemarin[AiJob::STATUS_FAILED] ?? 0)
            + (int) ($jobKemarin[AiJob::STATUS_EXPIRED] ?? 0);

        // "Macet" bukan sama dengan "gagal": job yang masih terbuka padahal
        // dibuat kemarin atau lebih lama adalah yang benar-benar menggantung,
        // dan itulah yang perlu disebut namanya.
        $macet = AiJob::with('employee')
            ->whereIn('status', AiJob::STATUS_TERBUKA)
            ->whereDate('created_at', '<=', $kemarin)
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'employee_id', 'status', 'created_at']);

        $biayaKemarin = (float) AiJob::whereDate('created_at', $kemarin)->sum('cost_usd');
        $biayaHariIni = (float) AiJob::whereDate('created_at', $hariIni)->sum('cost_usd');

        $approval = Approval::where('status', 'pending')->orderBy('id')->get(['id', 'job_id', 'expires_at']);

        $tujuan = AiGoal::whereIn('status', AiGoal::STATUS_TERBUKA)->count();
        $tujuanTutupKemarin = AiGoal::whereIn('status', [AiGoal::STATUS_SELESAI, AiGoal::STATUS_BERHENTI])
            ->whereDate('selesai_at', $kemarin)
            ->count();

        $anggaran = (float) config('kantor_ai.budget.harian_usd', 0.15);

        $baris = ['Laporan '.$hariIni.' (angka kemarin, '.$kemarin.')'];
        $baris[] = '';
        $baris[] = 'Selesai: '.$selesai.' job'.($gagal > 0 ? ', gagal '.$gagal : '');

        if ($macet->isEmpty()) {
            $baris[] = 'Macet: tidak ada.';
        } else {
            $baris[] = 'Macet ('.$macet->count().'):';

            foreach ($macet as $j) {
                $baris[] = '  #'.$j->id.' '.($j->employee->code ?? '?').' '.$j->status
                    .' sejak '.substr((string) $j->created_at, 0, 16);
            }
        }

        if ($approval->isEmpty()) {
            $baris[] = 'Butuh approval: tidak ada.';
        } else {
            $baris[] = 'Butuh approval ('.$approval->count().'):';

            foreach ($approval as $a) {
                $baris[] = '  #'.$a->id.' job '.$a->job_id
                    .($a->expires_at ? ' — kedaluwarsa '.substr((string) $a->expires_at, 0, 16) : '');
            }
        }

        $baris[] = 'Biaya kemarin: $'.number_format($biayaKemarin, 6)
            .' dari anggaran $'.number_format($anggaran, 2).' per hari';

        if ($tujuan > 0 || $tujuanTutupKemarin > 0) {
            $baris[] = 'Tujuan: '.$tujuan.' jalan'
                .($tujuanTutupKemarin > 0 ? ', '.$tujuanTutupKemarin.' ditutup kemarin' : '');
        }

        return [
            'teks' => implode("\n", $baris),
            'angka' => [
                'tanggal' => $hariIni,
                'kemarin' => $kemarin,
                'selesai' => $selesai,
                'gagal' => $gagal,
                'macet' => $macet->count(),
                'approval_pending' => $approval->count(),
                'biaya_kemarin' => round($biayaKemarin, 8),
                'biaya_hari_ini' => round($biayaHariIni, 8),
                'anggaran_harian' => $anggaran,
                'tujuan_terbuka' => $tujuan,
                'tujuan_ditutup_kemarin' => $tujuanTutupKemarin,
            ],
        ];
    }

    /** @return array{terkirim: bool, alasan: string, angka: array<string, mixed>} */
    public function kirim(?string $tanggal = null): array
    {
        $l = $this->susun($tanggal);

        $chat = (string) config('kantor_ai.telegram.chat_id', '');

        if ($chat === '') {
            return ['terkirim' => false, 'alasan' => 'chat_id Kantor AI kosong', 'angka' => $l['angka']];
        }

        // Dikirim dari bot CEO. Kalau tokennya belum ada, `kirimPesan`
        // mengembalikan ok=false dan itu tercatat -- TIDAK jatuh ke bot lain
        // (pelajaran FASE 2, D-068).
        $r = $this->tg->kirimPesan($l['teks'], $chat, 'ceo');
        $ok = (bool) ($r['ok'] ?? false);

        return [
            'terkirim' => $ok,
            'alasan' => $ok ? '' : 'token bot ceo belum ada di .env, atau Telegram menolak (http '.($r['http'] ?? 0).')',
            'angka' => $l['angka'],
        ];
    }
}
