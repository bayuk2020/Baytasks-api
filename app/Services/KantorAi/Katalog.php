<?php

namespace App\Services\KantorAi;

use App\Models\AiBrand;
use App\Models\AiContent;
use App\Models\AiJob;
use App\Models\AiProduct;
use Illuminate\Support\Collection;

/**
 * Katalog: produk mana yang sedang dikerjakan, dan apa yang karyawan boleh
 * tahu tentangnya (FASE 4, D-072).
 *
 * Satu kelas, dua pekerjaan yang sebelumnya tidak dikerjakan siapa pun:
 *
 * 1. MENENTUKAN PRODUK. Sebelum ini tidak ada satu pun tempat di kode yang
 *    menanyakan "produk apa?". Akibatnya terukur: Bayu menulis "susun
 *    caption untuk kartu jersey silat yang tadi", dan Publisher menjual
 *    KARTUNYA -- "kartu jersey silat buat yang ingin punya kenang-kenangan
 *    kecil" (konten #9 dan #11). Kartu itu visual promosi; produknya jersey.
 *    Tidak ada model yang bisa menyimpulkan itu dari kalimat tadi, jadi
 *    yang harus berubah adalah apa yang dikirim, bukan promptnya saja.
 *
 * 2. MENYERAHKAN DESAIN. Publisher sebelumnya hanya menerima judul dan
 *    konsep desain, dan HANYA kalau jobnya punya `goal_id`. Job yang lahir
 *    dari pesan Telegram langsung tidak punya goal_id, jadi Publisher
 *    menulis caption untuk gambar yang tidak pernah ia lihat -- dan
 *    paketnya keluar tanpa PNG. Di sini serah terimanya wajib membawa tiga
 *    hal: produk yang dipromosikan, teks yang TERTULIS di kartu, dan id
 *    berkas gambarnya.
 */
final class Katalog
{
    /** Desain selama ini masih "yang tadi" untuk Bayu: 24 jam. */
    public const JAM_DESAIN_TERBARU = 24;

    /**
     * Produk untuk satu job.
     *
     * Urutannya dari yang paling pasti ke yang paling lemah, dan BERHENTI
     * sebelum menebak:
     *   1. `product_id` di input job (dari CEO, dari tombol, dari serah terima)
     *   2. nama atau alias produk yang muncul di teks pesan
     *   3. kalau katalog hanya punya SATU produk aktif, itu produknya
     *   4. kalau tidak, tidak ada produk — pemanggil wajib bertanya balik
     *
     * Langkah 3 bukan tebakan: dengan satu produk di katalog tidak ada
     * kemungkinan lain yang bisa dimaksud. Tetap disebutkan di balasan
     * supaya kelihatan, bukan diam-diam.
     *
     * @return array{produk: ?AiProduct, cara: string, pilihan: Collection<int, AiProduct>}
     */
    public static function untukJob(AiJob $job): array
    {
        $input = (array) ($job->input ?? []);
        $pilihan = AiProduct::aktifSemua();

        $id = (int) ($input['product_id'] ?? 0);

        if ($id > 0) {
            $p = $pilihan->firstWhere('id', $id) ?? AiProduct::find($id);

            if ($p) {
                return ['produk' => $p, 'cara' => 'input', 'pilihan' => $pilihan];
            }
        }

        $teks = trim((string) ($input['pesan'] ?? ''));
        $p = self::dariTeks($teks, $pilihan);

        if ($p) {
            return ['produk' => $p, 'cara' => 'nama', 'pilihan' => $pilihan];
        }

        if ($pilihan->count() === 1) {
            return ['produk' => $pilihan->first(), 'cara' => 'tunggal', 'pilihan' => $pilihan];
        }

        return ['produk' => null, 'cara' => 'tidak-ada', 'pilihan' => $pilihan];
    }

    /**
     * Produk yang namanya, slug-nya, atau alias-nya disebut di teks.
     *
     * Yang paling PANJANG menang: kalau ada "Jersey Silat" dan "Jersey Silat
     * Anak", pesan yang menyebut yang kedua tidak boleh memilih yang
     * pertama hanya karena namanya lebih dulu cocok.
     *
     * @param  Collection<int, AiProduct>|null  $pilihan
     */
    public static function dariTeks(string $teks, ?Collection $pilihan = null): ?AiProduct
    {
        $teks = mb_strtolower(trim($teks));

        if ($teks === '') {
            return null;
        }

        $pilihan ??= AiProduct::aktifSemua();
        $terbaik = null;
        $panjang = 0;

        foreach ($pilihan as $p) {
            $kata = array_merge([$p->nama, $p->slug], $p->aliasBersih());

            foreach ($kata as $k) {
                $k = mb_strtolower(trim((string) $k));

                if ($k === '' || mb_strlen($k) < 3) {
                    continue;
                }

                if (str_contains($teks, $k) && mb_strlen($k) > $panjang) {
                    $terbaik = $p;
                    $panjang = mb_strlen($k);
                }
            }
        }

        return $terbaik;
    }

    /**
     * Fakta yang sah untuk satu produk. SATU-SATUNYA sumber klaim.
     *
     * Tanpa produk, daftarnya kosong — dan kosong berarti tidak ada klaim
     * yang boleh ditulis, bukan boleh menulis apa saja.
     *
     * @return list<string>
     */
    public static function fakta(?AiProduct $produk): array
    {
        return $produk?->faktaBersih() ?? [];
    }

