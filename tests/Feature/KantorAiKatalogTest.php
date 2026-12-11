<?php

namespace Tests\Feature;

use App\Models\AiBrand;
use App\Models\AiContent;
use App\Models\AiEmployee;
use App\Models\AiNote;
use App\Models\AiProduct;
use App\Services\KantorAi\Ingatan;
use App\Services\KantorAi\JagaN8n;
use App\Services\KantorAi\Katalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Katalog dua tingkat, penjaga workflow, dan alasan penolakan (D-072).
 *
 * Tiga hal berbeda di satu berkas karena ketiganya lahir dari satu sebab:
 * sistem yang menebak ketika datanya tidak ada. Katalog membuat tebakan
 * produk mustahil, penjaga membuat n8n mati tidak lagi senyap, dan catatan
 * wajib membuat alasan penolakan Bayu tidak hilang di job berikutnya.
 */
class KantorAiKatalogTest extends TestCase
{
    use DatabaseTransactions;

    // --- Katalog ------------------------------------------------------

    /**
     * Fakta HANYA ada di produk. Brand tidak boleh punya tempat untuk
     * menyimpannya — itu persis sebab klaim karangan di FASE 4: brand kit
     * punya kolom `catatan` bebas, dan seeder menulis "bahan adem, warna
     * tidak cepat turun" ke sana.
     */
    public function test_brand_tidak_punya_tempat_untuk_fakta_produk(): void
    {
        $this->assertNotContains('fakta', (new AiBrand)->getFillable());
        $this->assertContains('fakta', (new AiProduct)->getFillable());
    }

    /**
     * `product_id` HARUS bisa diisi lewat create()/update().
     *
     * Tes ini ada karena kegagalan nyata, bukan karena kelengkapan: kolomnya
     * sudah dibuat migrasi dan `Gerbang::keluarDesain` sudah mengirimkannya,
     * tapi `product_id` tidak ada di `$fillable` AiContent — jadi Eloquent
     * membuangnya DIAM-DIAM dan konten #27 lahir dengan product_id NULL
     * walaupun produknya ditentukan dengan benar. Tidak ada satu pun error.
     */
    public function test_product_id_benar_benar_tersimpan_di_konten_dan_tujuan(): void
    {
        $produk = $this->produkUji();

        $konten = AiContent::create([
            'judul' => 'Uji fillable '.uniqid(),
            'product_id' => $produk->id,
            'status' => AiContent::STATUS_DRAF,
        ]);

        $this->assertSame($produk->id, (int) $konten->fresh()->product_id);

        $konten->update(['product_id' => null]);
        $this->assertNull($konten->fresh()->product_id);

        $this->assertContains('product_id', (new AiContent)->getFillable());
        $this->assertContains('product_id', (new \App\Models\AiGoal)->getFillable());
    }

    public function test_prompt_brand_memuat_gaya_dan_larangan_tanpa_klaim(): void
    {
        $brand = AiBrand::create([
            'nama' => 'Uji brand '.uniqid(),
            'slug' => 'uji-brand-'.uniqid(),
            'gaya_bahasa' => 'Kalimat pendek, tanpa huruf besar semua.',
            'warna' => ['utama' => '#0F172A'],
            'font' => 'Inter',
            'larangan' => ['Mengarang harga.', 'Menjual kartunya.'],
            'is_active' => false,
        ]);

        $blok = $brand->untukPrompt();

        $this->assertStringContainsString('Kalimat pendek', $blok);
        $this->assertStringContainsString('#0F172A', $blok);
        $this->assertStringContainsString('Mengarang harga.', $blok);
        $this->assertStringContainsString('JANGAN', $blok);
    }

