<?php

namespace App\Services\KantorAi;

use App\Models\AiEmployee;
use App\Models\AiGoal;
use App\Models\AiGoalStep;
use App\Models\AiJob;
use App\Models\Idea;
use App\Models\Task;
use App\Support\WaktuKantorAi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CEO: menerima tujuan, memecahnya jadi langkah, memantau, menilai (FASE 3).
 *
 * Bentuk kerjanya satu PUTARAN, bukan satu percakapan panjang:
 *
 *   putaran 1  -> rencana: langkah 1..n dibuat, yang karyawannya aktif dikirim
 *   putaran 2  -> lihat hasil langkah, nilai: lanjut / tambah langkah / tutup
 *   ...sampai `maks_putaran` (5) atau CEO menyatakan selesai/berhenti.
 *
 * Tiap putaran hanya membawa RINGKASAN keadaan, bukan seluruh riwayat
 * percakapan (perintah induk). Jadi biaya putaran kelima kira-kira sama
 * dengan putaran pertama, bukan lima kali lebih mahal.
 *
 * Yang dipaksakan di sini, bukan di prompt:
 *   - maksimal 7 langkah per tujuan (SkemaCeo::periksa)
 *   - maksimal 5 putaran per tujuan (klaim atomik di bawah)
 *   - CEO tidak boleh menugaskan apa pun ke dirinya sendiri
 *   - langkah hanya jadi job lewat Dispatcher::serahTerima, yang memeriksa
 *     alat pengirim dan menolak karyawan nonaktif
 */
class Ceo
{
    public function __construct(
        private LlmService $llm,
        private Dispatcher $dispatcher,
        private BiayaLlm $biaya,
        private TelegramKantorAi $tg,
    ) {}

    /** Karyawan CEO, atau null kalau barisnya belum ada / nonaktif. */
    public function karyawan(): ?AiEmployee
    {
        return AiEmployee::where('code', 'ceo')->where('is_active', true)->first();
    }

    /**
     * Terima satu tujuan dari Bayu.
     *
     * `$mendesak` menentukan kapan putaran pertama jalan. Yang tidak mendesak
     * digeser ke jam off-peak DeepSeek -- separuh harga untuk pekerjaan yang
     * tidak ada yang menunggu. Yang mendesak jalan sekarang, mahal pun.
     */
    public function terima(
        string $tujuan,
        string $source = 'telegram',
        ?string $chatId = null,
        bool $mendesak = true,
    ): array {
        $ceo = $this->karyawan();

        if (! $ceo) {
            return ['ok' => false, 'alasan' => 'karyawan ceo tidak ada atau nonaktif', 'goal' => null];
        }

        $tujuan = trim($tujuan);

        if ($tujuan === '') {
            return ['ok' => false, 'alasan' => 'tujuan kosong', 'goal' => null];
        }

        $jadwal = null;

        if (! $mendesak) {
            $ts = $this->biaya->berikutnyaOffPeak();

            // Hanya disimpan kalau memang menggeser. Kalau sekarang sudah
            // off-peak, `scheduled_at` dibiarkan kosong supaya artinya tetap
            // satu: "tidak ada yang menahan putaran ini".
            if ($ts > time() + 60) {
                $jadwal = WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()->setTimestamp($ts));
            }
        }

        $goal = AiGoal::create([
            'employee_id' => $ceo->id,
            'tujuan' => mb_substr($tujuan, 0, 4000),
            'status' => AiGoal::STATUS_BARU,
            'putaran' => 0,
            'maks_putaran' => (int) config('kantor_ai.ceo.maks_putaran', 5),
            'source' => $source,
            'chat_id' => $chatId,
            'scheduled_at' => $jadwal,
        ]);

