<?php

namespace Tests\Feature;

use App\Models\AiBrand;
use App\Models\AiContent;
use App\Models\AiProduct;
use App\Services\KantorAi\Katalog;
use App\Services\KantorAi\PemeriksaKlaim;
use App\Services\KantorAi\SkemaDesainer;
use App\Services\KantorAi\SkemaPublisher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Larangan klaim produk tanpa data (FASE 4, D-071).
 *
 * Yang diuji di sini BUKAN "modelnya patuh" — itu tidak bisa diuji tanpa
 * membayar model. Yang diuji: kalau modelnya tidak patuh, apakah kodenya
 * melihat, dan apakah Bayu diberi tahu sebelum menekan Setuju.
 */
class KantorAiKlaimTest extends TestCase
{
    use DatabaseTransactions;

    private const FAKTA = [
        'Bahan drill, dijahit rangkap di bagian lengan',
        'Tersedia 5 warna',
    ];

    public function test_klaim_karangan_ditandai(): void
    {
        $temuan = PemeriksaKlaim::tanpaData(
            'Jersey silat yang nyaman dipakai tiga kali seminggu, warnanya tidak luntur.',
            self::FAKTA,
        );

        $gabung = implode(' ', $temuan);

        $this->assertStringContainsString('tidak luntur', $gabung);
        $this->assertStringContainsString('tiga kali', $gabung);
    }

    /**
     * Tiga klaim dari caption NYATA konten #2, yang semuanya lolos ke
     * Telegram 2026-12-11 tanpa satu peringatan pun. Dua di antaranya
     * ("belum turun", "adem") juga lolos dari pola versi pertama.
     */
    public function test_tiga_klaim_dari_konten_nyata_tertangkap(): void
    {
        $caption = 'Bahan adem, penting banget buat latihan tiga kali seminggu. '
            .'Soal warna, yang ini warnanya belum turun, masih sama seperti awal.';

        $gabung = implode(' ', PemeriksaKlaim::tanpaData($caption, self::FAKTA));

        foreach (['adem', 'tiga kali', 'belum turun'] as $klaim) {
            $this->assertStringContainsString($klaim, $gabung);
        }
    }

    public function test_klaim_yang_memang_ada_di_fakta_tidak_ditandai(): void
    {
        $fakta = array_merge(self::FAKTA, [
            'Sudah diuji: warna tidak luntur setelah 20 kali cuci',
        ]);

        $this->assertSame([], PemeriksaKlaim::tanpaData(
            'Warnanya tidak luntur.',
            $fakta,
        ));
    }

    public function test_fakta_kosong_berarti_tiap_klaim_ditandai(): void
    {
        $temuan = PemeriksaKlaim::tanpaData('Bahan drill premium, bergaransi.', []);

        $this->assertNotSame([], $temuan);
    }

    /**
     * Penjaga yang menandai semua hal jadi penjaga yang diabaikan. Nama
     * warna, jumlah varian, dan jam terbit bukan klaim produk.
     */
    public function test_keterangan_biasa_tidak_ditandai(): void
    {
        foreach ([
            'Tersedia 5 warna, ukuran S sampai XXL.',
            'Diterbitkan malam ini jam 19.00 WIB.',
            'Jersey silat untuk latihan harian. Tanya stok lewat DM.',
        ] as $teks) {
            $this->assertSame([], PemeriksaKlaim::tanpaData($teks, self::FAKTA), $teks);
        }
    }

    public function test_blok_fakta_kosong_menyuruh_menulis_tanpa_klaim(): void
    {
        $blok = AiProduct::blokFakta([]);

        $this->assertStringContainsString('KOSONG', $blok);
        $this->assertStringContainsString('tanpa', $blok);
    }

    public function test_blok_fakta_menulis_tiap_baris(): void
    {
        $blok = AiProduct::blokFakta(['Bahan drill', '', '  Tersedia 5 warna  ']);

        $this->assertStringContainsString('- Bahan drill', $blok);
        $this->assertStringContainsString('- Tersedia 5 warna', $blok);
        $this->assertStringNotContainsString("-  \n", $blok);
    }

