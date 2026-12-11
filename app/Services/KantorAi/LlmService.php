<?php

namespace App\Services\KantorAi;

use App\Models\AiEmployee;
use Illuminate\Support\Facades\Log;

/**
 * Otak bersama Kantor AI: satu panggilan LLM dengan rantai fallback, mode
 * JSON, thinking, batas waktu, dan pencatatan token serta biaya.
 *
 * Kenapa kelas baru, bukan menumpang AiService: AiService dibangun untuk
 * function calling AI lama BayTasks (chat + tools + eksekusi rekursif), model
 * dan rantainya const di dalam kelas, dan kuncinya diambil per provider tanpa
 * konsep karyawan. Yang dibutuhkan di sini kebalikannya: SATU panggilan, mode
 * JSON dengan schema, dan model/rantai/thinking/batas waktu yang dibaca per
 * karyawan dari `ai_employees`. Menambal keduanya ke satu kelas akan membuat
 * perubahan untuk Kantor AI bisa mematahkan AI lama yang sudah jalan, dan itu
 * yang dilarang sejak awal.
 *
 * Yang DIAMBIL dari AiService, karena sudah terbukti: pola rotasi key,
 * pagar waktu total (bukan cuma per panggilan), dan kebiasaan tidak pernah
 * menebak nama model dari ingatan.
 *
 * Susunan prompt untuk context caching (perintah induk): bagian statis
 * (`system_prompt`) dikirim UTUH dan identik sebagai pesan system di setiap
 * panggilan, bagian dinamis (waktu, pesan) selalu di bawah sebagai pesan
 * user. Terukur: 89% token masuk `deepseek-flash` mendarat sebagai cache hit
 * tanpa pengaturan tambahan apa pun, dan satu cache hit 50x lebih murah
 * daripada miss.
 */
class LlmService
{
    /** Batas waktu absolut panggilan yang sedang jalan (epoch float). */
    private ?float $deadline = null;

    public function __construct(
        private BiayaLlm $biaya,
        private BudgetLlm $budget,
    ) {}

    /**
     * @param  array|null  $skemaGemini  schema bentuk Gemini; provider lain hanya dapat json_object
     * @param  string|null  $modelPaksa  menimpa seluruh rantai; untuk eval dan uji
     * @param  string|null  $petunjukUlang  kalimat koreksi untuk percobaan kedua
     * @return array{ok: bool, json: ?array, mentah: string, model: string, provider: string, tok: array, biaya: float, tarif: string, ms: int, percobaan: int, jejak: array, error: string}
     */
    public function jalankan(
        AiEmployee $karyawan,
        string $isiPengguna,
        ?array $skemaGemini = null,
        ?string $modelPaksa = null,
        ?string $petunjukUlang = null,
    ): array {
        $set = (array) ($karyawan->model_settings ?? []);

        $batasTotal = (int) ($set['batas_total'] ?? config('kantor_ai.batas.total', 45));
        $batasPanggilan = (int) ($set['batas_panggilan'] ?? config('kantor_ai.batas.panggilan', 20));
        $thinking = (bool) ($set['thinking'] ?? false);

        // Batas token KELUAR, per karyawan. Dulu 1024 untuk semua, dan itu
        // memotong jawaban Designer di tengah CSS: terukur, jawaban berhenti
        // di 2.642 karakter tanpa penutup, jadi JSON-nya tidak bisa diurai
        // dan pekerjaan yang sudah dibayar hilang. Sekretaris tetap 1024
        // (jawabannya satu baris), Designer 4096.
        $this->batasKeluar = max(256, (int) ($set['batas_keluar'] ?? 1024));
        $suhu = array_key_exists('temperature', $set) ? (float) $set['temperature'] : 0.0;

        $this->deadline = microtime(true) + $batasTotal;

        $budgetHabis = $this->budget->habis();

        if ($budgetHabis) {
            $this->budget->beriTahuSekali();
        }

        $rantai = $this->rantai($karyawan, $modelPaksa, $budgetHabis);

        if ($rantai === []) {
            return $this->gagal('rantai model kosong', []);
        }

        $sistem = (string) $karyawan->system_prompt;

        if ($petunjukUlang !== null && $petunjukUlang !== '') {
            // Petunjuk koreksi ditempel ke bagian DINAMIS, bukan ke
            // system_prompt. Kalau ditempel ke bagian statis, prompt jadi
            // berbeda dan seluruh cache prefix-nya hangus justru di panggilan
            // yang kedua -- panggilan yang paling butuh murah.
            $isiPengguna .= "\n\nPERBAIKI: ".$petunjukUlang;
        }

        $jejak = [];
        $percobaan = 0;

        foreach ($rantai as [$model, $provider]) {
            $cfg = (array) config('kantor_ai.provider.'.$provider, []);

            if ($cfg === []) {
                $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'provider tidak dikenal'];

                continue;
            }

            $keys = $this->kunci($cfg);

            if ($keys === []) {
                $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'key kosong'];

                continue;
            }

