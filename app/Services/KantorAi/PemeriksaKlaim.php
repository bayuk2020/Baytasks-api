<?php

namespace App\Services\KantorAi;

/**
 * Penjaga klaim produk: apa yang ditulis Designer dan Publisher tentang
 * barangnya harus ada di `ai_products.fakta` produk yang sedang dikerjakan
 * (D-072; sebelumnya "fakta produk" di brand kit tunggal).
 *
 * Kenapa penjaganya di PINTU KELUAR dan bukan cuma di prompt: prompt adalah
 * permintaan, dan model yang diminta "jangan mengarang" tetap mengarang
 * sesekali -- itu sudah terjadi ("dipakai tiga kali seminggu", "warna tidak
 * luntur", dua-duanya tidak ada di data mana pun).
 *
 * Kenapa HASILNYA peringatan dan bukan penolakan: "klaim yang tidak ada di
 * data" tidak bisa dibuktikan oleh kode. Daftar pola di bawah menangkap
 * bentuk klaim yang paling sering muncul, tapi ia pasti melewatkan parafrase
 * dan pasti sesekali menandai kalimat yang sebenarnya jujur. Menolak
 * caption berarti membayar model lagi, dan bisa berakhir tanpa caption sama
 * sekali. Jadi yang dilakukan kode: menandai, dan menaruh tandanya DI ATAS
 * tombol Setuju -- Bayu yang memutuskan, dengan peringatannya terlihat.
 */
final class PemeriksaKlaim
{
    /**
     * Bentuk kalimat yang berarti "klaim tentang produk".
     *
     * Satuan waktu dan frekuensi ikut karena contoh yang paling nyata
     * berbentuk begitu: "dipakai tiga kali seminggu". Nama warna atau
     * jumlah varian TIDAK ikut -- "5 warna" bukan klaim, itu keterangan.
     */
    private const POLA = [
        // Daya tahan: "tidak luntur", "anti air", "tahan panas".
        '/\b(?:tidak|anti|bebas|tahan)[\s-]+(?:luntur|pudar|kusut|sobek|robek|melar|air|panas|bau|jamur|keriput|susut)\b/u',

        // Bentuk halus dari hal yang sama. Ditambahkan 2026-12-11 setelah
        // keluaran NYATA (konten #2) lolos dari pola di atas dengan
        // "warnanya belum turun".
        '/\b(?:belum|nggak|enggak|gak)\s+(?:turun|pudar|luntur|melar|kusut|susut|bau|rusak)\b/u',

        // Sifat bahan. Juga dari konten #2: "bahan adem" ditulis model tanpa
        // satu baris data pun yang menyebutnya.
        '/\b(?:adem|sejuk|tidak gerah|menyerap keringat|cepat kering|anti ?bakteri|lembut di kulit)\b/u',

        // Angka + satuan waktu: "tiga kali seminggu", "3x sehari", "5 tahun".
        '/\b(?:\d+|satu|dua|tiga|empat|lima|enam|tujuh|delapan|sembilan|sepuluh|belasan|puluhan|ratusan|ribuan)\s*(?:x|kali|jam|hari|minggu|bulan|tahun)\b/u',

        // Persentase apa pun.
        '/\b\d+\s*%/u',

        // Jaminan dan sertifikasi.
        '/\b(?:garansi|bergaransi|jaminan|uang kembali|bersertifikat|sertifikasi|sni|berstandar|teruji|terbukti|klinis|lolos uji)\b/u',

        // Superlatif dan status. Daftarnya ditulis satu-satu, bukan /ter\w+/:
        // "terjangkau", "terbuat", dan "terlihat" bukan klaim.
        '/\b(?:terbaik|terkuat|tercepat|terawet|ternyaman|paling\s+\w+|nomor\s+satu|no\.?\s*1|original|premium|otentik|asli pabrik)\b/u',

        // Umur pakai.
        '/\b(?:awet|tahan lama|seumur hidup|bertahun-tahun)\b/u',

        // Angka sosial dan testimoni: yang paling berbahaya karena paling
        // mudah dipercaya pembaca.
        '/\b(?:sudah|telah)\s+(?:terjual|dipakai|dipercaya|digunakan)\b/u',
        '/\b(?:ribuan|puluhan|ratusan|\d+)\s+(?:pelanggan|pembeli|atlet|pesilat|perguruan|sekolah)\b/u',
        '/\b(?:kata|menurut|testimoni)\s+(?:pelanggan|pembeli|atlet|pesilat)\b/u',

        // TESTIMONI ORANG PERTAMA. Ditambahkan 2026-12-11 dari keluaran
        // NYATA: caption konten #2 dibuka dengan "Jersey silat yang saya
        // pakai sendiri buat latihan, jadi saya tahu rasanya" dan ditutup
        // "Dipakai sendiri, bukan sekadar jualan". Tidak ada satu pun baris
        // data yang mengatakan Bayu memakai barangnya; modelnya mengarang
        // pengalaman pribadi ATAS NAMA BAYU. Itu kelas klaim yang paling
        // berat di daftar ini -- pembeli tidak bisa memeriksanya, dan yang
        // dipertaruhkan nama orangnya, bukan sifat barangnya.
        //
        // Yang dicari: orang pertama + kata kerja memakai/mencoba/
        // membuktikan. "saya jawab", "kami bantu jawab", "saya kirim" TIDAK
        // ikut: itu janji layanan, bukan klaim pengalaman atas produk.
        '/\b(?:saya|aku|gue|gua|kami|kita)\s+(?:yang\s+|sudah\s+|udah\s+|pernah\s+|selalu\s+|juga\s+)*(?:pakai|memakai|makai|make|coba|mencoba|nyoba|nyobain|uji|menguji|tes|buktikan|membuktikan|rasakan|merasakan|rasain|jahit|menjahit|produksi|memproduksi)\b/u',
        '/\b(?:pakai|dipakai|dipake|coba|dicoba|diuji|dites|ditest|jahit|dijahit)\s+sendiri\b/u',
        '/\b(?:saya|aku|gue|kami)\s+tahu\s+(?:rasanya|bedanya|kualitasnya|hasilnya)\b/u',
        '/\bpengalaman\s+(?:saya|aku|kami|pribadi|sendiri)\b/u',
        '/\bbukan\s+(?:sekadar|sekedar|cuma|hanya)\s+(?:jualan|dagang|dagangan|cerita)\b/u',
    ];