    public function test_kedua_prompt_menyebut_aturan_fakta_produk(): void
    {
        foreach ([SkemaDesainer::systemPrompt(), SkemaPublisher::systemPrompt()] as $prompt) {
            $this->assertStringContainsString('FAKTA PRODUK', $prompt);
            $this->assertStringContainsString('tiga kali seminggu', $prompt);
        }
    }

    /**
     * Aturannya di bagian STATIS, daftar faktanya di bagian DINAMIS (D-064).
     * Kalau faktanya ikut ke `system_prompt`, satu fakta baru menghanguskan
     * context cache kedua karyawan.
     */
    public function test_daftar_fakta_masuk_bagian_dinamis_bukan_prompt_statis(): void
    {
        $this->assertStringNotContainsString('Bahan drill', SkemaPublisher::systemPrompt());
        $this->assertStringNotContainsString('Bahan drill', SkemaDesainer::systemPrompt());

        $produk = $this->produk(['Bahan drill, dijahit rangkap']);

        $this->assertStringContainsString('Bahan drill', $produk->untukPrompt());
        $this->assertStringContainsString(
            'Bahan drill',
            SkemaPublisher::isiPengguna('bahan apa saja', null, '', $produk)
        );
        $this->assertStringContainsString(
            'Bahan drill',
            SkemaDesainer::isiPengguna('buat kartu', null, '', $produk)
        );
    }

    /**
     * Tanpa produk, promptnya TIDAK hanya kehilangan fakta: ia harus
     * mengatakan bahwa produknya belum ditentukan. Prompt yang diam soal itu
     * membuat model mengisi kekosongannya sendiri — dan itu persis yang
     * terjadi pada konten #9, yang memutuskan sendiri bahwa produknya
     * "kartu".
     */
    public function test_tanpa_produk_prompt_menyatakan_belum_ditentukan(): void
    {
        foreach ([
            SkemaPublisher::isiPengguna('susun caption', null, '', null),
            SkemaDesainer::isiPengguna('buat kartu', null, '', null),
        ] as $isi) {
            $this->assertStringContainsString('BELUM DITENTUKAN', $isi);
            $this->assertStringContainsString('KOSONG', $isi);
        }
    }

    /**
     * Testimoni orang pertama: kelas klaim paling berat, karena yang
     * dipertaruhkan nama Bayu, bukan sifat barangnya. Kalimatnya diambil
     * dari keluaran NYATA konten #2.
     */
    public function test_testimoni_orang_pertama_ditandai(): void
    {
        $temuan = PemeriksaKlaim::tanpaData(
            'Jersey silat yang saya pakai sendiri buat latihan, jadi saya tahu rasanya. '
            .'Dipakai sendiri, bukan sekadar jualan.',
            self::FAKTA
        );

        $gabung = implode(' ', $temuan);

        $this->assertStringContainsString('saya pakai', $gabung);
        $this->assertStringContainsString('pakai sendiri', $gabung);
        $this->assertStringContainsString('saya tahu rasanya', $gabung);
        $this->assertStringContainsString('bukan sekadar jualan', $gabung);
    }

    /**
     * Janji LAYANAN bukan klaim pengalaman. Penjaga yang menandai "kami
     * bantu jawab" adalah penjaga yang akan diabaikan.
     */
    public function test_janji_layanan_tidak_ikut_ditandai(): void
    {
        foreach ([
            'Kami bantu jawab satu per satu.',
            'Tanya-tanya dulu boleh, saya jawab apa adanya.',
            'Silakan chat, nanti kami bantu pilih ukuran.',
        ] as $kalimat) {
            $this->assertSame([], PemeriksaKlaim::tanpaData($kalimat, self::FAKTA), $kalimat);
        }
    }

    public function test_kedua_prompt_melarang_testimoni_dan_menjual_kartu(): void
    {
        foreach ([SkemaDesainer::systemPrompt(), SkemaPublisher::systemPrompt()] as $prompt) {
            $this->assertStringContainsString('TESTIMONI', $prompt);
            $this->assertStringContainsString('saya pakai sendiri', $prompt);
            $this->assertStringContainsString('kartu', $prompt);
        }
    }