            // Maksimal dua key per entri rantai. Bukan semua key: dengan
            // anggaran total 45 detik, mencoba key ketiga lebih sering
            // menghabiskan jatah waktu daripada menyelamatkan panggilan --
            // provider yang menolak key pertama DAN kedua biasanya sedang
            // mati, bukan sedang sibuk.
            foreach (array_slice($keys, 0, 2) as $i => $key) {
                if ($this->sisaWaktu() < 3) {
                    $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'waktu total habis'];

                    return $this->gagal('waktu total habis sebelum ada provider yang menjawab', $jejak, $percobaan);
                }

                $percobaan++;

                $r = $cfg['api'] === 'gemini'
                    ? $this->panggilGemini($cfg, $key, $model, $sistem, $isiPengguna, $skemaGemini, $suhu, $batasPanggilan)
                    : $this->panggilOpenAi($cfg, $key, $model, $sistem, $isiPengguna, $suhu, $batasPanggilan, $thinking);

                $jejak[] = [
                    'model' => $model,
                    'provider' => $provider,
                    'key' => $i + 1,
                    'http' => $r['http'],
                    'ms' => $r['ms'],
                    'error' => $r['error'],
                ];

                if (! $r['ok']) {
                    continue;
                }

                $peak = $this->biaya->peak();

