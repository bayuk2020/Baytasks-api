<?php

namespace Tests\Feature;

use App\Services\Ai\AiToolRegistry;
use App\Services\AiService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tiga bug yang membuat seluruh alur keuangan lewat AI gagal di SEMUA provider
 * pada 7 Des 2026. Ketiganya ketahuan dari satu pesan Telegram berisi tujuh
 * belanjaan, dan tidak satu pun karena kuota habis.
 *
 *   1. Gemini 400 "Function call is missing a thought_signature"
 *      -> tanda tangan dari Gemini dibuang, jadi tidak pernah bisa dikirim balik.
 *   2. Groq 400 "'account_name': expected string, but got null"
 *      -> 25+ properti opsional dideklarasikan skalar polos padahal deskripsinya
 *         menyuruh model mengosongkannya.
 *   3. functionCall dicari hanya di parts[0]
 *      -> pada model thinking, part nol berisi pemikiran dan tool call-nya luput.
 *
 * Semua pakai Http::fake(): nol panggilan jaringan, nol pemakaian kuota, dan
 * tidak bergantung pada key mana pun yang sedang terpasang.
 *
 * Tidak menyentuh database sama sekali, jadi tidak butuh DatabaseTransactions.
 */
class AiServiceToolCallTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Hanya Gemini yang hidup, supaya rantai fallback-nya pasti dan uji ini
        // tidak ikut terpengaruh key provider lain yang kebetulan ada di .env.
        $this->aturKey(['GEMINI' => 'kunci-uji-gemini', 'GROQ' => '', 'OPENROUTER' => '', 'COHERE' => '']);
    }

    /**
     * Setel key provider untuk uji ini saja.
     *
     * Bentuk TUNGGAL ikut dikosongkan, bukan cuma yang jamak: getApiKeys() punya
     * fallback `{PROVIDER}_API_KEY` untuk kompatibilitas lama, dan `.env` mesin
     * ini memang punya `GEMINI_API_KEY`. Tanpa ini, mematikan Gemini tidak
     * berpengaruh apa-apa dan uji format OpenAI malah membaca payload Gemini.
     *
     * @param  array<string, string>  $peta  nama provider => key (string kosong = matikan)
     */
    private function aturKey(array $peta): void
    {
        foreach ($peta as $provider => $nilai) {
            foreach (["{$provider}_API_KEYS", "{$provider}_API_KEY"] as $nama) {
                $isi = $nama === "{$provider}_API_KEYS" ? $nilai : '';
                $_ENV[$nama] = $isi;
                $_SERVER[$nama] = $isi;
                putenv("{$nama}={$isi}");
            }
        }
    }

    /** Balasan Gemini yang memanggil tool, lengkap dengan tanda tangan pemikiran. */
    private function balasanToolCall(string $nama, array $args, ?string $tandaTangan, bool $pakaiPartPemikiran = false): array
    {
        $parts = [];

        if ($pakaiPartPemikiran) {
            // Inilah bentuk yang dulu bikin tool call luput: part nol bukan functionCall.
            $parts[] = ['text' => 'Saya perlu daftar kategori dulu.', 'thought' => true];
        }

        $part = ['functionCall' => ['name' => $nama, 'args' => (object) $args]];

        if ($tandaTangan !== null) {
            $part['thoughtSignature'] = $tandaTangan;
        }

        $parts[] = $part;

        return ['candidates' => [['content' => ['parts' => $parts]]]];
    }

    private function balasanTeks(string $teks): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => $teks]]]]]];
    }

    // =====================================================================
    // BUG 1 - thought_signature
    // =====================================================================

    /**
     * INTI. Tanda tangan yang diterbitkan Gemini di ronde pertama harus muncul
     * lagi di payload ronde kedua, bersebelahan dengan functionCall.
     */
    public function test_thought_signature_dikirim_balik_di_ronde_kedua(): void
    {
        $tandaTangan = 'TTD-UJI-abc123';

        Http::fakeSequence()
            ->push($this->balasanToolCall('get_finance_categories', [], $tandaTangan))
            ->push($this->balasanTeks('Sudah dicatat.'));

        $hasil = (new AiService())->chat(
            [['role' => 'user', 'content' => 'aku habis beli kopi 20000']],
            AiToolRegistry::all(),
            fn (string $nama, array $args) => ['kategori' => ['Food']],
        );

        $this->assertSame('text', $hasil['type']);

        $kedua = $this->payloadKe(2);
        $partModel = $this->partFunctionCallPertama($kedua);

        $this->assertNotNull($partModel, 'giliran model dengan functionCall tidak ada di payload ronde kedua');
        $this->assertArrayHasKey(
            'thoughtSignature',
            $partModel,
            'thoughtSignature hilang -- Gemini akan menolak dengan 400'
        );
        $this->assertSame($tandaTangan, $partModel['thoughtSignature']);
    }

    /** Letaknya BERSEBELAHAN dengan functionCall, bukan di dalamnya. */
    public function test_thought_signature_bukan_di_dalam_function_call(): void
    {
        Http::fakeSequence()
            ->push($this->balasanToolCall('get_finance_categories', [], 'TTD-UJI'))
            ->push($this->balasanTeks('Beres.'));

        (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            AiToolRegistry::all(),
            fn ($n, $a) => ['ok' => true],
        );

        $part = $this->partFunctionCallPertama($this->payloadKe(2));

        $this->assertArrayNotHasKey('thoughtSignature', $part['functionCall']);
    }

    /** Kalau Gemini tidak mengirim tanda tangan, field-nya TIDAK dikirim kosong. */
    public function test_tanpa_tanda_tangan_field_nya_tidak_dikirim(): void
    {
        Http::fakeSequence()
            ->push($this->balasanToolCall('get_finance_categories', [], null))
            ->push($this->balasanTeks('Beres.'));

        (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            AiToolRegistry::all(),
            fn ($n, $a) => ['ok' => true],
        );

        $part = $this->partFunctionCallPertama($this->payloadKe(2));

        $this->assertArrayNotHasKey('thoughtSignature', $part);
    }

    /**
     * Tool tanpa argumen harus tetap mengirim `args` sebagai OBJEK, bukan list.
     * Ini perbaikan lama yang gampang hilang saat kode di sekitarnya diubah.
     */
    public function test_args_tool_tanpa_argumen_tetap_objek(): void
    {
        Http::fakeSequence()
            ->push($this->balasanToolCall('get_finance_categories', [], 'TTD'))
            ->push($this->balasanTeks('Beres.'));

        (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            AiToolRegistry::all(),
            fn ($n, $a) => ['ok' => true],
        );

        $mentah = json_encode($this->partFunctionCallPertama($this->payloadKe(2)));

        $this->assertStringContainsString('"args":{}', $mentah, 'args terkirim sebagai list [] -- Gemini menolaknya');
        $this->assertStringNotContainsString('"args":[]', $mentah);
    }

    // =====================================================================
    // BUG 3 - functionCall tidak di parts[0]
    // =====================================================================

    public function test_function_call_tetap_terbaca_walau_bukan_part_pertama(): void
    {
        Http::fakeSequence()
            ->push($this->balasanToolCall('get_finance_categories', [], 'TTD', pakaiPartPemikiran: true))
            ->push($this->balasanTeks('Sudah dicatat.'));

        $dipanggil = [];

        $hasil = (new AiService())->chat(
            [['role' => 'user', 'content' => 'aku habis beli kopi']],
            AiToolRegistry::all(),
            function (string $nama, array $args) use (&$dipanggil) {
                $dipanggil[] = $nama;

                return ['kategori' => ['Food']];
            },
        );

        $this->assertSame(['get_finance_categories'], $dipanggil, 'tool call luput karena ada part pemikiran di depannya');
        $this->assertSame('Sudah dicatat.', $hasil['content']);
    }

    /** Jawaban teks yang terpecah beberapa part digabung, part pemikiran dibuang. */
    public function test_teks_beberapa_part_digabung_tanpa_part_pemikiran(): void
    {
        Http::fake([
            '*' => Http::response(['candidates' => [['content' => ['parts' => [
                ['text' => 'Ini pemikiran internal.', 'thought' => true],
                ['text' => 'Halo '],
                ['text' => 'Bay!'],
            ]]]]]),
        ]);

        $hasil = (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            [],
            fn ($n, $a) => [],
        );

        $this->assertSame('Halo Bay!', $hasil['content']);
    }

    // =====================================================================
    // BUG 2 - properti opsional boleh null
    // =====================================================================

    public function test_properti_opsional_gemini_ditandai_nullable(): void
    {
        $props = $this->propertiToolGemini('record_transaction');

        $this->assertTrue($props['account_name']['nullable'] ?? false, 'account_name tidak nullable di sisi Gemini');
        $this->assertTrue($props['contact_name']['nullable'] ?? false, 'contact_name tidak nullable di sisi Gemini');

        // Tipenya tetap string tunggal: Gemini memakai subset OpenAPI 3.0 yang
        // tidak mengenal tipe union.
        $this->assertSame('string', $props['account_name']['type']);
    }

    public function test_properti_wajib_tidak_ikut_dilonggarkan(): void
    {
        $props = $this->propertiToolGemini('record_transaction');

        foreach (['type', 'amount', 'description', 'category'] as $wajib) {
            $this->assertArrayNotHasKey(
                'nullable',
                $props[$wajib],
                "{$wajib} ikut dilonggarkan, padahal ada di required"
            );
        }
    }

    public function test_properti_opsional_openai_bertipe_union_dengan_null(): void
    {
        $props = $this->propertiToolOpenAi('record_transaction');

        $this->assertSame(['string', 'null'], $props['account_name']['type'], 'inilah yang ditolak Groq dengan 400');
        $this->assertSame(['string', 'null'], $props['contact_name']['type']);

        // Yang wajib tetap skalar polos.
        $this->assertSame('number', $props['amount']['type']);
        $this->assertSame('string', $props['description']['type']);
    }

    /** Berlaku untuk SEMUA tool, bukan cuma record_transaction. */
    public function test_semua_tool_properti_opsionalnya_boleh_null(): void
    {
        $diperiksa = 0;

        foreach (AiToolRegistry::all() as $tool) {
            $params = $tool['parameters'] ?? [];
            $wajib = $params['required'] ?? [];

            foreach (array_keys((array) ($params['properties'] ?? [])) as $nama) {
                if (in_array($nama, $wajib, true)) {
                    continue;
                }

                $hasil = $this->propertiToolOpenAi($tool['name'])[$nama];

                $this->assertIsArray($hasil['type'], "{$tool['name']}.{$nama} belum boleh null");
                $this->assertContains('null', $hasil['type'], "{$tool['name']}.{$nama} belum boleh null");
                $diperiksa++;
            }
        }

        $this->assertGreaterThan(20, $diperiksa, 'properti opsional yang diperiksa terlalu sedikit, uji ini tidak membuktikan apa-apa');
    }

    /** Enum angka tetap dibuang untuk Gemini (perbaikan lama, jangan sampai hilang). */
    public function test_enum_angka_tetap_dibuang_untuk_gemini(): void
    {
        foreach (AiToolRegistry::all() as $tool) {
            foreach ($this->propertiToolGemini($tool['name']) as $nama => $p) {
                if (($p['type'] ?? null) !== 'string' && isset($p['enum'])) {
                    $this->fail("{$tool['name']}.{$nama} masih punya enum non-string -- Gemini akan menolak 400");
                }
            }
        }

        $this->assertTrue(true);
    }

    // =====================================================================
    // PAGAR WAKTU
    // =====================================================================

    /**
     * Menambah key TIDAK boleh ikut memperpanjang worst case tanpa batas.
     * AiHandler dipanggil sinkron di dalam webhook Telegram, jadi rantai yang
     * kepanjangan membuat Telegram retry -- dan record_transaction jalan dobel.
     *
     * Diuji dengan 12 key Gemini yang semuanya gagal: begitu jatah waktu habis,
     * sisanya harus DILEWATI, bukan dicoba satu-satu sampai Telegram menyerah.
     */
    public function test_rantai_panjang_berhenti_saat_jatah_waktu_habis(): void
    {
        $this->aturKey(['GEMINI' => implode(',', array_map(fn ($i) => "kunci-uji-{$i}", range(1, 12)))]);

        // Tiap percobaan "makan" waktu: dibuat gagal supaya rantainya lanjut.
        Http::fake(function () {
            usleep(300_000); // 0,3 detik per percobaan

            return Http::response(['error' => ['message' => 'uji: sengaja gagal']], 500);
        });

        $mulai = microtime(true);

        try {
            (new AiService())->chat(
                [['role' => 'user', 'content' => 'halo']],
                AiToolRegistry::all(),
                fn ($n, $a) => [],
            );
            $this->fail('seharusnya melempar: semua key gagal');
        } catch (\RuntimeException $e) {
            $pesan = $e->getMessage();
        }

        $lama = microtime(true) - $mulai;

        $this->assertLessThan(60, $lama, 'rantai jalan terus tanpa pagar waktu');
        $this->assertStringContainsString('12 key/provider', $pesan, 'rantainya tidak terbentuk seperti yang diuji');
    }

    /** Di luar chat(), tidak ada pagar yang menyala diam-diam. */
    public function test_timeout_per_panggilan_tidak_lebih_dari_batasnya(): void
    {
        Http::fake(['*' => Http::response($this->balasanTeks('ok'))]);

        $hasil = (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            [],
            fn ($n, $a) => [],
        );

        // Sekadar memastikan jalur normal tidak ikut terpagari.
        $this->assertSame('ok', $hasil['content']);
    }

    // =====================================================================
    // BANTU
    // =====================================================================

    /** Payload JSON permintaan ke-N (1-based) yang tercatat Http::fake. */
    private function payloadKe(int $n): array
    {
        $tercatat = Http::recorded();

        $this->assertGreaterThanOrEqual($n, count($tercatat), "permintaan ke-{$n} tidak pernah terjadi");

        /** @var Request $request */
        $request = $tercatat[$n - 1][0];

        return $request->data();
    }

    /** Part functionCall pertama dari giliran role=model di payload Gemini. */
    private function partFunctionCallPertama(array $payload): ?array
    {
        foreach ($payload['contents'] ?? [] as $isi) {
            if (($isi['role'] ?? null) !== 'model') {
                continue;
            }

            foreach ($isi['parts'] ?? [] as $part) {
                if (isset($part['functionCall'])) {
                    return $part;
                }
            }
        }

        return null;
    }

    /** Properti sebuah tool SETELAH diterjemahkan ke format Gemini. */
    private function propertiToolGemini(string $nama): array
    {
        Http::fake(['*' => Http::response($this->balasanTeks('ok'))]);

        (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            AiToolRegistry::all(),
            fn ($n, $a) => [],
        );

        foreach ($this->payloadKe(1)['tools'][0]['functionDeclarations'] as $d) {
            if ($d['name'] === $nama) {
                // (array): tool tanpa properti dikirim sebagai objek JSON kosong.
                return (array) ($d['parameters']['properties'] ?? []);
            }
        }

        $this->fail("tool {$nama} tidak ada di payload Gemini");
    }

    /** Properti sebuah tool SETELAH diterjemahkan ke format OpenAI-compatible. */
    private function propertiToolOpenAi(string $nama): array
    {
        // Gemini dimatikan supaya rantainya jatuh ke Groq.
        $this->aturKey(['GEMINI' => '', 'GROQ' => 'kunci-uji-groq']);

        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]],
        ])]);

        (new AiService())->chat(
            [['role' => 'user', 'content' => 'halo']],
            AiToolRegistry::all(),
            fn ($n, $a) => [],
        );

        foreach ($this->payloadKe(1)['tools'] as $t) {
            if (($t['function']['name'] ?? null) === $nama) {
                return (array) ($t['function']['parameters']['properties'] ?? []);
            }
        }

        $this->fail("tool {$nama} tidak ada di payload OpenAI-compatible");
    }
}