    /** Alias terpanjang menang, supaya "kaos silat anak" tidak kalah oleh "kaos silat". */
    public function test_alias_terpanjang_yang_menang(): void
    {
        $unik = uniqid();

        $brand = AiBrand::create([
            'nama' => 'Uji brand '.$unik,
            'slug' => 'uji-brand-'.$unik,
            'is_active' => false,
        ]);

        $pendek = AiProduct::create([
            'brand_id' => $brand->id, 'nama' => 'Pendek '.$unik,
            'slug' => 'pendek-'.$unik, 'fakta' => [],
            'alias' => ['kaos silat zzz'], 'is_active' => true,
        ]);

        $panjang = AiProduct::create([
            'brand_id' => $brand->id, 'nama' => 'Panjang '.$unik,
            'slug' => 'panjang-'.$unik, 'fakta' => [],
            'alias' => ['kaos silat zzz anak'], 'is_active' => true,
        ]);

        $this->assertSame($panjang->id, Katalog::dariTeks('buat promo kaos silat zzz anak')?->id);
        $this->assertSame($pendek->id, Katalog::dariTeks('buat promo kaos silat zzz dewasa')?->id);
    }

    public function test_produk_nonaktif_tidak_pernah_terpilih(): void
    {
        $unik = uniqid();

        $brand = AiBrand::create([
            'nama' => 'Uji brand '.$unik, 'slug' => 'uji-brand-'.$unik, 'is_active' => false,
        ]);

        AiProduct::create([
            'brand_id' => $brand->id, 'nama' => 'Arsip '.$unik, 'slug' => 'arsip-'.$unik,
            'fakta' => ['Bahan drill'], 'alias' => ['produk arsip '.$unik], 'is_active' => false,
        ]);

        $this->assertNull(Katalog::dariTeks('buat promo produk arsip '.$unik));
    }

    /** Brand + produk dengan nama unik, aktif, tanpa fakta. */
    private function produkUji(): AiProduct
    {
        $unik = uniqid();

        $brand = AiBrand::create([
            'nama' => 'Uji brand '.$unik,
            'slug' => 'uji-brand-'.$unik,
            'is_active' => false,
        ]);

        return AiProduct::create([
            'brand_id' => $brand->id,
            'nama' => 'Uji produk '.$unik,
            'slug' => 'uji-produk-'.$unik,
            'fakta' => [],
            'is_active' => true,
        ]);
    }

    // --- API katalog --------------------------------------------------

    public function test_api_katalog_membaca_lalu_menulis_fakta(): void
    {
        $unik = uniqid();

        $brand = AiBrand::create([
            'nama' => 'Uji api '.$unik, 'slug' => 'uji-api-'.$unik, 'is_active' => true,
        ]);

        $produk = AiProduct::create([
            'brand_id' => $brand->id, 'nama' => 'Produk api '.$unik,
            'slug' => 'produk-api-'.$unik, 'fakta' => [], 'is_active' => true,
        ]);

        $this->getJson('/api/kantor-ai/katalog')
            ->assertSuccessful()
            ->assertJsonStructure(['brands' => [['id', 'nama', 'produk']]]);

        $this->putJson('/api/kantor-ai/katalog/produk/'.$produk->id, [
            'fakta' => ['Bahan drill, dijahit rangkap', '  ', 'Ukuran S sampai XXL'],
            'harga' => 'Rp 150.000',
        ])->assertSuccessful();

        $this->assertSame(
            ['Bahan drill, dijahit rangkap', 'Ukuran S sampai XXL'],
            $produk->fresh()->faktaBersih()
        );
        $this->assertSame('Rp 150.000', $produk->fresh()->harga);
    }

    /** Arsip = nonaktif, BUKAN hapus: `ai_contents.product_id` menunjuk ke sini. */
    public function test_api_arsip_menonaktifkan_bukan_menghapus(): void
    {
        $unik = uniqid();

        $brand = AiBrand::create([
            'nama' => 'Uji arsip '.$unik, 'slug' => 'uji-arsip-'.$unik, 'is_active' => true,
        ]);

        $produk = AiProduct::create([
            'brand_id' => $brand->id, 'nama' => 'Produk arsip '.$unik,
            'slug' => 'produk-arsip-'.$unik, 'fakta' => [], 'is_active' => true,
        ]);

        $this->postJson('/api/kantor-ai/katalog/produk/'.$produk->id.'/arsip')->assertSuccessful();

        $this->assertNotNull(AiProduct::find($produk->id));
        $this->assertFalse((bool) $produk->fresh()->is_active);
    }