                return [
                    'ok' => true,
                    'json' => $r['json'],
                    'mentah' => $r['mentah'],
                    'model' => $model,
                    'provider' => $provider,
                    'tok' => $r['tok'],
                    'biaya' => $this->biaya->hitung($model, $r['tok'], $peak),
                    'tarif' => $peak ? 'peak' : 'off-peak',
                    'ms' => $r['ms'],
                    'percobaan' => $percobaan,
                    'jejak' => $jejak,
                    'error' => '',
                ];
            }
        }

        return $this->gagal('seluruh rantai provider gagal', $jejak, $percobaan);
    }

    /**
     * Panggilan BERGILIRAN dengan tools, untuk CEO (FASE 3).
     *
     * Bedanya dengan `jalankan()`: di sini model boleh memanggil tool baca
     * lebih dulu, hasilnya dikembalikan, lalu model menjawab. Satu "giliran"
     * = satu permintaan HTTP; `$maksTool` membatasi berapa kali tool boleh
     * dipanggil dalam satu panggilan supaya tidak ada lingkaran tak habis.
     *
     * Dua hal yang diukur dulu, bukan ditebak (uji 9 Des 2026, D-069):
     *
     * - `reasoning_content` DIKIRIM BALIK di tiap pesan assistant. Dokumentasi
     *   DeepSeek menyebut itu WAJIB untuk permintaan yang membawa `tools`, dan
     *   400 kalau tidak. Pengukuran hari ini sebetulnya 200 di dua-duanya --
     *   dibuang pun jalan. Yang dipakai tetap yang sesuai dokumentasi: kalau
     *   nanti pemeriksaannya diperketat di sisi DeepSeek, kode ini tidak
     *   ikut rusak. Inilah bentuk bug `thoughtSignature` Gemini yang diminta
     *   jangan terulang.
     * - `response_format: json_object` TIDAK dikirim bersama `tools`.
     *   Bentuk JSON-nya dijaga system_prompt plus SkemaCeo::periksa().
     *
     * Rantai model dibatasi provider ber-API OpenAI. Entri Gemini dilewati
     * dengan catatan di jejak: bentuk tools-nya lain, dan menerjemahkannya
     * hanya untuk jalur cadangan CEO belum dibutuhkan sampai ada buktinya.
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @param  callable(string, array): string  $jalankanTool  nama tool + argumen -> hasil (string)
     * @return array{ok: bool, json: ?array, mentah: string, model: string, provider: string, tok: array, biaya: float, tarif: string, ms: int, percobaan: int, giliran: int, tool_dipakai: array<int, string>, jejak: array, error: string}
     */
    public function percakapan(
        AiEmployee $karyawan,
        string $isiPengguna,
        array $tools,
        callable $jalankanTool,
        ?string $modelPaksa = null,
        int $maksTool = 3,
    ): array {
        $set = (array) ($karyawan->model_settings ?? []);

        $batasTotal = (int) ($set['batas_total'] ?? config('kantor_ai.batas.total', 45));
        $batasPanggilan = (int) ($set['batas_panggilan'] ?? config('kantor_ai.batas.panggilan', 20));
        $thinking = (bool) ($set['thinking'] ?? false);
        $suhu = array_key_exists('temperature', $set) ? (float) $set['temperature'] : 0.0;

        $this->deadline = microtime(true) + $batasTotal;

        $budgetHabis = $this->budget->habis();

        if ($budgetHabis) {
            $this->budget->beriTahuSekali();
        }

        $rantai = $this->rantai($karyawan, $modelPaksa, $budgetHabis);

        if ($rantai === []) {
            return $this->gagalPercakapan($this->gagal('rantai model kosong', []));
        }

        $jejak = [];
        $percobaan = 0;

        foreach ($rantai as [$model, $provider]) {
            $cfg = (array) config('kantor_ai.provider.'.$provider, []);

            if ($cfg === []) {
                $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'provider tidak dikenal'];

                continue;
            }

            if (($cfg['api'] ?? '') !== 'openai') {
                $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'percakapan tools hanya untuk API OpenAI'];

                continue;
            }

            $keys = $this->kunci($cfg);

            if ($keys === []) {
                $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'key kosong'];

                continue;
            }

            foreach (array_slice($keys, 0, 2) as $i => $key) {
                if ($this->sisaWaktu() < 5) {
                    $jejak[] = ['model' => $model, 'provider' => $provider, 'error' => 'waktu total habis'];

                    return $this->gagalPercakapan($this->gagal('waktu total habis sebelum ada provider yang menjawab', $jejak, $percobaan));
                }

                $percobaan++;

                $r = $this->giliranOpenAi(
                    $cfg, $key, $model, (string) $karyawan->system_prompt, $isiPengguna,
                    $tools, $jalankanTool, $suhu, $batasPanggilan, $thinking, $maksTool,
                );

                $jejak[] = [
                    'model' => $model,
                    'provider' => $provider,
                    'key' => $i + 1,
                    'http' => $r['http'],
                    'ms' => $r['ms'],
                    'giliran' => $r['giliran'],
                    'error' => $r['error'],
                ];

                if (! $r['ok']) {
                    continue;
                }

                $peak = $this->biaya->peak();

                return [
                    'ok' => true,
                    'json' => $r['json'],
                    'mentah' => $r['mentah'],
                    'model' => $model,
                    'provider' => $provider,
                    'tok' => $r['tok'],
                    'biaya' => $this->biaya->hitung($model, $r['tok'], $peak),
                    'tarif' => $peak ? 'peak' : 'off-peak',
                    'ms' => $r['ms'],
                    'percobaan' => $percobaan,
                    'giliran' => $r['giliran'],
                    'tool_dipakai' => $r['tool_dipakai'],
                    'jejak' => $jejak,
                    'error' => '',
                ];
            }
        }

        return $this->gagalPercakapan($this->gagal('seluruh rantai provider gagal', $jejak, $percobaan));
    }

    /** @param  array<string, mixed>  $g */
    private function gagalPercakapan(array $g): array
    {
        return $g + ['giliran' => 0, 'tool_dipakai' => []];
    }

    /**
     * Satu panggilan penuh: giliran pertama, tool kalau diminta, lalu jawaban.
     *
     * Token dari SEMUA giliran dijumlahkan. Kalau hanya giliran terakhir yang
     * dihitung, biaya CEO tampak jauh lebih murah daripada yang ditagih --
     * justru di karyawan yang paling mahal.
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @param  callable(string, array): string  $jalankanTool
     */
    private function giliranOpenAi(
        array $cfg,
        string $key,
        string $model,
        string $sistem,
        string $isi,
        array $tools,
        callable $jalankanTool,
        float $suhu,
        int $batasPanggilan,
        bool $thinking,
        int $maksTool,
    ): array {
        // Statis dulu, dinamis belakangan: urutan inilah yang membuat prefix
        // promptnya bisa dipakai ulang context cache provider.
        $messages = [
            ['role' => 'system', 'content' => $sistem],
            ['role' => 'user', 'content' => $isi],
        ];

        $tok = ['masuk' => 0, 'hit' => 0, 'miss' => 0, 'out' => 0, 'thinking' => 0];
        $msTotal = 0;
        $giliran = 0;
        $dipakai = [];

        // +1 karena giliran terakhir adalah jawabannya, bukan pemanggilan tool.
        for ($putaran = 0; $putaran <= $maksTool; $putaran++) {
            $muatan = [
                'model' => $model,
                'messages' => $messages,
                'temperature' => $suhu,
                'stream' => false,
                'max_tokens' => 4096,
            ];

            if ($tools !== []) {
                $muatan['tools'] = $tools;
            }

            if ($cfg['dukung_thinking'] ?? false) {
                $muatan['thinking'] = [
                    'type' => $thinking
                        ? (string) ($cfg['thinking_nyala'] ?? 'enabled')
                        : (string) ($cfg['thinking_mati'] ?? 'disabled'),
                ];
            }

            $body = json_encode($muatan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $r = $this->kirim((string) $cfg['url'], $body, ['Authorization: Bearer '.$key], $batasPanggilan);

            $giliran++;
            $msTotal += (int) ($r['ms'] ?? 0);

            if (! $r['ok']) {
                return $r + ['giliran' => $giliran, 'tool_dipakai' => $dipakai];
            }

            $u = (array) ($r['data']['usage'] ?? []);
            $masuk = (int) ($u['prompt_tokens'] ?? 0);
            $hit = (int) ($u['prompt_cache_hit_tokens'] ?? ($u['prompt_tokens_details']['cached_tokens'] ?? 0));

            $tok['masuk'] += $masuk;
            $tok['hit'] += $hit;
            $tok['miss'] += isset($u['prompt_cache_miss_tokens'])
                ? (int) $u['prompt_cache_miss_tokens']
                : max(0, $masuk - $hit);
            $tok['out'] += (int) ($u['completion_tokens'] ?? 0);
            $tok['thinking'] += (int) ($u['completion_tokens_details']['reasoning_tokens'] ?? 0);

            $pesan = (array) ($r['data']['choices'][0]['message'] ?? []);
            $toolCalls = (array) ($pesan['tool_calls'] ?? []);

            if ($toolCalls === []) {
                $mentah = (string) ($pesan['content'] ?? '');

                return [
                    'ok' => true,
                    'json' => $this->bacaJson($mentah),
                    'mentah' => $mentah,
                    'http' => 200,
                    'ms' => $msTotal,
                    'error' => '',
                    'tok' => $tok,
                    'giliran' => $giliran,
                    'tool_dipakai' => $dipakai,
                ];
            }

            if ($putaran === $maksTool) {
                return [
                    'ok' => false,
                    'json' => null,
                    'mentah' => '',
                    'http' => 200,
                    'ms' => $msTotal,
                    'error' => 'model masih memanggil tool setelah '.$maksTool.' putaran',
                    'tok' => $tok,
                    'giliran' => $giliran,
                    'tool_dipakai' => $dipakai,
                ];
            }

            // Pesan assistant dikembalikan UTUH, `reasoning_content` termasuk
            // -- dokumentasi DeepSeek mewajibkannya untuk permintaan bertools.
            $messages[] = array_filter([
                'role' => 'assistant',
                'content' => $pesan['content'] ?? '',
                'reasoning_content' => $pesan['reasoning_content'] ?? null,
                'tool_calls' => $toolCalls,
            ], fn ($v) => $v !== null);

            foreach ($toolCalls as $tc) {
                $nama = (string) ($tc['function']['name'] ?? '');
                $arg = json_decode((string) ($tc['function']['arguments'] ?? '{}'), true);
                $dipakai[] = $nama;

                try {
                    $hasil = (string) $jalankanTool($nama, is_array($arg) ? $arg : []);
                } catch (\Throwable $e) {
                    // Tool yang meledak tidak menggagalkan seluruh panggilan:
                    // modelnya diberi tahu, lalu diminta menjawab tanpa itu.
                    $hasil = 'tool gagal: '.mb_substr($e->getMessage(), 0, 200);
                }

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($tc['id'] ?? ''),
                    'content' => mb_substr($hasil, 0, 4000),
                ];
            }
        }

        return [
            'ok' => false,
            'json' => null,
            'mentah' => '',
            'http' => 200,
            'ms' => $msTotal,
            'error' => 'putaran tool habis tanpa jawaban',
            'tok' => $tok,
            'giliran' => $giliran,
            'tool_dipakai' => $dipakai,
        ];
    }

    /**
     * JSON dari jawaban model, tahan pagar kode.
     *
     * Tanpa `response_format` -- yang tidak dikirim bersama `tools` -- model
     * kadang membungkus jawabannya dengan ```json. Satu baris pembersih di
     * sini lebih murah daripada satu putaran koreksi.
     */
    private function bacaJson(string $mentah): ?array
    {
        $t = trim($mentah);

        if (str_starts_with($t, '```')) {
            $t = preg_replace('/^```[a-z]*\s*/i', '', $t);
            $t = preg_replace('/\s*```$/', '', (string) $t);
        }

        $j = json_decode((string) $t, true);

        if (is_array($j)) {
            return $j;
        }

        // Jawaban berisi kalimat sebelum atau sesudah objeknya.
        if (preg_match('/\{.*\}/s', (string) $t, $m)) {
            $j = json_decode($m[0], true);

            if (is_array($j)) {
                return $j;
            }

            $t = $m[0];
        }

        // Baris baru TELANJANG di dalam string. JSON melarangnya, tapi model
        // tetap menulisnya begitu nilainya panjang dan berbaris banyak --
        // HTML dari Designer hampir selalu begitu. Terukur: job designer
        // #1482 kehilangan jawaban yang benar gara-gara ini.
        //
        // Diperbaiki, bukan dibiarkan, karena yang hilang adalah pekerjaan
        // yang SUDAH dibayar: satu panggilan model yang jawabannya benar
        // tapi kutipannya tidak sah.
        $j = json_decode($this->rapikanBarisBaru((string) $t), true);

        return is_array($j) ? $j : null;
    }

    /**
     * Ubah baris baru telanjang di dalam string JSON jadi `\n`.
     *
     * Jalan satu karakter sekali, menghitung apakah sedang di dalam string
     * dan apakah karakter sebelumnya backslash. Yang di LUAR string (antara
     * kunci dan nilai, antar baris objek) dibiarkan — di situ baris baru
     * memang sah.
     *
     * Sengaja tidak memakai regex: regex tidak bisa tahu ia sedang di dalam
     * string atau tidak, dan yang keliru akan merusak JSON yang tadinya sah.
     */
    public function rapikanBarisBaru(string $teks): string
    {
        $keluar = '';
        $dalamString = false;
        $lolos = false;
        $n = strlen($teks);

        for ($i = 0; $i < $n; $i++) {
            $c = $teks[$i];

            if ($lolos) {
                $keluar .= $c;
                $lolos = false;

                continue;
            }

            if ($c === '\\') {
                $keluar .= $c;
                $lolos = $dalamString;

                continue;
            }

            if ($c === '"') {
                $dalamString = ! $dalamString;
                $keluar .= $c;

                continue;
            }

            if ($dalamString && ($c === "\n" || $c === "\r" || $c === "\t")) {
                $keluar .= match ($c) {
                    "\n" => '\\n',
                    "\r" => '\\r',
                    default => '\\t',
                };

                continue;
            }

            $keluar .= $c;
        }

        return $keluar;
    }

    /**
     * Rantai model untuk karyawan ini, sudah berpasangan dengan providernya.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function rantai(AiEmployee $karyawan, ?string $modelPaksa = null, bool $budgetHabis = false): array
    {
        $set = (array) ($karyawan->model_settings ?? []);

        $nama = $modelPaksa !== null && $modelPaksa !== ''
            ? [$modelPaksa]
            : array_values(array_filter(array_map(
                'trim',
                (array) ($set['rantai'] ?? [$karyawan->model_primary, $karyawan->model_fallback])
            ), fn ($m) => $m !== '' && $m !== null));

        $hasil = [];

        foreach ($nama as $model) {
            $provider = $this->providerUntuk($model);

            if ($provider === null) {
                Log::warning('[KantorAi] Provider untuk model tidak diketahui, dilewati.', ['model' => $model]);

                continue;
            }

            // Budget habis: model berbayar dilewati, karyawan jatuh ke
            // provider gratis. Dilewati, BUKAN dihentikan -- Sekretaris tetap
            // harus menjawab, cuma dengan model yang tidak menagih.
            if ($budgetHabis && $this->biaya->berbayar($model)) {
                continue;
            }

            $hasil[] = [$model, $provider];
        }

        return $hasil;
    }

    public function providerUntuk(string $model): ?string
    {
        $peta = (array) config('kantor_ai.awalan_model', []);

        // Awalan terpanjang menang, supaya "deepseek-v4-pro" tidak tertangkap
        // aturan yang lebih umum kalau nanti ada yang lebih spesifik.
        uksort($peta, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($peta as $awalan => $provider) {
            if (str_starts_with($model, (string) $awalan)) {
                return $provider;
            }
        }

        return null;
    }

    /** Sisa anggaran waktu total, detik. */
    private function sisaWaktu(): float
    {
        return $this->deadline === null ? 999.0 : max(0.0, $this->deadline - microtime(true));
    }

    private function timeoutPanggilan(int $batasPanggilan): int
    {
        return (int) max(3, min($batasPanggilan, (int) floor($this->sisaWaktu())));
    }

    /**
     * Key provider dari .env. Nama variabelnya saja yang ada di config;
     * nilainya tidak pernah dicatat ke log maupun dikembalikan ke n8n.
     */
    private function kunci(array $cfg): array
    {
        foreach ((array) ($cfg['env_key'] ?? []) as $nama) {
            $isi = (string) env($nama, '');

            if ($isi !== '') {
                return array_values(array_filter(array_map('trim', explode(',', $isi)), fn ($k) => $k !== ''));
            }
        }

        return [];
    }

    private function gagal(string $pesan, array $jejak, int $percobaan = 0): array
    {
        return [
            'ok' => false,
            'json' => null,
            'mentah' => '',
            'model' => '',
            'provider' => '',
            'tok' => ['masuk' => 0, 'hit' => 0, 'miss' => 0, 'out' => 0, 'thinking' => 0],
            'biaya' => 0.0,
            'tarif' => $this->biaya->namaTarif(),
            'ms' => 0,
            'percobaan' => $percobaan,
            'jejak' => $jejak,
            'error' => $pesan,
        ];
    }

    // =================================================================
    // Pemanggilan
    // =================================================================

    private function panggilGemini(
        array $cfg,
        string $key,
        string $model,
        string $sistem,
        string $isi,
        ?array $skema,
        float $suhu,
        int $batasPanggilan,
    ): array {
        $generation = ['temperature' => $suhu];

        if ($skema !== null) {
            $generation['responseMimeType'] = 'application/json';
            $generation['responseSchema'] = $skema;
        }

        $body = json_encode([
            'systemInstruction' => ['parts' => [['text' => $sistem]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $isi]]]],
            'generationConfig' => $generation,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $url = str_replace('{model}', $model, (string) $cfg['url']);

        $r = $this->kirim($url, $body, ['x-goog-api-key: '.$key], $batasPanggilan);

        if (! $r['ok']) {
            return $r;
        }

        $data = $r['data'];
        $mentah = (string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $u = (array) ($data['usageMetadata'] ?? []);
        $masuk = (int) ($u['promptTokenCount'] ?? 0);
        $hit = (int) ($u['cachedContentTokenCount'] ?? 0);

        return [
            'ok' => true,
            'json' => json_decode($mentah, true),
            'mentah' => $mentah,
            'http' => 200,
            'ms' => $r['ms'],
            'error' => '',
            'tok' => [
                'masuk' => $masuk,
                'hit' => $hit,
                'miss' => max(0, $masuk - $hit),
                'out' => (int) ($u['candidatesTokenCount'] ?? 0),
                'thinking' => (int) ($u['thoughtsTokenCount'] ?? 0),
            ],
        ];
    }

    /** Batas token keluar untuk panggilan yang sedang jalan. */
    private int $batasKeluar = 1024;

    private function panggilOpenAi(
        array $cfg,
        string $key,
        string $model,
        string $sistem,
        string $isi,
        float $suhu,
        int $batasPanggilan,
        bool $thinking,
    ): array {
        $muatan = [
            'model' => $model,
            // Statis dulu, dinamis belakangan. Urutan ini yang membuat prefix
            // promptnya bisa dipakai ulang oleh context cache provider.
            'messages' => [
                ['role' => 'system', 'content' => $sistem],
                ['role' => 'user', 'content' => $isi],
            ],
            'temperature' => $suhu,
            // DeepSeek hanya menerima `json_object`, tidak `json_schema`.
            // Bentuk JSON-nya dijaga system_prompt plus SkemaSekretaris.
            'response_format' => ['type' => 'json_object'],
            'stream' => false,
            'max_tokens' => $this->batasKeluar,
        ];

        if ($cfg['dukung_thinking'] ?? false) {
            // WAJIB dikirim, bukan dihilangkan: kalau parameter ini tidak ada,
            // DeepSeek MENYALAKAN thinking (dokumentasi resmi), dan karyawan
            // selain CEO jadi membayar token reasoning yang tidak diminta.
            //
            // Nilainya per provider, bukan satu kata untuk semua: DeepSeek
            // menerima `disabled`, sedangkan model flash Z.ai menolaknya
            // dengan HTTP 400 dan hanya menerima low/high/max.
            $muatan['thinking'] = [
                'type' => $thinking
                    ? (string) ($cfg['thinking_nyala'] ?? 'enabled')
                    : (string) ($cfg['thinking_mati'] ?? 'disabled'),
            ];
        }

        $body = json_encode($muatan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $r = $this->kirim((string) $cfg['url'], $body, ['Authorization: Bearer '.$key], $batasPanggilan);

        if (! $r['ok']) {
            return $r;
        }

        $data = $r['data'];
        $mentah = (string) ($data['choices'][0]['message']['content'] ?? '');
        $u = (array) ($data['usage'] ?? []);
        $masuk = (int) ($u['prompt_tokens'] ?? 0);
        $hit = (int) ($u['prompt_cache_hit_tokens'] ?? ($u['prompt_tokens_details']['cached_tokens'] ?? 0));
        $miss = isset($u['prompt_cache_miss_tokens'])
            ? (int) $u['prompt_cache_miss_tokens']
            : max(0, $masuk - $hit);

        return [
            'ok' => true,
            'json' => json_decode($mentah, true),
            'mentah' => $mentah,
            'http' => 200,
            'ms' => $r['ms'],
            'error' => '',
            'tok' => [
                'masuk' => $masuk,
                'hit' => $hit,
                'miss' => $miss,
                'out' => (int) ($u['completion_tokens'] ?? 0),
                'thinking' => (int) ($u['completion_tokens_details']['reasoning_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * Satu permintaan HTTP. Membedakan gagal-yang-pantas-dicoba-lagi
     * (429, 5xx, timeout) dari gagal-yang-tidak-akan-pulih (400, 401, 402).
     */
    private function kirim(string $url, string $body, array $header, int $batasPanggilan): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge(
                ['Content-Type: application/json', 'Accept: application/json'],
                $header
            ),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => (int) config('kantor_ai.batas.koneksi', 10),
            CURLOPT_TIMEOUT => $this->timeoutPanggilan($batasPanggilan),
        ]);

        $mulai = microtime(true);
        $resp = curl_exec($ch);
        $ms = (int) round((microtime(true) - $mulai) * 1000);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errCurl = curl_error($ch);
        curl_close($ch);

        $kosong = [
            'ok' => false, 'json' => null, 'mentah' => '', 'ms' => $ms,
            'tok' => ['masuk' => 0, 'hit' => 0, 'miss' => 0, 'out' => 0, 'thinking' => 0],
        ];

        if ($resp === false) {
            return $kosong + ['http' => 0, 'error' => 'curl: '.$errCurl];
        }

        $data = json_decode((string) $resp, true);

        if ($http !== 200) {
            // Pesan error provider dicatat apa adanya (dipotong), TANPA key:
            // key ada di header, tidak di badan balasan.
            $pesan = (string) ($data['error']['message'] ?? $data['message'] ?? mb_substr((string) $resp, 0, 200));

            return $kosong + ['http' => $http, 'error' => "HTTP {$http}: ".mb_substr($pesan, 0, 200)];
        }

        return ['ok' => true, 'data' => is_array($data) ? $data : [], 'ms' => $ms, 'http' => 200, 'error' => ''];
    }
}
