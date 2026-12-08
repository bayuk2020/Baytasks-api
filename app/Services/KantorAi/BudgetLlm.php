<?php

namespace App\Services\KantorAi;

use App\Models\AiJob;
use App\Models\AiNotice;
use Illuminate\Support\Facades\Log;

/**
 * Budget LLM harian.
 *
 * Sumber angkanya SUM(ai_jobs.cost_usd) hari ini — tidak ada penghitung
 * terpisah yang bisa berbeda dari datanya (aturan keras #1). Biayanya
 * disimpan per job, jadi "pemakaian per karyawan" juga keluar dari tabel yang
 * sama tanpa key DeepSeek per karyawan.
 *
 * Race yang diakui, bukan ditutupi: dua panggilan yang berbarengan bisa
 * dua-duanya melihat budget masih ada lalu dua-duanya jalan. Kelebihannya
 * paling banyak sebesar satu panggilan (sekitar $0,0003 di deepseek-flash),
 * dan satu-satunya cara menutupnya rapat adalah mengunci baris sebelum setiap
 * panggilan LLM — yang berarti seluruh Kantor AI jadi serial. Tidak sebanding.
 */
class BudgetLlm
{
    public function batas(): float
    {
        return (float) config('kantor_ai.budget.harian_usd', 0.15);
    }

    /** Total biaya hari ini (WIB), dolar. */
    public function terpakai(): float
    {
        return (float) AiJob::whereDate('created_at', now()->toDateString())
            ->sum('cost_usd');
    }

    public function sisa(): float
    {
        return max(0.0, $this->batas() - $this->terpakai());
    }

    public function habis(): bool
    {
        return $this->terpakai() >= $this->batas();
    }

    /**
     * Dipanggil sesudah budget terbukti habis. Mengembalikan true kalau
     * notifikasi memang baru dikirim sekarang (sekali sehari).
     */
    public function beriTahuSekali(?TelegramKantorAi $tg = null): bool
    {
        $detail = [
            'terpakai_usd' => round($this->terpakai(), 6),
            'batas_usd' => $this->batas(),
        ];

        if (! AiNotice::klaim(AiNotice::BUDGET_HABIS, $detail)) {
            return false;
        }

        Log::warning('[KantorAi] Budget LLM harian habis.', $detail);

        $pesan = sprintf(
            "Budget LLM harian habis.\nTerpakai: \$%.5f dari \$%.2f.\n"
                ."Semua karyawan AI pindah ke provider gratis sampai besok.",
            $detail['terpakai_usd'],
            $detail['batas_usd']
        );

        ($tg ?? app(TelegramKantorAi::class))->kirim($pesan);

        return true;
    }
}