    // --- Penjaga n8n --------------------------------------------------

    /**
     * Webhook n8n yang AKTIF menjawab GET dengan 404 + "not registered for
     * GET requests". Yang mati menjawab 404 juga, dengan kalimat lain.
     * Membaca kode statusnya saja berarti penjaga ini selalu melihat mati.
     */
    public function test_penjaga_melihat_webhook_aktif_sebagai_hidup(): void
    {
        // Satu `Http::fake` per tes. Panggilan kedua di tes yang sama TIDAK
        // menggantikan stub pertama, ia menumpuk di belakangnya, dan stub
        // pertama tetap yang menjawab — terukur saat tes ini ditulis.
        Http::fake(['*' => Http::response(
            '{"message":"This webhook is not registered for GET requests. '
            .'Did you mean to make a POST request?"}',
            404
        )]);

        $this->assertSame('hidup', app(JagaN8n::class)->periksa([
            'id' => 'x', 'nama' => 'uji', 'url' => 'http://127.0.0.1:5678/webhook/uji', 'cara' => 'daftar',
        ])['keadaan']);
    }

    public function test_penjaga_melihat_webhook_tak_terdaftar_sebagai_mati(): void
    {
        Http::fake(['*' => Http::response(
            '{"message":"The requested webhook \"GET uji\" is not registered.",'
            .'"hint":"Click the \'Execute workflow\' button"}',
            404
        )]);

        $this->assertSame('mati', app(JagaN8n::class)->periksa([
            'id' => 'x', 'nama' => 'uji', 'url' => 'http://127.0.0.1:5678/webhook/uji', 'cara' => 'daftar',
        ])['keadaan']);
    }

    /** Cara `post` membuktikan rantai penuh: n8n -> Laravel -> jawaban 200. */
    public function test_penjaga_cara_post_menerima_dua_ratus(): void
    {
        Http::fake(['*' => Http::response('{"ok":true}', 200)]);

        $this->assertSame('hidup', app(JagaN8n::class)->periksa([
            'id' => 'x', 'nama' => 'uji', 'url' => 'http://127.0.0.1:5678/webhook/tg', 'cara' => 'post',
        ])['keadaan']);
    }

    /**
     * Dan menolak apa pun yang bukan 200 — termasuk 404 yang justru berarti
     * "hidup" kalau diperiksa lewat GET. Dua cara, dua arti.
     */
    public function test_penjaga_cara_post_menolak_selain_dua_ratus(): void
    {
        Http::fake(['*' => Http::response(
            '{"message":"This webhook is not registered for GET requests."}', 404
        )]);

        $this->assertSame('mati', app(JagaN8n::class)->periksa([
            'id' => 'x', 'nama' => 'uji', 'url' => 'http://127.0.0.1:5678/webhook/tg', 'cara' => 'post',
        ])['keadaan']);
    }