        return ['ok' => true, 'alasan' => '', 'goal' => $goal->fresh()];
    }

    /**
     * Tujuan yang putarannya boleh jalan sekarang.
     *
     * @return array<int, int> id tujuan
     */
    public function siapJalan(int $batas = 5): array
    {
        return AiGoal::whereIn('status', [AiGoal::STATUS_BARU, AiGoal::STATUS_JALAN])
            ->where(function ($q) {
                $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()));
            })
            ->orderBy('id')
            ->limit($batas)
            ->pluck('id')
            ->all();
    }

    /**
     * Satu putaran untuk satu tujuan.
     *
     * @return array{ok: bool, aksi: string, alasan: string, goal: ?AiGoal}
     */
    public function putaran(int $goalId): array
    {
        $ceo = $this->karyawan();

        if (! $ceo) {
            return ['ok' => false, 'aksi' => '', 'alasan' => 'karyawan ceo tidak ada atau nonaktif', 'goal' => null];
        }

        // Klaim ATOMIK, dan pagar putaran ikut di dalamnya. Dua pemicu yang
        // datang bersamaan -- cron dan pesan Telegram, misalnya -- tidak bisa
        // dua-duanya mendapat tujuan yang sama, dan putaran keenam tidak bisa
        // lolos lewat celah antara SELECT dan UPDATE.
        $berubah = AiGoal::where('id', $goalId)
            ->whereIn('status', [AiGoal::STATUS_BARU, AiGoal::STATUS_JALAN])
            ->whereColumn('putaran', '<', 'maks_putaran')
            ->update([
                'status' => AiGoal::STATUS_MERENCANAKAN,
                'putaran' => DB::raw('putaran + 1'),
                'updated_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
            ]);

        if ($berubah === 0) {
            $goal = AiGoal::find($goalId);

            if ($goal && $goal->terbuka() && ! $goal->bolehPutaranLagi()) {
                // Putaran habis tapi tujuannya masih terbuka: ditutup di sini,
                // bukan dibiarkan menggantung sampai ada yang menyadarinya.
                return $this->tutup($goal, AiGoal::STATUS_BERHENTI, [
                    'ringkas' => 'Putaran habis ('.$goal->maks_putaran.') dan tujuannya belum tercapai.',
                    'penilaian' => 'Berhenti karena batas putaran, bukan karena dinilai selesai.',
                ]);
            }

            return ['ok' => false, 'aksi' => '', 'alasan' => 'tujuan tidak bisa diklaim', 'goal' => $goal];
        }

        $goal = AiGoal::find($goalId);

        if (! $goal) {
            return ['ok' => false, 'aksi' => '', 'alasan' => 'tujuan hilang setelah diklaim', 'goal' => null];
        }

        // Status langkah disegarkan dari job-nya DULU, supaya yang dilihat CEO
        // adalah keadaan sekarang, bukan keadaan waktu langkahnya dikirim.
        $this->segarkanLangkah($goal);

        // Dua bentuk dari satu sumber: prompt butuh status aktifnya, validasi
        // butuh daftar kodenya saja.
        $karyawanLain = $this->kodeKaryawanLain();
        $kodeSah = array_keys($karyawanLain);

        // Batas harian CEO diperiksa DI SINI, dan ini bukan hiasan: satu
        // putaran CEO memakai `deepseek-v4-pro` dengan thinking nyala, dan
        // bisa ratusan kali lebih mahal daripada satu job Sekretaris.
        if ($ceo->limitTercapai()) {
            $goal->update([
                'status' => AiGoal::STATUS_JALAN,
                'error' => 'batas job harian CEO tercapai ('.$ceo->daily_job_limit.')',
                'scheduled_at' => WaktuKantorAi::untukDatabase(
                    WaktuKantorAi::sekarang()->addDay()->startOfDay()
                ),
            ]);

            return [
                'ok' => false,
                'aksi' => '',
                'alasan' => 'batas job harian CEO tercapai',
                'goal' => $goal->fresh(),
            ];
        }

        // Tool hanya DITAWARKAN kalau karyawannya memang memegangnya. Alat
        // yang dicabut dari `ai_employees.tools` harus hilang dari daftar
        // tool, bukan ditawarkan lalu ditolak waktu dipanggil -- model yang
        // ditawari tool lalu ditolak akan mencoba lagi dan membayar dua kali.
        $tools = Alat::punya($ceo, Alat::BACA_BAYTASKS) ? SkemaCeo::tools() : [];

        $r = $this->llm->percakapan(
            $ceo,
            SkemaCeo::isiPengguna($goal, $this->ringkasLangkah($goal), $karyawanLain),
            $tools,
            fn (string $nama, array $arg) => $this->jalankanTool($nama, $arg, $ceo),
        );

        if (! $r['ok']) {
            $this->catatPanggilan($goal, $ceo, $r, AiJob::STATUS_FAILED, (string) $r['error']);

            $goal->update([
                'status' => AiGoal::STATUS_JALAN,
                'error' => mb_substr((string) $r['error'], 0, 1000),
            ]);

            Log::warning('[KantorAi] Putaran CEO gagal.', ['goal' => $goal->id, 'error' => $r['error']]);

            return ['ok' => false, 'aksi' => '', 'alasan' => (string) $r['error'], 'goal' => $goal->fresh()];
        }

        $hasil = SkemaCeo::periksa($r['json'], $kodeSah);

        if (! $hasil['ok']) {
            $this->catatPanggilan($goal, $ceo, $r, AiJob::STATUS_FAILED, $hasil['alasan']);

            $goal->update([
                'status' => AiGoal::STATUS_JALAN,
                'error' => mb_substr($hasil['alasan'], 0, 1000),
            ]);

            return ['ok' => false, 'aksi' => '', 'alasan' => $hasil['alasan'], 'goal' => $goal->fresh()];
        }

        $this->catatPanggilan($goal, $ceo, $r, AiJob::STATUS_DONE, '', $hasil);

        return $this->terapkan($goal, $ceo, $hasil, $r);
    }

    /**
     * Catat satu putaran CEO sebagai baris `ai_jobs`.
     *
     * Ini bukan pembukuan ganda, ini yang membuat tiga hal bekerja sama
     * sekali. Diukur 9 Des 2026: dua putaran CEO menghabiskan $0,0096,
     * sementara papan Kantor AI menampilkan $0,000752 — karena
     * `BudgetLlm::terpakai()` menjumlahkan `ai_jobs.cost_usd`, dan putaran
     * CEO bukan job. Akibatnya anggaran harian $0,15 **tidak mengikat
     * satu-satunya karyawan yang memakai model berbayar dengan thinking
     * nyala**, dan `daily_job_limit` CEO cuma hiasan.
     *
     * Jadi putaran CEO ditulis sebagai job: satu sumber untuk biaya,
     * anggaran, batas harian, dan angka cache — tanpa logika yang disalin.
     * `source` = `ceo-putaran` supaya tetap bisa dipisahkan dari pekerjaan
     * karyawan biasa.
     *
     * @param  array<string, mixed>  $r  keluaran LlmService::percakapan
     * @param  array<string, mixed>|null  $hasil  keluaran SkemaCeo::periksa, kalau sudah ada
     */
    private function catatPanggilan(
        AiGoal $goal,
        AiEmployee $ceo,
        array $r,
        string $status,
        string $error = '',
        ?array $hasil = null,
    ): AiJob {
        $tok = (array) ($r['tok'] ?? []);
        $sekarang = WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang());

        return AiJob::create([
            'employee_id' => $ceo->id,
            'source' => 'ceo-putaran',
            'status' => $status,
            'input' => [
                'rute' => 'ceo-putaran',
                'goal_id' => $goal->id,
                'putaran' => $goal->putaran,
                // `pesan` supaya terbaca di antrian job halaman Kantor AI,
                // yang membaca kunci itu.
                'pesan' => mb_substr((string) $goal->tujuan, 0, 500),
            ],
            'output' => $hasil === null ? null : [
                'aksi' => $hasil['aksi'],
                'ringkas' => $hasil['ringkas'],
                'langkah' => count($hasil['langkah']),
                'dipotong' => $hasil['dipotong'],
                // Dibaca `PapanController::ringkasOutput()` dan ringkasan CEO.
                'type' => 'tujuan',
                'title' => mb_substr($hasil['ringkas'], 0, 120),
            ],
            'model_used' => (string) ($r['model'] ?? ''),
            'provider_used' => (string) ($r['provider'] ?? ''),
            'tokens_in' => (int) ($tok['masuk'] ?? 0),
            'tokens_cache_hit' => (int) ($tok['hit'] ?? 0),
            'tokens_cache_miss' => (int) ($tok['miss'] ?? 0),
            'tokens_out' => (int) ($tok['out'] ?? 0),
            'cost_usd' => (float) ($r['biaya'] ?? 0),
            'tarif' => (string) ($r['tarif'] ?? ''),
            'percobaan' => (int) ($r['percobaan'] ?? 0),
            'durasi_ms' => (int) ($r['ms'] ?? 0),
            'error' => $error !== '' ? mb_substr($error, 0, 1000) : null,
            'started_at' => $sekarang,
            'finished_at' => $sekarang,
        ]);
    }

    /**
     * Jalankan keputusan CEO.
     *
     * @param  array<string, mixed>  $hasil  keluaran SkemaCeo::periksa
     * @param  array<string, mixed>  $r  keluaran LlmService::percakapan
     */
    private function terapkan(AiGoal $goal, AiEmployee $ceo, array $hasil, array $r): array
    {
        $catatan = [
            'putaran' => $goal->putaran,
            'aksi' => $hasil['aksi'],
            'ringkas' => $hasil['ringkas'],
            'model' => $r['model'],
            'biaya' => $r['biaya'],
            'tarif' => $r['tarif'],
            'giliran' => $r['giliran'],
            'tool' => $r['tool_dipakai'],
            'thinking_token' => $r['tok']['thinking'] ?? 0,
        ];

        // Jejak rantai disimpan kalau ada entri yang GAGAL. Tanpa ini,
        // putaran yang dijawab model cadangan terlihat sukses biasa, dan
        // "kenapa CEO tidak memakai deepseek-v4-pro" jadi pertanyaan yang
        // tidak bisa dijawab sesudahnya. Hanya yang error yang disimpan,
        // supaya barisnya tidak menggelembung di putaran yang normal.
        $gagal = array_values(array_filter(
            (array) ($r['jejak'] ?? []),
            fn ($j) => ($j['error'] ?? '') !== ''
        ));

        if ($gagal !== []) {
            $catatan['rantai_gagal'] = array_map(fn ($j) => [
                'model' => $j['model'] ?? '?',
                'http' => $j['http'] ?? 0,
                'error' => mb_substr((string) ($j['error'] ?? ''), 0, 200),
            ], array_slice($gagal, 0, 4));
        }

        if ($hasil['dipotong'] > 0) {
            $catatan['dipotong'] = $hasil['dipotong'];
        }

        if ($hasil['ditolak'] !== []) {
            $catatan['ditolak'] = array_slice($hasil['ditolak'], 0, 7);
        }

        if (in_array($hasil['aksi'], ['selesai', 'berhenti'], true)) {
            return $this->tutup(
                $goal,
                $hasil['aksi'] === 'selesai' ? AiGoal::STATUS_SELESAI : AiGoal::STATUS_BERHENTI,
                $catatan + ['penilaian' => $hasil['penilaian']],
            );
        }

        $dibuat = 0;
        $dikirim = 0;

        if ($hasil['aksi'] === 'rencana') {
            // Nomor urut melanjutkan yang sudah ada: putaran kedua boleh
            // menambah langkah tanpa menimpa nomor langkah putaran pertama.
            $urutan = (int) AiGoalStep::where('goal_id', $goal->id)->max('urutan');

            foreach ($hasil['langkah'] as $l) {
                $urutan++;
                $dibuat++;

                $karyawan = AiEmployee::where('code', $l['untuk'])->first();

                $step = AiGoalStep::create([
                    'goal_id' => $goal->id,
                    'employee_id' => $karyawan?->id,
                    'untuk_code' => $l['untuk'],
                    'urutan' => $urutan,
                    'pesan' => $l['pesan'],
                    'status' => AiGoalStep::STATUS_MENUNGGU,
                ]);

                if ($this->kirimLangkah($step, $ceo)) {
                    $dikirim++;
                }
            }
        }

        $catatan['langkah_dibuat'] = $dibuat;
        $catatan['langkah_dikirim'] = $dikirim;

        $goal->update([
            'status' => AiGoal::STATUS_JALAN,
            'penilaian' => $catatan,
            'error' => null,
            // Putaran berikutnya tidak jalan segera: langkahnya baru dikirim,
            // belum ada hasil yang bisa dinilai. Memanggil CEO lagi sekarang
            // hanya membayar thinking untuk membaca "masih jalan".
            'scheduled_at' => WaktuKantorAi::untukDatabase(
                WaktuKantorAi::sekarang()->addMinutes((int) config('kantor_ai.ceo.jeda_putaran_menit', 30))
            ),
        ]);

        $this->laporkan($goal, $ceo, $hasil, $catatan);

        return ['ok' => true, 'aksi' => $hasil['aksi'], 'alasan' => '', 'goal' => $goal->fresh()];
    }

    /**
     * Satu langkah jadi job, kalau karyawannya memang bisa menerimanya.
     *
     * Dikirim lewat Dispatcher::serahTerima supaya pemeriksaannya satu pintu
     * dengan serah terima biasa: alat pengirim, karyawan ada, karyawan aktif.
     */
    public function kirimLangkah(AiGoalStep $step, ?AiEmployee $ceo = null): bool
    {
        $ceo ??= $this->karyawan();

        if (! $ceo) {
            return false;
        }

        // Nomor tujuan dan langkah ikut ke job. Tanpa itu Designer dan
        // Publisher tidak bisa tahu mereka sedang mengerjakan konten yang
        // sama, dan baris `ai_contents` tidak punya induk.
        $r = $this->dispatcher->serahTerima(
            $ceo,
            $step->untuk_code,
            $step->pesan,
            null,
            null,
            ['goal_id' => $step->goal_id, 'step_id' => $step->id],
        );

        if (! $r['ok']) {
            // "nonaktif" dan "tidak ada" BUKAN kegagalan: Designer dan
            // Publisher memang baru ada di FASE 4. Langkahnya tetap menunggu,
            // dengan alasannya tercatat, dan dikirim begitu karyawannya aktif.
            $tunggu = str_contains($r['alasan'], 'nonaktif') || str_contains($r['alasan'], 'tidak ada');

            $step->update([
                'status' => $tunggu ? AiGoalStep::STATUS_MENUNGGU : AiGoalStep::STATUS_DITOLAK,
                'alasan' => mb_substr($r['alasan'], 0, 500),
            ]);

            return false;
        }

        $step->update([
            'status' => AiGoalStep::STATUS_DIKIRIM,
            'job_id' => $r['job']->id,
            'employee_id' => $r['job']->employee_id,
            'alasan' => null,
        ]);

        return true;
    }

    /**
     * Samakan status langkah dengan status job-nya.
     *
     * Tanpa ini CEO menilai keadaan yang sudah lewat: langkah tercatat
     * `dikirim` padahal job-nya sudah `done` sejak sejam lalu.
     */
    public function segarkanLangkah(AiGoal $goal): int
    {
        $berubah = 0;

        $steps = AiGoalStep::where('goal_id', $goal->id)
            ->whereIn('status', [AiGoalStep::STATUS_MENUNGGU, AiGoalStep::STATUS_DIKIRIM])
            ->get();

        foreach ($steps as $step) {
            // Langkah yang menunggu karyawan nonaktif: dicoba lagi, karena
            // karyawannya mungkin sudah aktif sejak putaran lalu.
            if ($step->status === AiGoalStep::STATUS_MENUNGGU && $step->job_id === null) {
                if ($this->kirimLangkah($step)) {
                    $berubah++;
                }

                continue;
            }

            $job = $step->job_id ? AiJob::find($step->job_id) : null;

            if (! $job) {
                continue;
            }

            $baru = match ($job->status) {
                AiJob::STATUS_DONE => AiGoalStep::STATUS_SELESAI,
                AiJob::STATUS_FAILED, AiJob::STATUS_EXPIRED, AiJob::STATUS_CANCELLED => AiGoalStep::STATUS_GAGAL,
                default => null,
            };

            if ($baru !== null && $baru !== $step->status) {
                $step->update([
                    'status' => $baru,
                    'alasan' => $job->error ? mb_substr((string) $job->error, 0, 500) : null,
                ]);
                $berubah++;
            }
        }

        return $berubah;
    }

    /**
     * Langkah dalam bentuk yang masuk ke prompt.
     *
     * Hasil job dipendekkan keras: yang CEO butuh tahu adalah apa yang jadi,
     * bukan seluruh keluaran karyawan. Ini juga yang menjaga biaya putaran
     * tidak tumbuh mengikuti panjang hasil kerja.
     *
     * @return array<int, array{urutan: int, untuk: string, status: string, pesan: string, hasil: string}>
     */
    public function ringkasLangkah(AiGoal $goal): array
    {
        $hasil = [];

        foreach ($goal->steps()->with('job')->get() as $step) {
            $ringkas = '';

            if ($step->job && is_array($step->job->output)) {
                $o = $step->job->output;
                $ringkas = trim(implode(' ', array_filter([
                    (string) ($o['type'] ?? ''),
                    (string) ($o['title'] ?? ''),
                ])));
            }

            if ($ringkas === '' && $step->alasan) {
                $ringkas = (string) $step->alasan;
            }

            $hasil[] = [
                'urutan' => (int) $step->urutan,
                'untuk' => (string) $step->untuk_code,
                'status' => (string) $step->status,
                'pesan' => mb_substr((string) $step->pesan, 0, 300),
                'hasil' => mb_substr($ringkas, 0, 200),
            ];
        }

        return $hasil;
    }

    /**
     * Tutup tujuan dan beri tahu Bayu.
     *
     * @param  array<string, mixed>  $catatan
     */
    private function tutup(AiGoal $goal, string $status, array $catatan): array
    {
        $goal->update([
            'status' => $status,
            'penilaian' => $catatan,
            'scheduled_at' => null,
            'selesai_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
        ]);

        $ceo = $this->karyawan();

        if ($ceo) {
            $kepala = $status === AiGoal::STATUS_SELESAI ? 'Tujuan selesai' : 'Tujuan dihentikan';
            $this->kirimKeBayu(
                $ceo,
                $goal,
                $kepala.': '.mb_substr((string) $goal->tujuan, 0, 200)
                    ."\n\n".(string) ($catatan['penilaian'] ?? $catatan['ringkas'] ?? '')
            );
        }

        return ['ok' => true, 'aksi' => $status, 'alasan' => '', 'goal' => $goal->fresh()];
    }

    /**
     * Laporan satu putaran ke Bayu.
     *
     * Yang dikirim ringkasnya saja, dan selalu termasuk apa yang TIDAK jadi:
     * langkah yang dipotong karena lewat 7, langkah yang ditolak karena
     * karyawannya tidak ada, langkah yang menunggu karena karyawannya belum
     * aktif. Rencana yang tidak utuh tanpa diberitahukan adalah rencana yang
     * tampak beres padahal tidak.
     *
     * @param  array<string, mixed>  $hasil
     * @param  array<string, mixed>  $catatan
     */
    private function laporkan(AiGoal $goal, AiEmployee $ceo, array $hasil, array $catatan): void
    {
        if ($hasil['aksi'] === 'tunggu') {
            // Tidak ada yang perlu dilaporkan: tidak ada yang berubah.
            return;
        }

        $baris = ['CEO, putaran '.$goal->putaran.'/'.$goal->maks_putaran.': '.$hasil['ringkas']];

        $menunggu = AiGoalStep::where('goal_id', $goal->id)
            ->where('status', AiGoalStep::STATUS_MENUNGGU)
            ->count();

        $baris[] = 'Langkah: '.($catatan['langkah_dibuat'] ?? 0).' dibuat, '
            .($catatan['langkah_dikirim'] ?? 0).' dikirim'
            .($menunggu > 0 ? ', '.$menunggu.' menunggu karyawannya aktif' : '');

        if (($hasil['dipotong'] ?? 0) > 0) {
            $baris[] = 'Dipotong '.$hasil['dipotong'].' langkah: batas '.AiGoal::MAKS_LANGKAH.' per tujuan.';
        }

        foreach (array_slice($hasil['ditolak'] ?? [], 0, 3) as $d) {
            $baris[] = 'Ditolak: '.$d;
        }

        $this->kirimKeBayu($ceo, $goal, implode("\n", $baris));
    }

    private function kirimKeBayu(AiEmployee $ceo, AiGoal $goal, string $teks): void
    {
        $chat = (string) ($goal->chat_id ?: config('kantor_ai.telegram.chat_id', ''));

        if ($chat === '') {
            return;
        }

        // Pakai bot CEO sendiri. Kalau tokennya belum ada di .env, pesannya
        // tidak terkirim dan itu memang kelihatan di log -- bukan diam-diam
        // keluar dari bot karyawan lain (pelajaran FASE 2, D-068).
        $this->tg->kirimPesan($teks, $chat, $ceo->code);
    }

    /**
     * Tool BACA satu-satunya. Tidak ada tool yang menulis.
     *
     * Yang dikembalikan ringkas dan tanpa data pribadi: tidak ada nomor HP,
     * tidak ada isi `finance_*` (aturan keras #8).
     *
     * @param  array<string, mixed>  $arg
     */
    public function jalankanTool(string $nama, array $arg, ?AiEmployee $karyawan = null): string
    {
        if ($nama !== SkemaCeo::TOOL_BACA) {
            return 'tool tidak dikenal: '.mb_substr($nama, 0, 40);
        }

        // Diperiksa DI SINI juga, bukan hanya waktu menawarkan: pemanggil lain
        // bisa memanggil method ini langsung, dan izin yang hanya diperiksa di
        // satu tempat adalah izin yang bisa dilewati.
        $karyawan ??= $this->karyawan();

        if (! $karyawan || ! Alat::punya($karyawan, Alat::BACA_BAYTASKS)) {
            return 'tool ditolak: '.Alat::alasanTolak($karyawan ?? new AiEmployee, Alat::BACA_BAYTASKS);
        }

        $apa = strtolower(trim((string) ($arg['apa'] ?? '')));

        return match ($apa) {
            'tugas' => $this->bacaTugas(),
            'ide' => $this->bacaIde(),
            'job' => $this->bacaJob(),
            'karyawan' => $this->bacaKaryawan(),
            default => 'pilihan "apa" tidak dikenal. Yang ada: tugas, ide, job, karyawan.',
        };
    }

    private function bacaTugas(): string
    {
        $tugas = Task::whereNull('completed_at')
            ->orderByRaw('due_at IS NULL, due_at')
            ->limit(15)
            ->get(['id', 'title', 'due_at']);

        if ($tugas->isEmpty()) {
            return 'Tidak ada tugas terbuka.';
        }

        $baris = $tugas->map(fn ($t) => '#'.$t->id.' '.mb_substr((string) $t->title, 0, 90)
            .($t->due_at ? ' (jatuh tempo '.$t->due_at.')' : ''));

        return 'Tugas terbuka ('.$tugas->count()."):\n".$baris->implode("\n");
    }

    private function bacaIde(): string
    {
        // Kolomnya `text`, bukan `title`: `ideas` tabel lama BayTasks.
        $ide = Idea::orderByDesc('id')->limit(15)->get(['id', 'text', 'status']);

        if ($ide->isEmpty()) {
            return 'Belum ada ide tersimpan.';
        }

        return 'Ide terbaru ('.$ide->count()."):\n"
            .$ide->map(fn ($i) => '#'.$i->id.' ['.($i->status ?: '-').'] '
                .mb_substr((string) $i->text, 0, 90))->implode("\n");
    }

    private function bacaJob(): string
    {
        $tanggal = now('Asia/Jakarta')->toDateString();

        $job = AiJob::with('employee')
            ->whereDate('created_at', $tanggal)
            ->orderByDesc('id')
            ->limit(15)
            ->get(['id', 'employee_id', 'status', 'source']);

        if ($job->isEmpty()) {
            return 'Belum ada job hari ini.';
        }

        return 'Job hari ini ('.$job->count()."):\n"
            .$job->map(fn ($j) => '#'.$j->id.' '.($j->employee->code ?? '?').' '.$j->status)->implode("\n");
    }

    private function bacaKaryawan(): string
    {
        $k = AiEmployee::orderBy('id')->get(['code', 'name', 'is_active', 'role']);

        return "Karyawan:\n".$k->map(fn ($e) => $e->code.' — '.$e->name
            .($e->is_active ? ' (aktif)' : ' (NONAKTIF)')
            .': '.mb_substr((string) $e->role, 0, 80))->implode("\n");
    }

    /**
     * Kode karyawan yang boleh jadi tujuan langkah, beserta aktif atau belum.
     *
     * Yang NONAKTIF ikut masuk: rencana untuk Designer harus bisa ditulis
     * sekarang walaupun Designer baru hidup di FASE 4. Yang menolak
     * pengirimannya adalah Dispatcher, bukan daftar ini. Tapi statusnya
     * disebutkan, supaya CEO tidak menaruh seluruh rencana di karyawan yang
     * belum bisa bekerja.
     *
     * @return array<string, bool> code => aktif
     */
    public function kodeKaryawanLain(): array
    {
        $hasil = [];

        foreach (AiEmployee::where('code', '!=', 'ceo')->orderBy('id')->get(['code', 'is_active']) as $e) {
            $hasil[strtolower((string) $e->code)] = (bool) $e->is_active;
        }

        return $hasil;
    }
}
