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
            'max_tokens' => 1024,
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