    /**
     * Klaim di `$teks` yang tidak didukung satu pun baris `$fakta`.
     *
     * @param  array<int, string>  $fakta
     * @return array<int, string>
     */
    public static function tanpaData(string $teks, array $fakta): array
    {
        $teks = self::rata($teks);

        if ($teks === '') {
            return [];
        }

        $faktaRata = [];

        foreach ($fakta as $f) {
            $r = self::rata((string) $f);

            if ($r !== '') {
                $faktaRata[] = $r;
            }
        }

        $temuan = [];

        foreach (self::POLA as $pola) {
            if (! preg_match_all($pola, $teks, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($m[0] as [$cocok, $_posisi]) {
                if (self::didukung($cocok, $faktaRata)) {
                    continue;
                }

                $kutipan = '"'.self::rata($cocok).'"';

                // Satu baris per klaim, bukan per kemunculan: caption yang
                // mengulang "tidak luntur" tiga kali tidak perlu tiga
                // peringatan yang sama.
                if (! in_array($kutipan, $temuan, true)) {
                    $temuan[] = $kutipan;
                }

                if (count($temuan) >= 8) {
                    return $temuan;
                }
            }
        }

        return $temuan;
    }

    /** Teks yang kelihatan dari satu berkas HTML: tanpa CSS, tanpa tag. */
    public static function teksHtml(string $html): string
    {
        $html = preg_replace('#<(style|script)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Apakah klaim ini disebut salah satu baris fakta?
     *
     * Dua cara, keduanya longgar dengan sengaja -- penjaga ini menandai,
     * jadi kesalahan yang lebih murah adalah MELEWATKAN klaim yang
     * sebenarnya karangan, bukan menandai fakta yang sebenarnya benar:
     * (1) klaimnya tertulis apa adanya di satu baris fakta, atau
     * (2) semua kata panjang di klaim itu muncul dalam satu baris fakta.
     *
     * @param  array<int, string>  $fakta
     */
    private static function didukung(string $klaim, array $fakta): bool
    {
        if ($fakta === []) {
            return false;
        }

        $klaim = self::rata($klaim);

        foreach ($fakta as $f) {
            if (str_contains($f, $klaim)) {
                return true;
            }
        }

        $kata = [];

        foreach (preg_split('/\s+/u', $klaim) ?: [] as $k) {
            if (mb_strlen($k) >= 4) {
                $kata[] = $k;
            }
        }

        if ($kata === []) {
            return false;
        }

        foreach ($fakta as $f) {
            $semua = true;

            foreach ($kata as $k) {
                if (! str_contains($f, $k)) {
                    $semua = false;

                    break;
                }
            }

            if ($semua) {
                return true;
            }
        }

        return false;
    }

    /** Huruf kecil, satu spasi, tanpa tanda baca yang memecah kata. */
    private static function rata(string $teks): string
    {
        $teks = mb_strtolower(trim($teks));
        $teks = preg_replace('/[\x{00A0}\s]+/u', ' ', $teks) ?? $teks;

        return trim($teks);
    }
}