    /**
     * Serah terima Designer -> Publisher wajib membawa tiga hal: produk,
     * teks yang TERTULIS di kartu, dan id berkas gambarnya. Tanpa ketiganya
     * Publisher menulis caption untuk sesuatu yang tidak pernah ia lihat.
     */
    public function test_serah_terima_membawa_produk_teks_kartu_dan_berkas(): void
    {
        $produk = $this->produk([]);

        // Berkas sungguhan, karena `punyaGambar()` memang memeriksa disk:
        // baris `gambar_path` yang menunjuk ke berkas yang tidak ada BUKAN
        // paket siap posting, dan tes ini tidak boleh berpura-pura lolos.
        $png = storage_path('app/kantor-ai/uji-serah-terima-'.uniqid().'.png');
        @mkdir(dirname($png), 0777, true);
        file_put_contents($png, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/AF+zj0AAAAASUVORK5CYII='
        ));

        $konten = AiContent::create([
            'judul' => 'Kartu Jersey Silat',
            'konsep' => 'Sudut latihan',
            'product_id' => $produk->id,
            'html' => '<!DOCTYPE html><html><head><style>.a{color:#fff}</style></head>'
                .'<body><h1>Jersey Silat</h1><p>Tampil Gagah di Arena</p></body></html>',
            'gambar_path' => $png,
            'gambar_lebar' => 1080,
            'gambar_tinggi' => 1080,
            'status' => AiContent::STATUS_DRAF,
        ]);

        $blok = Katalog::blokDesain($konten);

        $this->assertStringContainsString('konten id: '.$konten->id, $blok);
        $this->assertStringContainsString(basename($png), $blok);
        $this->assertStringContainsString('1080x1080', $blok);
        $this->assertStringContainsString('Tampil Gagah di Arena', $blok);
        $this->assertStringNotContainsString('color:#fff', $blok);
        $this->assertStringContainsString('bukan barang yang dijual', $blok);