    /**
     * Blok brand + produk untuk bagian DINAMIS prompt.
     *
     * Di bagian dinamis, bukan `system_prompt`: fakta produk adalah daftar
     * yang paling sering Bayu tambah, dan menaruhnya di bagian statis
     * berarti satu fakta baru menghanguskan context cache dua karyawan
     * (D-064).
     */
    public static function blok(?AiProduct $produk): string
    {
        $brand = $produk?->brand ?? AiBrand::aktif();
        $b = [];

        if ($brand) {
            $b[] = $brand->untukPrompt();
        }

        if ($produk) {
            $b[] = '';
            $b[] = $produk->untukPrompt();

            return implode("\n", $b);
        }

        $b[] = '';
        $b[] = 'PRODUK: BELUM DITENTUKAN.';
        $b[] = 'Kamu belum tahu produk mana yang dipromosikan, jadi kamu TIDAK';
        $b[] = 'BOLEH menebaknya dan tidak boleh menulis satu klaim pun.';
        $b[] = AiProduct::blokFakta(null);

        return implode("\n", $b);
    }

    /**
     * Desain yang sedang dipasangi caption, untuk satu job Publisher.
     *
     * Tiga jalur, dari yang paling pasti:
     *   1. `konten_id` di input job — serah terima yang menyebutkan desainnya
     *   2. `goal_id` — langkah CEO untuk tujuan yang sama
     *   3. desain draf TERBARU yang gambarnya ada, maksimal 24 jam, dan
     *      produknya sama kalau dua-duanya punya produk
     *
     * Jalur 3 ada karena Bayu menulis "yang tadi": job dari pesan Telegram
     * langsung tidak punya goal_id, dan tanpa jalur ini Publisher tidak
     * pernah melihat gambar apa pun.
     */
    public static function desainUntuk(AiJob $job, ?AiProduct $produk = null): ?AiContent
    {
        $input = (array) ($job->input ?? []);

        $kontenId = (int) ($input['konten_id'] ?? 0);

        if ($kontenId > 0 && ($k = AiContent::find($kontenId))) {
            return $k;
        }

        $goalId = (int) ($input['goal_id'] ?? 0);

        if ($goalId > 0) {
            $k = AiContent::where('goal_id', $goalId)
                ->where('status', AiContent::STATUS_DRAF)
                ->orderByDesc('id')
                ->first();

            if ($k) {
                return $k;
            }
        }

        $q = AiContent::where('status', AiContent::STATUS_DRAF)
            ->whereNotNull('gambar_path')
            ->where('created_at', '>=', now()->subHours(self::JAM_DESAIN_TERBARU))
            ->orderByDesc('id');

        if ($produk) {
            // Produk yang sama, atau desain lama yang belum punya produk.
            // Desain milik produk LAIN tidak boleh dipakai: caption-nya akan
            // menjelaskan barang yang tidak ada di gambarnya.
            $q->where(function ($w) use ($produk) {
                $w->where('product_id', $produk->id)->orWhereNull('product_id');
            });
        }

        return $q->first();
    }

    /**
     * Serah terima Designer -> Publisher: tiga hal yang wajib ikut.
     *
     * Teks kartu dibaca dari HTML-nya, bukan dari judul: judul adalah nama
     * arsip ("Kartu Jersey Silat"), dan justru judul itulah yang membuat
     * Publisher menulis caption tentang kartu. Yang perlu ia tahu adalah
     * kalimat yang BENAR-BENAR tercetak di gambar.
     */
    public static function blokDesain(?AiContent $konten): string
    {
        if (! $konten) {
            return "\n\nDESAIN: BELUM ADA.\n"
                ."Tidak ada kartu yang bisa dipasangi caption. Tulis caption\n"
                ."seperti biasa, tapi ketahuilah paketnya TIDAK akan dikirim\n"
                .'sebagai siap posting selama gambarnya belum ada.';
        }

        $b = ["\n\nDESAIN YANG PERLU CAPTION (serah terima dari Designer):"];
        $b[] = '- konten id: '.$konten->id;
        $b[] = '- judul arsip: '.$konten->judul;

        if ($konten->konsep) {
            $b[] = '- konsep: '.$konten->konsep;
        }

        $b[] = '- berkas gambar: '.($konten->punyaGambar()
            ? basename((string) $konten->gambar_path)
                .' ('.$konten->gambar_lebar.'x'.$konten->gambar_tinggi.')'
            : 'BELUM ADA');

        $teks = $konten->html ? trim(PemeriksaKlaim::teksHtml((string) $konten->html)) : '';

        $b[] = '- teks yang TERTULIS di kartu: '.($teks === ''
            ? '(tidak ada teks)'
            : mb_substr($teks, 0, 600));

        $b[] = '';
        $b[] = 'Kartu ini GAMBAR PROMOSI, bukan barang yang dijual. Yang dijual';
        $b[] = 'adalah produk di bagian PRODUK YANG DIPROMOSIKAN di atas. Jangan';
        $b[] = 'pernah menulis caption yang menawarkan kartunya, poster, desain,';
        $b[] = 'atau gambarnya.';

        return implode("\n", $b);
    }
}
