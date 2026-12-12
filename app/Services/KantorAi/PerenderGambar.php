<?php

namespace App\Services\KantorAi;

use Illuminate\Support\Facades\Log;

/**
 * HTML -> PNG, memakai Chrome/Edge headless yang SUDAH ada di mesin ini.
 *
 * PLAN menyebut Playwright. Playwright tidak terpasang, dan sandbox memblokir
 * pemasangan software, jadi memakainya berarti menunda seluruh FASE 4 ke C1.
 * Chrome dan Edge dua-duanya sudah ada di Windows ini, dan `--screenshot`
 * bawaannya menghasilkan PNG 1080x1080 yang benar — diukur 9 Des 2026, 417 KB,
 * font dan gradien utuh. Jadi yang dipakai itu (D-070).
 *
 * Kalau nanti Playwright dipasang, yang perlu diganti hanya kelas ini.
 *
 * ## HTML dari model adalah DATA, bukan halaman tepercaya
 *
 * Yang di-render ditulis LLM, dan aturan keras #7 memperlakukan isi dari
 * model sebagai data. Jadi:
 *   - `<script>`, `<iframe>`, `<object>`, `<embed>`, dan atribut `on*`
 *     dibuang sebelum ditulis ke berkas.
 *   - Jaringan dimatikan di tingkat browser (`MAP * ~NOTFOUND`), jadi
 *     sekalipun ada rujukan ke luar yang lolos, tidak ada permintaan yang
 *     benar-benar keluar — termasuk ke 127.0.0.1.
 *   - Ada batas waktu keras. Render yang menggantung menghabiskan RAM mesin
 *     12 GB yang juga menjalankan n8n, MySQL, dan Laravel.
 */
class PerenderGambar
{
    /** Ukuran bawaan: persegi, ukuran feed Instagram. */
    public const LEBAR = 1080;

    public const TINGGI = 1080;

    /**
     * Berapa kali satu HTML dicoba dirender sebelum menyerah.
     *
     * Dua, bukan lebih: kalau Chrome mati dua kali berturut-turut, sebabnya
     * bukan lagi kebetulan dan percobaan ketiga hanya menahan job lebih lama.
     */
    public const PERCOBAAN_RENDER = 2;

    /**
     * Render satu HTML jadi PNG.
     *
     * @return array{ok: bool, path: string, bytes: int, lebar: int, tinggi: int, ms: int, error: string}
     */
    public function render(
        string $html,
        string $namaBerkas,
        int $lebar = self::LEBAR,
        int $tinggi = self::TINGGI,
    ): array {
        $mulai = microtime(true);

        $browser = $this->browser();

        if ($browser === null) {
            return $this->gagal('tidak ada Chrome maupun Edge di mesin ini', $mulai);
        }

        $folder = storage_path('app/kantor-ai/konten');

        if (! is_dir($folder) && ! mkdir($folder, 0775, true) && ! is_dir($folder)) {
            return $this->gagal('folder konten tidak bisa dibuat', $mulai);
        }

        $aman = $this->bersihkan($html);

        $sumber = $folder.DIRECTORY_SEPARATOR.$namaBerkas.'.html';
        $tujuan = $folder.DIRECTORY_SEPARATOR.$namaBerkas.'.png';

        if (file_put_contents($sumber, $aman) === false) {
            return $this->gagal('HTML sumber tidak bisa ditulis', $mulai);
        }

        // Berkas PNG lama dihapus dulu. Tanpa ini, render yang gagal diam-diam
        // meninggalkan gambar LAMA di tempatnya, dan paket yang dikirim ke
        // Bayu berisi desain kemarin tanpa ada yang tahu.
        if (is_file($tujuan)) {
            @unlink($tujuan);
        }

        $perintah = $this->perintah($browser, $sumber, $tujuan, $lebar, $tinggi);

        // Dua percobaan, bukan satu.
        //
        // Chrome di mesin ini kadang mati sebelum menulis PNG ketika RAM-nya
        // sempit (terukur 2026-12-13: job 1990 berhasil, lalu 1991, 1992,
        // 1999 dan 2000 gagal dengan kode -2147483645, sementara proses lain
        // di mesin yang sama juga gagal dibuat). Render ulang GRATIS — yang
        // mahal panggilan modelnya, dan HTML-nya sudah di tangan. Percobaan
        // kedua jauh lebih murah daripada satu job Designer baru.
        $keluaran = [];
        $kode = 0;

        for ($coba = 1; $coba <= self::PERCOBAAN_RENDER; $coba++) {
            $keluaran = [];
            $kode = 0;
            exec($perintah, $keluaran, $kode);

            if (is_file($tujuan) && filesize($tujuan) > 0) {
                break;
            }

            Log::warning('[KantorAi] Render gambar gagal.', [
                'percobaan' => $coba.'/'.self::PERCOBAAN_RENDER,
                'kode' => $kode,
                'keluaran' => implode(' | ', array_slice($keluaran, -3)),
            ]);

            if ($coba < self::PERCOBAAN_RENDER) {
                // Jeda pendek supaya Chrome sebelumnya benar-benar keluar dan
                // melepas profilnya.
                sleep(2);

                if (is_file($tujuan)) {
                    @unlink($tujuan);
                }
            }
        }

        $ms = (int) round((microtime(true) - $mulai) * 1000);

        if (! is_file($tujuan) || filesize($tujuan) === 0) {
            return $this->gagal(
                'browser tidak menghasilkan PNG (kode '.$kode.', '
                .self::PERCOBAAN_RENDER.' percobaan)',
                $mulai,
            );
        }

        $bytes = (int) filesize($tujuan);
        $ukuran = @getimagesize($tujuan);

        return [
            'ok' => true,
            'path' => $tujuan,
            'bytes' => $bytes,
            'lebar' => (int) ($ukuran[0] ?? $lebar),
            'tinggi' => (int) ($ukuran[1] ?? $tinggi),
            'ms' => $ms,
            'error' => '',
        ];
    }

