<?php

namespace App\Http\Controllers\Api\N8n;

use App\Http\Controllers\Controller;
use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Services\KantorAi\BiayaLlm;
use App\Services\KantorAi\BudgetLlm;
use App\Services\KantorAi\LlmService;
use App\Services\KantorAi\SkemaSekretaris;
use App\Support\WaktuKantorAi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/n8n/llm — otak bersama. Satu panggilan LLM untuk satu karyawan.
 *
 * Yang dipindahkan ke sini dari n8n, dan alasannya:
 *
 *   1. Pemilihan model, rantai fallback, thinking, dan batas waktu. Semuanya
 *      dibaca dari `ai_employees`, jadi menambah karyawan tidak berarti
 *      menyalin satu cabang workflow lagi.
 *   2. Schema dan validasi keluaran. WAJIB di PHP sejak DeepSeek masuk:
 *      `response_format` DeepSeek tidak menerima schema, jadi enum `type`
 *      tidak dipaksakan provider (lihat SkemaSekretaris).
 *   3. Pencatatan token, cache hit/miss, dan biaya ke `ai_jobs` — itu juga
 *      satu-satunya sumber angka budget harian, jadi setiap panggilan yang
 *      memakai uang HARUS mendarat di tabel itu.
 */
class LlmController extends Controller
{
    public function __construct(
        private LlmService $llm,
        private BudgetLlm $budget,
        private BiayaLlm $biaya,
    ) {}

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'employee_code' => ['required', 'string', 'max:50'],
            'pesan' => ['required_without:isi_pengguna', 'nullable', 'string', 'max:8000'],
            // Dipakai eval dan uji: isi bagian dinamis apa adanya, termasuk
            // waktu acuan, supaya jawaban benar untuk "besok" tidak berubah
            // setiap hari.
            'isi_pengguna' => ['nullable', 'string', 'max:8000'],
            'sekarang' => ['nullable', 'string', 'max:60'],
            'job_id' => ['nullable', 'integer', 'exists:ai_jobs,id'],
            'model' => ['nullable', 'string', 'max:80'],
            'source' => ['nullable', 'string', 'max:20'],
            // Boleh dimatikan oleh pemanggil yang memang mau melihat jawaban
            // pertama apa adanya (eval perbandingan model).
            'ulang' => ['nullable', 'boolean'],
            'catat' => ['nullable', 'boolean'],
        ]);

        $karyawan = AiEmployee::where('code', $data['employee_code'])->first();

        if (! $karyawan) {
            return response()->json([
                'success' => false,
                'message' => "Karyawan '{$data['employee_code']}' tidak ditemukan.",
            ], 404);
        }

        if (! $karyawan->is_active) {
            // 409, bukan 404: karyawannya ADA, cuma sengaja dimatikan. n8n
            // harus bisa membedakan keduanya supaya pesannya ke Bayu benar.
            return response()->json([
                'success' => false,
                'message' => "Karyawan '{$karyawan->code}' sedang nonaktif.",
            ], 409);
        }

        $pesan = (string) ($data['pesan'] ?? '');
        $isi = $data['isi_pengguna'] ?? SkemaSekretaris::isiPengguna($pesan, $data['sekarang'] ?? null);

        $job = isset($data['job_id']) ? AiJob::find($data['job_id']) : null;

        // Webhook Telegram bisa dikirim dua kali untuk update yang sama, dan
        // n8n akan memanggil endpoint ini dua kali dengan job_id yang sama.
        // Kalau jawaban LLM untuk isi yang sama sudah tersimpan, kembalikan
        // yang itu -- panggilan kedua tidak perlu dibayar lagi.
        // Sidik jari dihitung dari PESANNYA, bukan dari isi dinamis yang
        // lengkap. Terukur di uji nyata: isi dinamis memuat jam sampai detik,
        // jadi webhook Telegram yang diulang 3 detik kemudian menghasilkan
        // sidik yang berbeda dan panggilan kedua tetap dibayar -- pagar
        // anti-dobelnya tidak pernah menyala sekali pun.
        $sidik = hash('sha256', $karyawan->code.'|'.($pesan !== '' ? $pesan : $isi));

        if ($job && ($tersimpan = $this->jawabanTersimpan($job, $sidik)) !== null) {
            $tersimpan['diambil_dari'] = 'job yang sudah dijawab';

            return response()->json($tersimpan);
        }

        $pakaiSkema = $this->punyaSkema($karyawan->code);
        $skema = $pakaiSkema ? SkemaSekretaris::gemini() : null;

        $mulai = microtime(true);

        $r = $this->llm->jalankan($karyawan, $isi, $skema, $data['model'] ?? null);

        $hasil = $pakaiSkema
            ? SkemaSekretaris::periksa($r['json'], $pesan !== '' ? $pesan : $isi)
            : $this->hasilTanpaSkema($r);
        $ulangKarena = null;

        // Satu kali ulang, bukan berkali-kali: percobaan kedua memperbaiki
        // kesalahan bentuk (type di luar enum, `wa` tanpa kontak), dan kalau
        // yang kedua juga salah, yang ketiga hampir selalu salah dengan cara
        // yang sama -- sementara ongkos dan waktunya nyata.
        if ($r['ok'] && $pakaiSkema && ($data['ulang'] ?? true)) {
            $teks = $pesan !== '' ? $pesan : $isi;
            $perlu = SkemaSekretaris::butuhUlang($r['json'], $hasil, $teks);

            if ($perlu !== null) {
                $ulangKarena = $perlu['kode'];
                $r2 = $this->llm->jalankan($karyawan, $isi, $skema, $data['model'] ?? null, $perlu['pesan']);

                if ($r2['ok']) {
                    $hasil2 = SkemaSekretaris::periksa($r2['json'], $teks);

                    // Percobaan kedua dipakai HANYA kalau benar-benar lebih
                    // baik -- pagarnya ada di SkemaSekretaris::terimaUlangan,
                    // supaya "ulang" tidak bisa membuat hasil lebih buruk.
                    if (SkemaSekretaris::terimaUlangan($perlu['kode'], $r2['json'], $hasil2)) {
                        $hasil = $hasil2;
                        $ulangKarena = $perlu['kode'].' (jawaban kedua dipakai)';
                    } else {
                        $ulangKarena = $perlu['kode'].' (jawaban pertama dipertahankan)';
                    }

                    // Token dan biaya percobaan kedua tetap ditagihkan, apa
                    // pun hasilnya. Uangnya sudah keluar.
                    $r = $this->gabung($r, $r2);
                }
            }
        }

        $ms = (int) round((microtime(true) - $mulai) * 1000);

        $catat = (bool) ($data['catat'] ?? true);

        if ($catat) {
            $job = $this->catat($job, $karyawan, $r, $hasil, $isi, $ms, $data['source'] ?? 'web', $sidik);
        }

        if (! $r['ok']) {
            Log::warning('[KantorAi] /llm gagal untuk seluruh rantai.', [
                'employee' => $karyawan->code,
                'jejak' => $r['jejak'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Tidak ada provider yang menjawab: '.$r['error'],
                'job_id' => $job?->id,
                'jejak' => $r['jejak'],
                'budget' => $this->budgetRingkas(),
            ], 502);
        }

        return response()->json($this->balasan($r, $hasil, $job, $ms, $ulangKarena));
    }

    /** Ringkasan untuk n8n maupun untuk uji. */
    private function balasan(array $r, ?array $hasil, ?AiJob $job, int $ms, ?string $ulangKarena): array
    {
        return [
            'success' => true,
            'job_id' => $job?->id,
            'model' => $r['model'],
            'provider' => $r['provider'],
            'percobaan' => $r['percobaan'],
            'diulang_karena' => $ulangKarena,
            'ms' => $ms,
            'tokens' => $r['tok'],
            'biaya_usd' => round((float) $r['biaya'], 8),
            'tarif' => $r['tarif'],
            'cache_hit' => ((int) ($r['tok']['hit'] ?? 0)) > 0,
            'jejak' => $r['jejak'],
            'budget' => $this->budgetRingkas(),
            'hasil' => $hasil,
            // `mentah` = yang TIDAK bisa diurai, sesuai namanya.
            //
            // Sebelumnya isinya `$r['json']` -- array yang sudah diurai. Itu
            // salah dua kali: kalau penguraiannya berhasil, isinya duplikat
            // `hasil`; kalau gagal, `$r['json']` null, jadi jawaban model
            // yang sudah dibayar HILANG tanpa jejak. Terukur: dua balasan
            // /llm untuk designer, satu dengan `mentah` array lima kunci,
            // satu dengan `hasil` DAN `mentah` dua-duanya null.
            'mentah' => $hasil === null ? ($r['mentah'] ?? null) : null,
        ];
    }

    /**
     * Hasil untuk karyawan TANPA skema di `config/kantor_ai.php` (FASE 4).
     *
     * Sebelum ini `hasil` dibiarkan null untuk mereka, dan JSON-nya hanya
     * pulang di `mentah`. Akibatnya nyata dan terukur: job designer #1480
     * gagal 422 "hasil wajib ada" padahal modelnya menjawab dengan benar —
     * `mentah` berisi array lima kunci (type, title, konsep, ukuran, html),
     * tapi yang dibaca `/tg/keluar` hanya `hasil`.
     *
     * Memperbaikinya di sini, bukan di ekspresi n8n, disengaja: kebenaran
     * jawaban tidak boleh bergantung pada satu `||` di dalam satu node yang
     * tidak punya tes dan tidak kelihatan kalau salah. `mentah` kembali ke
     * tugas aslinya: menyimpan jawaban yang TIDAK bisa diurai.
     *
     * Pemeriksaannya tetap ada, dan tetap di pintu keluar — SkemaDesainer
     * dan SkemaPublisher di `Gerbang` — bukan di sini.
     */
    private function hasilTanpaSkema(array $r): ?array
    {
        $j = $r['json'] ?? null;

        if (! is_array($j) || $j === []) {
            return null;
        }

        // `type` wajib: tanpa itu pintu keluar tidak tahu ini desain, konten,
        // atau obrolan, dan akan menolaknya juga -- lebih baik ditolak di
        // sini dengan jawabannya utuh di `mentah`.
        return isset($j['type']) && is_string($j['type']) && $j['type'] !== '' ? $j : null;
    }

    private function budgetRingkas(): array
    {
        return [
            'batas_usd' => $this->budget->batas(),
            'terpakai_usd' => round($this->budget->terpakai(), 8),
            'sisa_usd' => round($this->budget->sisa(), 8),
            'habis' => $this->budget->habis(),
        ];
    }

    private function punyaSkema(string $code): bool
    {
        return is_array(config('kantor_ai.schema.'.$code));
    }

    /** Jumlahkan token dan biaya dua percobaan jadi satu catatan. */
    private function gabung(array $a, array $b): array
    {
        $tok = [];

        foreach (['masuk', 'hit', 'miss', 'out', 'thinking'] as $k) {
            $tok[$k] = (int) ($a['tok'][$k] ?? 0) + (int) ($b['tok'][$k] ?? 0);
        }

        return [
            'ok' => $b['ok'] || $a['ok'],
            'json' => $b['ok'] ? $b['json'] : $a['json'],
            'mentah' => $b['ok'] ? $b['mentah'] : $a['mentah'],
            'model' => $b['ok'] ? $b['model'] : $a['model'],
            'provider' => $b['ok'] ? $b['provider'] : $a['provider'],
            'tok' => $tok,
            'biaya' => (float) $a['biaya'] + (float) $b['biaya'],
            'tarif' => $a['tarif'],
            'ms' => (int) $a['ms'] + (int) $b['ms'],
            'percobaan' => (int) $a['percobaan'] + (int) $b['percobaan'],
            'jejak' => array_merge($a['jejak'], $b['jejak']),
            'error' => $b['ok'] ? '' : $a['error'],
        ];
    }

    /**
     * Tulis pemakaian ke `ai_jobs`. Kalau n8n sudah membuat jobnya, baris itu
     * yang diperbarui; kalau belum (eval, uji, pemanggil lain), baris baru
     * dibuat — bukan demi kerapian, tapi karena budget harian dihitung dari
     * SUM(cost_usd) tabel ini. Panggilan yang tidak tercatat = uang yang tidak
     * terlihat.
     */
    private function catat(
        ?AiJob $job,
        AiEmployee $karyawan,
        array $r,
        ?array $hasil,
        string $isi,
        int $ms,
        string $source,
        string $sidik,
    ): AiJob {
        $kolom = [
            'model_used' => $r['model'] !== '' ? $r['model'] : null,
            'provider_used' => $r['provider'] !== '' ? $r['provider'] : null,
            'tokens_in' => (int) ($r['tok']['masuk'] ?? 0),
            'tokens_cache_hit' => (int) ($r['tok']['hit'] ?? 0),
            'tokens_cache_miss' => (int) ($r['tok']['miss'] ?? 0),
            'tokens_out' => (int) ($r['tok']['out'] ?? 0),
            'cost_usd' => number_format((float) $r['biaya'], 8, '.', ''),
            'tarif' => $r['tarif'],
            'percobaan' => min(255, (int) $r['percobaan']),
            'durasi_ms' => $ms,
        ];

        if ($job) {
            $output = (array) ($job->output ?? []);
            $output['llm'] = $this->jejakLlm($r, $hasil, $sidik);

            $job->fill($kolom + ['output' => $output]);

            if (! $r['ok']) {
                $job->error = mb_substr('[llm] '.$r['error'], 0, 2000);
            }

            $job->save();

            return $job;
        }

        return AiJob::create($kolom + [
            'employee_id' => $karyawan->id,
            'source' => mb_substr($source, 0, 20),
            'input' => ['isi_pengguna' => mb_substr($isi, 0, 2000)],
            'status' => $r['ok'] ? AiJob::STATUS_DONE : AiJob::STATUS_FAILED,
            'output' => ['llm' => $this->jejakLlm($r, $hasil, $sidik)],
            'error' => $r['ok'] ? null : mb_substr('[llm] '.$r['error'], 0, 2000),
            'started_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
            'finished_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
        ]);
    }

    private function jejakLlm(array $r, ?array $hasil, string $sidik): array
    {
        return [
            'ok' => $r['ok'],
            'model' => $r['model'],
            'provider' => $r['provider'],
            'tarif' => $r['tarif'],
            'percobaan' => $r['percobaan'],
            'jejak' => $r['jejak'],
            'hasil' => $hasil,
            // Sidik jari karyawan + pesan, untuk mengenali panggilan ulang
            // dengan pesan yang sama. Pesannya sendiri tidak disimpan dua kali.
            'sidik' => $sidik,
        ];
    }

    /**
     * Jawaban yang sudah tersimpan di job ini untuk pesan yang sama, kalau ada.
     */
    private function jawabanTersimpan(AiJob $job, string $sidik): ?array
    {
        $llm = (array) (($job->output ?? [])['llm'] ?? []);

        if (($llm['ok'] ?? false) !== true) {
            return null;
        }

        if (! hash_equals((string) ($llm['sidik'] ?? ''), $sidik)) {
            return null;
        }

        return [
            'success' => true,
            'job_id' => $job->id,
            'model' => $llm['model'] ?? null,
            'provider' => $llm['provider'] ?? null,
            'percobaan' => $llm['percobaan'] ?? null,
            'diulang_karena' => null,
            'ms' => (int) ($job->durasi_ms ?? 0),
            'tokens' => [
                'masuk' => (int) $job->tokens_in,
                'hit' => (int) $job->tokens_cache_hit,
                'miss' => (int) $job->tokens_cache_miss,
                'out' => (int) $job->tokens_out,
            ],
            // Nol: panggilan kedua ini tidak memakai uang sama sekali.
            'biaya_usd' => 0.0,
            'tarif' => $llm['tarif'] ?? null,
            'cache_hit' => (int) $job->tokens_cache_hit > 0,
            'jejak' => [],
            'budget' => $this->budgetRingkas(),
            'hasil' => $llm['hasil'] ?? null,
            'mentah' => null,
        ];
    }
}
