<?php

namespace App\Services\KantorAi;

/**
 * Tarif dan biaya satu panggilan LLM.
 *
 * Dipisah dari LlmService supaya bisa diuji tanpa menyentuh jaringan: seluruh
 * kelas ini fungsi murni atas (nama model, jumlah token, jam).
 */
class BiayaLlm
{
    /**
     * Apakah waktu tertentu jatuh di jam peak DeepSeek?
     *
     * Jam peak dari dokumentasi resmi: Senin–Jumat 01.00–04.00 dan
     * 06.00–10.00 UTC (= 08.00–11.00 dan 13.00–17.00 WIB). Sabtu dan Minggu
     * off-peak seluruh hari. Hari libur nasional Tiongkok juga off-peak, dan
     * itu TIDAK dihitung di sini — daftarnya berubah tiap tahun, dan salah
     * hitung ke arah "peak" hanya membuat perkiraan biaya terlalu mahal,
     * bukan terlalu murah.
     */
    public function peak(?int $ts = null): bool
    {
        $ts ??= time();

        if ((int) gmdate('N', $ts) >= 6) {
            return false;
        }

        $jam = (int) gmdate('G', $ts);

        foreach ((array) config('kantor_ai.jam_peak_utc', []) as [$dari, $sampai]) {
            if ($jam >= $dari && $jam < $sampai) {
                return true;
            }
        }

        return false;
    }

    public function namaTarif(?int $ts = null): string
    {
        return $this->peak($ts) ? 'peak' : 'off-peak';
    }

    /**
     * Kapan jam off-peak berikutnya mulai (FASE 3).
     *
     * Dipakai untuk menggeser perencanaan CEO yang tidak mendesak: di
     * off-peak harganya setengah, dan `deepseek-v4-pro` dengan thinking nyala
     * adalah satu-satunya tempat di kantor ini yang selisihnya terasa.
     *
     * Kalau sekarang sudah off-peak, yang dikembalikan adalah sekarang --
     * jadi pemanggilnya tidak perlu memeriksa dua kali.
     *
     * Dihitung per jam, bukan per menit: batas jendela peak DeepSeek memang
     * jatuh di jam bulat UTC, jadi tidak ada ketelitian yang hilang.
     */
    public function berikutnyaOffPeak(?int $ts = null): int
    {
        $ts ??= time();

        if (! $this->peak($ts)) {
            return $ts;
        }

        // Awal jam berikutnya, lalu maju jam demi jam. Paling jauh 24 jam:
        // akhir pekan seluruhnya off-peak, jadi tidak mungkin tidak ketemu.
        $jam = (int) (floor($ts / 3600) * 3600) + 3600;

        for ($i = 0; $i < 24; $i++) {
            if (! $this->peak($jam)) {
                return $jam;
            }

            $jam += 3600;
        }

        return $jam;
    }

    /**
     * Biaya satu panggilan, dolar.
     *
     * Model yang tidak ada di tabel tarif menghasilkan 0.0. Itu BUKAN klaim
     * bahwa model itu gratis selamanya — artinya cuma: tidak ada tarif yang
     * tercatat, jadi tidak ada angka yang boleh dikarang.
     *
     * @param  array{hit?: int, miss?: int, out?: int}  $tok
     */
    public function hitung(string $model, array $tok, ?bool $peak = null): float
    {
        $tarif = config('kantor_ai.tarif.'.$model);

        if (! is_array($tarif)) {
            return 0.0;
        }

        $peak ??= $this->peak();
        $kali = $peak ? 2.0 : 1.0;

        $usd = ((int) ($tok['hit'] ?? 0)) * (float) $tarif['hit']
            + ((int) ($tok['miss'] ?? 0)) * (float) $tarif['miss']
            + ((int) ($tok['out'] ?? 0)) * (float) $tarif['out'];

        // 8 desimal, sama dengan kolom cost_usd. Satu panggilan deepseek-flash
        // sekitar $0.00006, jadi pembulatan ke 4 desimal akan membuatnya nol.
        return round($usd * $kali / 1_000_000, 8);
    }

    /** Apakah model ini memakai uang nyata? */
    public function berbayar(string $model): bool
    {
        return is_array(config('kantor_ai.tarif.'.$model));
    }
}