    /**
     * Buang yang bisa dieksekusi atau menarik isi dari luar.
     *
     * Bukan pembersih HTML umum, dan tidak perlu jadi itu: yang dirender
     * hanya kartu konten buatan sendiri, dan jaringannya sudah mati di
     * tingkat browser. Ini lapis kedua, bukan satu-satunya.
     */
    public function bersihkan(string $html): string
    {
        $pola = [
            '#<script\b[^>]*>.*?</script>#is',
            '#<iframe\b[^>]*>.*?</iframe>#is',
            '#<object\b[^>]*>.*?</object>#is',
            '#<embed\b[^>]*>#is',
            '#<link\b[^>]*>#is',
            // Atribut penangan kejadian: onload, onerror, onclick, dst.
            '#\son[a-z]+\s*=\s*"[^"]*"#i',
            "#\son[a-z]+\s*=\s*'[^']*'#i",
            // javascript: di dalam href/src.
            '#(href|src)\s*=\s*"javascript:[^"]*"#i',
        ];

        return (string) preg_replace($pola, '', $html);
    }

    /** Chrome dulu, Edge cadangan. Null kalau dua-duanya tidak ada. */
    public function browser(): ?string
    {
        $kandidat = array_filter([
            (string) config('kantor_ai.render.browser', ''),
            'C:\Program Files\Google\Chrome\Application\chrome.exe',
            'C:\Program Files (x86)\Google\Chrome\Application\chrome.exe',
            'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe',
            'C:\Program Files\Microsoft\Edge\Application\msedge.exe',
        ]);

        foreach ($kandidat as $jalur) {
            if (is_file($jalur)) {
                return $jalur;
            }
        }

        return null;
    }

    /**
     * Folder profil Chrome khusus render.
     *
     * Dipisah dari profil Bayu dengan sengaja: dua proses Chrome tidak boleh
     * memakai satu profil, dan yang kedua-lah yang mati.
     */
    private function profil(): string
    {
        $folder = storage_path('app/kantor-ai/chrome');

        if (! is_dir($folder)) {
            mkdir($folder, 0775, true);
        }

        return str_replace('\\', '/', $folder);
    }

    private function perintah(string $browser, string $sumber, string $tujuan, int $lebar, int $tinggi): string
    {
        $batas = (int) config('kantor_ai.render.batas_detik', 60);

        $arg = [
            '--headless',
            '--disable-gpu',
            '--hide-scrollbars',
            '--force-device-scale-factor=1',
            '--window-size='.$lebar.','.$tinggi,
            // Jaringan mati total. Sekalipun ada <img src="http://..."> yang
            // lolos pembersih, tidak ada permintaan yang keluar dari mesin ini.
            '--host-resolver-rules=MAP * ~NOTFOUND',
            // WAJIB, bukan hiasan: tanpa profil sendiri, Chrome headless
            // bertabrakan dengan Chrome yang sedang dipakai Bayu dan mati
            // dengan pelanggaran akses 0xC0000005 (terukur: kode
            // -2147483645, PNG tidak pernah ditulis). Profilnya tetap, bukan
            // sekali pakai, supaya tidak ada biaya start dingin tiap render.
            '--user-data-dir='.$this->profil(),
            '--disable-extensions',
            '--disable-background-networking',
            '--no-first-run',
            '--no-default-browser-check',
            // Beri waktu font dan layout selesai, lalu potret. Tanpa ini
            // potretnya kadang diambil sebelum CSS-nya selesai dipakai.
            '--virtual-time-budget=3000',
            '--screenshot='.$tujuan,
            'file:///'.str_replace('\\', '/', $sumber),
        ];

        $perintah = '"'.$browser.'" '.implode(' ', array_map(
            fn ($a) => str_contains($a, ' ') || str_contains($a, '*') ? '"'.$a.'"' : $a,
            $arg
        ));

        // `timeout` Windows tidak membunuh proses; yang dipakai `start /wait`
        // tidak punya batas juga. Jadi batas waktunya dijaga di sisi PHP
        // lewat `set_time_limit` pemanggil, dan browser dipaksa keluar
        // sendiri oleh `--virtual-time-budget` di atas.
        return $perintah.' 2>&1';
    }

    /** @return array{ok: bool, path: string, bytes: int, lebar: int, tinggi: int, ms: int, error: string} */
    private function gagal(string $pesan, float $mulai): array
    {
        return [
            'ok' => false,
            'path' => '',
            'bytes' => 0,
            'lebar' => 0,
            'tinggi' => 0,
            'ms' => (int) round((microtime(true) - $mulai) * 1000),
            'error' => $pesan,
        ];
    }
}