        @unlink($png);
    }

    /**
     * Dan kalau berkasnya memang tidak ada, serah terimanya berkata
     * "BELUM ADA" — bukan diam, dan bukan nama berkas yang menyesatkan.
     */
    public function test_serah_terima_mengaku_kalau_gambarnya_belum_ada(): void
    {
        $konten = AiContent::create([
            'judul' => 'Kartu tanpa gambar',
            'product_id' => $this->produk([])->id,
            'html' => '<!DOCTYPE html><html><body><h1>Jersey Silat</h1></body></html>',
            'gambar_path' => 'C:/tidak/ada/hilang.png',
            'status' => AiContent::STATUS_DRAF,
        ]);

        $this->assertStringContainsString('berkas gambar: BELUM ADA', Katalog::blokDesain($konten));
    }

    /** Produk dikenali dari alias di pesan Bayu, bukan ditebak. */
    public function test_produk_dikenali_dari_alias_di_pesan(): void
    {
        $produk = $this->produk([], ['kaos silat xyz']);

        $this->assertSame(
            $produk->id,
            Katalog::dariTeks('tolong buat kartu promo kaos silat xyz ukuran persegi')?->id
        );
    }

    public function test_publisher_menandai_klaim_per_platform(): void
    {
        $hasil = SkemaPublisher::periksa([
            'type' => 'konten',
            'title' => 'Jersey silat',
            'caption' => [
                'ig' => 'Warnanya tidak luntur, dijamin.',
                'fb' => 'Jersey silat untuk latihan. Tanya stok lewat DM.',
            ],
            'hashtag' => ['#jerseysilat'],
        ], self::FAKTA);

        $this->assertTrue($hasil['ok']);
        $this->assertArrayHasKey('ig', $hasil['klaim']);
        $this->assertArrayNotHasKey('fb', $hasil['klaim']);
    }

    public function test_publisher_tanpa_klaim_tidak_memberi_peringatan(): void
    {
        $hasil = SkemaPublisher::periksa([
            'type' => 'konten',
            'title' => 'Jersey silat',
            'caption' => ['ig' => 'Jersey silat untuk latihan. Tersedia 5 warna.'],
            'hashtag' => ['#jerseysilat'],
        ], self::FAKTA);

        $this->assertTrue($hasil['ok']);
        $this->assertSame([], $hasil['klaim']);
    }

    public function test_designer_menandai_klaim_di_teks_kartu(): void
    {
        $html = '<!DOCTYPE html><html><head><style>.a{color:#fff}</style></head>'
            .'<body><h1>Jersey Silat</h1><p>Warna tidak luntur</p></body></html>';

        $hasil = SkemaDesainer::periksa([
            'type' => 'desain',
            'title' => 'Kartu jersey',
            'ukuran' => 'persegi',
            'html' => $html,
        ], self::FAKTA);

        $this->assertTrue($hasil['ok']);
        $this->assertNotSame([], $hasil['klaim']);
        $this->assertStringContainsString('klaim tanpa data', implode(' ', $hasil['peringatan']));
    }

    /** Nama kelas CSS tidak boleh ikut terbaca sebagai kalimat kartu. */
    public function test_designer_tidak_membaca_css_sebagai_teks(): void
    {
        $html = '<!DOCTYPE html><html><head><style>.premium-100{color:#fff}</style></head>'
            .'<body><h1>Jersey Silat</h1></body></html>';

        $hasil = SkemaDesainer::periksa([
            'type' => 'desain',
            'title' => 'Kartu jersey',
            'ukuran' => 'persegi',
            'html' => $html,
        ], self::FAKTA);

        $this->assertSame([], $hasil['klaim']);
    }

    public function test_perintah_fakta_produk_menambah_lalu_menghapus(): void
    {
        $produk = $this->produk([]);

        $this->artisan('kantor-ai:fakta-produk', [
            'produk' => $produk->slug,
            '--tambah' => ['Bahan drill rangkap'],
        ])->assertSuccessful();

        $this->assertSame(['Bahan drill rangkap'], $produk->fresh()->faktaBersih());

        $this->artisan('kantor-ai:fakta-produk', [
            'produk' => $produk->slug,
            '--hapus' => ['1'],
        ])->assertSuccessful();

        $this->assertSame([], $produk->fresh()->faktaBersih());
    }

    /**
     * Satu brand + satu produk dengan nama unik, supaya tes tidak bergantung
     * pada isi katalog nyata. Brand-nya `is_active = false`: tes tidak boleh
     * mengubah brand mana yang aktif untuk karyawan sungguhan.
     *
     * @param  array<int, string>  $fakta
     * @param  array<int, string>  $alias
     */
    private function produk(array $fakta, array $alias = []): AiProduct
    {
        $unik = uniqid();

        $brand = AiBrand::create([
            'nama' => 'Uji brand '.$unik,
            'slug' => 'uji-brand-'.$unik,
            'gaya_bahasa' => 'Lugas, kalimat pendek.',
            'warna' => ['utama' => '#101010'],
            'larangan' => ['Mengarang harga.'],
            'is_active' => false,
        ]);

        return AiProduct::create([
            'brand_id' => $brand->id,
            'nama' => 'Uji produk '.$unik,
            'slug' => 'uji-produk-'.$unik,
            'fakta' => $fakta,
            'alias' => $alias,
            'is_active' => true,
        ]);
    }

    /**
     * Empat bot, empat token. Satu token bersama berarti tombol approval
     * Publisher mengirim callback ke webhook bot lain, dan verifikasi
     * secret-nya lolos untuk karyawan yang salah.
     */
    public function test_empat_karyawan_tidak_berbagi_satu_token(): void
    {
        $token = [];

        foreach (['sekretaris', 'ceo', 'designer', 'publisher'] as $kode) {
            $this->assertIsArray(config('kantor_ai.bot.'.$kode), "bot {$kode} belum terdaftar di config");

            $t = (string) config('kantor_ai.bot.'.$kode.'.token', '');

            if ($t !== '') {
                $this->assertNotContains($t, $token, "token bot {$kode} dipakai karyawan lain");
                $token[] = $t;
            }
        }
    }

    /**
     * Rantai cadangan tiga karyawan baru BERHENTI: kosong berarti diam,
     * bukan jatuh ke bot produksi (aturan keras #5, D-027).
     */
    public function test_bot_baru_tidak_punya_cadangan_ke_bot_produksi(): void
    {
        $produksi = (string) env('TELEGRAM_BOT_TOKEN', '');

        if ($produksi === '') {
            $this->markTestSkipped('TELEGRAM_BOT_TOKEN tidak diisi di mesin ini');
        }

        foreach (['ceo', 'designer', 'publisher'] as $kode) {
            $this->assertNotSame(
                $produksi,
                (string) config('kantor_ai.bot.'.$kode.'.token', ''),
                "bot {$kode} jatuh ke token bot PRODUKSI",
            );
        }
    }
}
