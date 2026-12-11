<?php

namespace Tests\Feature;

use App\Models\AiBrandKit;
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
        $blok = AiBrandKit::blokFakta([]);

        $this->assertStringContainsString('KOSONG', $blok);
        $this->assertStringContainsString('tanpa', $blok);
    }

    public function test_blok_fakta_menulis_tiap_baris(): void
    {
        $blok = AiBrandKit::blokFakta(['Bahan drill', '', '  Tersedia 5 warna  ']);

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

        $kit = AiBrandKit::create([
            'nama' => 'Uji fakta '.uniqid(),
            'warna' => ['utama' => '#101010'],
            'fakta' => ['Bahan drill, dijahit rangkap'],
            'is_active' => true,
        ]);

        $this->assertStringContainsString('Bahan drill', $kit->untukPrompt());
        $this->assertStringContainsString('FAKTA PRODUK', SkemaPublisher::isiPengguna('bahan apa saja'));
        $this->assertStringContainsString('FAKTA PRODUK', SkemaDesainer::isiPengguna('buat kartu'));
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
        $kit = AiBrandKit::create([
            'nama' => 'Uji perintah '.uniqid(),
            'fakta' => [],
            'is_active' => true,
        ]);

        $this->artisan('kantor-ai:fakta-produk', ['--tambah' => ['Bahan drill rangkap']])
            ->assertSuccessful();

        $this->assertSame(['Bahan drill rangkap'], $kit->fresh()->faktaBersih());

        $this->artisan('kantor-ai:fakta-produk', ['--hapus' => ['1']])
            ->assertSuccessful();

        $this->assertSame([], $kit->fresh()->faktaBersih());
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