    /** n8n tidak menyala sama sekali bukan "mati", tapi "tak-terhubung". */
    public function test_penjaga_memisahkan_tak_terhubung_dari_mati(): void
    {
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });

        $hasil = app(JagaN8n::class)->periksa([
            'id' => 'x', 'nama' => 'uji', 'url' => 'http://127.0.0.1:5678/webhook/uji', 'cara' => 'daftar',
        ]);

        $this->assertSame('tak-terhubung', $hasil['keadaan']);
    }

    /**
     * Tanpa kunci API, flag tersimpan TIDAK BOLEH dibaca sebagai false.
     * "Tidak tahu" yang dibaca sebagai "mati" berarti penjaga mengaktifkan
     * ulang kedua workflow setiap lima menit, selamanya.
     */
    public function test_flag_tersimpan_tanpa_kunci_adalah_tidak_tahu(): void
    {
        $this->assertNull(app(JagaN8n::class)->flagTersimpan('abc', [
            'api_base' => 'http://127.0.0.1:5678/api/v1', 'api_key' => '',
        ]));
    }

    public function test_perintah_penjaga_jalan_tanpa_meledak(): void
    {
        Http::fake(['*' => Http::response(
            '{"message":"This webhook is not registered for GET requests."}', 404
        )]);

        $this->artisan('kantor-ai:jaga-n8n')->assertSuccessful();
    }

    // --- Alasan penolakan jadi catatan wajib --------------------------

    /**
     * Alasan penolakan Bayu adalah satu-satunya catatan yang tidak boleh
     * kalah peringkat. Catatan biasa diambil berdasarkan kemiripan kata
     * dengan pesan baru; alasan "jangan jual kartunya" tidak mirip dengan
     * "buat kartu promo", jadi tanpa jalur wajib justru hilang tepat di
     * job yang paling membutuhkannya.
     */
    public function test_catatan_wajib_selalu_terbaca_walau_tidak_mirip(): void
    {
        $karyawan = AiEmployee::where('code', 'designer')->firstOrFail();

        $catatan = AiNote::create([
            'employee_id' => $karyawan->id,
            'judul' => 'Alasan tolak '.uniqid(),
            'isi' => 'Alasan tolak: jangan pernah menjual kartunya, yang dijual jerseynya.',
            'sumber' => AiNote::SUMBER_BAYU,
            'bobot' => AiNote::BOBOT_WAJIB,
        ]);

        // `catatanRelevan` mengembalikan daftar AiNote, bukan teks: yang
        // menyusunnya jadi prompt adalah pemanggilnya.
        $terbaca = collect(app(Ingatan::class)->catatanRelevan(
            $karyawan,
            'tolong hitung ongkos kirim ke Medan'
        ))->map(fn ($n) => (string) $n->judul.' '.(string) $n->isi)->implode("\n");

        $this->assertStringContainsString('menjual kartunya', $terbaca);

        $catatan->delete();
    }

    /**
     * Hanya catatan dari BAYU yang boleh berbobot wajib. Catatan yang lahir
     * dari kesimpulan model tidak boleh memberi dirinya sendiri hak "selalu
     * ikut dibaca" di semua job berikutnya.
     */
    public function test_catatan_dari_karyawan_tidak_bisa_minta_bobot_wajib(): void
    {
        $karyawan = AiEmployee::where('code', 'designer')->firstOrFail();

        $hasil = app(Ingatan::class)->tulisCatatan(
            $karyawan,
            'Catatan model '.uniqid(),
            'Isi catatan yang ditulis karyawan sendiri.',
            AiNote::SUMBER_KARYAWAN,
            AiNote::BOBOT_WAJIB
        );

        $this->assertTrue($hasil['ok'], (string) ($hasil['alasan'] ?? ''));
        $this->assertLessThan(AiNote::BOBOT_WAJIB, (int) $hasil['note']->bobot);

        $hasil['note']->delete();
    }

    /** Dan catatan dari Bayu memang boleh. */
    public function test_catatan_dari_bayu_boleh_berbobot_wajib(): void
    {
        $karyawan = AiEmployee::where('code', 'designer')->firstOrFail();

        $hasil = app(Ingatan::class)->tulisCatatan(
            $karyawan,
            'Alasan tolak '.uniqid(),
            'Jangan pernah menulis caption yang menjual kartunya.',
            AiNote::SUMBER_BAYU,
            AiNote::BOBOT_WAJIB
        );

        $this->assertTrue($hasil['ok'], (string) ($hasil['alasan'] ?? ''));
        $this->assertSame(AiNote::BOBOT_WAJIB, (int) $hasil['note']->bobot);

        $hasil['note']->delete();
    }
}
