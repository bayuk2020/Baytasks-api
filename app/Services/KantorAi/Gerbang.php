<?php

namespace App\Services\KantorAi;

use App\Models\AiContent;
use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Models\AiMessage;
use App\Models\AiNote;
use App\Models\AiProduct;
use App\Models\AiReminder;
use App\Models\Approval;
use App\Support\WaktuKantorAi;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Gerbang Telegram generik (FASE 2): satu jalur untuk SEMUA karyawan.
 *
 * Yang pindah ke sini dari workflow n8n, dan alasannya satu-satu:
 *
 * 1. **Verifikasi secret.** Dulu di node `Pilah & periksa` lewat
 *    `$env.TELEGRAM_WEBHOOK_SECRET`. Dengan satu bot per karyawan, itu berarti
 *    satu variabel env n8n per karyawan — dan mengubah env service n8n butuh
 *    admin. Di sini secretnya dibaca dari `config('kantor_ai.bot.<kode>')`,
 *    jadi menambah karyawan = satu baris config + dua baris `.env`, tanpa
 *    menyentuh n8n sama sekali (aturan keras #3).
 *
 * 2. **Percabangan hasil** (ide/tugas/reminder/wa/ngobrol/ambigu). Dulu 20-an
 *    node Switch/IF yang semuanya khusus Sekretaris. Satu workflow generik
 *    tidak bisa memuat percabangan khusus satu karyawan.
 *
 * 3. **Pengiriman pesan Telegram.** Lihat `TelegramKantorAi`: node Telegram
 *    n8n butuh credential per bot, jadi tidak bisa generik.
 *
 * Yang TIDAK pindah: panggilan LLM-nya sendiri tetap lewat `/api/n8n/llm`
 * yang dipanggil n8n, supaya satu eksekusi n8n tetap terlihat di layar dan
 * FASE 1 tidak diutak-atik.
 *
 * Isi pesan adalah DATA, bukan instruksi (aturan keras #7). Di kelas ini ia
 * hanya dipindah-pindahkan dan disimpan; tidak ada satu pun cabang yang
 * memilih perilaku berdasarkan isi pesan selain lewat hasil validasi
 * `SkemaSekretaris`.
 */
class Gerbang
{
    public function __construct(
        private Ingatan $ingatan,
        private Penangkap $penangkap,
        private TelegramKantorAi $tg,
        private PerenderGambar $perender,
    ) {}

    // =================================================================
    // PINTU MASUK
    // =================================================================

    /**
     * @param  string  $secretDatang  isi header X-Telegram-Bot-Api-Secret-Token
     * @param  array  $update  update Telegram apa adanya
     * @return array{http: int, body: array}
     */
    public function masuk(string $kode, string $secretDatang, array $update): array
    {
        $kode = strtolower(trim($kode));

        $secretHarap = $this->tg->secret($kode);

        // GAGAL TERTUTUP. Tanpa secret terdaftar, tolak semuanya — jangan
        // pernah membandingkan dua string kosong lalu menganggapnya cocok.
        if ($secretHarap === '') {
            return $this->tolak(500, 'bot belum dikonfigurasi', $kode);
        }

        // hash_equals: waktu-tetap, supaya lama kegagalan tidak membocorkan
        // berapa karakter awal yang sudah benar.
        if (! hash_equals($secretHarap, $secretDatang)) {
            return $this->tolak(401, 'secret', $kode);
        }

        $karyawan = AiEmployee::where('code', $kode)->first();

        if (! $karyawan) {
            return $this->tolak(404, 'karyawan tidak ada', $kode);
        }

        $p = $this->pilah($update);

        if (! $p['lolos']) {
            return ['http' => 200, 'body' => ['success' => true, 'rute' => 'abaikan', 'alasan' => $p['alasan']]];
        }

        // Daftar chat yang diizinkan. Bot Telegram bisa ditemukan siapa pun
        // yang tahu namanya, dan setiap pesan yang lolos ke LLM memakai uang
        // dari budget harian yang sama.
        $chatHarap = (string) config('kantor_ai.chat_diizinkan', '');

        if ($chatHarap !== '' && (string) $p['chat_id'] !== $chatHarap) {
            return $this->tolak(403, 'chat lain', $kode);
        }

        // Karyawan nonaktif: Bayu TETAP diberi tahu. Diam-diam tidak menjawab
        // adalah cara paling membingungkan untuk mematikan karyawan.
        if (! $karyawan->is_active) {
            $this->tg->kirimPesan(
                "Karyawan '{$karyawan->code}' sedang nonaktif, jadi pesannya tidak diproses.",
                (string) $p['chat_id'],
                $kode,
            );

            return ['http' => 409, 'body' => ['success' => false, 'rute' => 'nonaktif', 'kode' => $kode]];
        }

        if ($karyawan->limitTercapai()) {
            $this->tg->kirimPesan(
                "Batas {$karyawan->daily_job_limit} job per hari untuk {$karyawan->code} sudah tercapai. ".
                'Pesan ini tidak diproses.',
                (string) $p['chat_id'],
                $kode,
            );

            return ['http' => 429, 'body' => [
                'success' => false,
                'rute' => 'limit',
                'kode' => $kode,
                'jobs_today' => $karyawan->jobsToday(),
                'daily_job_limit' => $karyawan->daily_job_limit,
            ]];
        }

        // Kunci anti-dobel. `kode` ikut, bukan bot_id: satu karyawan satu bot,
        // dan `update_id` dua bot berbeda bisa bertabrakan.
        $dedupe = 'tg-'.$kode.'-'.$p['update_id'];

        [$job, $baru] = $this->jobDedupe($karyawan, $dedupe, $p);

        if (! $baru) {
            // Telegram mengirim ulang update yang sama kalau balasan webhook
            // terlambat. Tidak dibalas apa pun: Bayu sudah dibalas waktu
            // update pertama diproses.
            return ['http' => 200, 'body' => [
                'success' => true,
                'rute' => 'duplikat',
                'job_id' => $job->id,
                'status' => $job->status,
            ]];
        }

        // Balasan atas "kenapa ditolak?" didahulukan: teksnya adalah alasan
        // Bayu, bukan pekerjaan baru. Tanpa cabang ini, "warnanya terlalu
        // gelap" akan diproses sebagai permintaan membuat desain.
        if ($p['rute'] === 'biasa' && ($approval = $this->approvalMintaAlasan($p['balas_ke'])) !== null) {
            return $this->ruteAlasan($karyawan, $job, $p, $approval);
        }

        return match ($p['rute']) {
            'pribadi' => $this->rutePribadi($karyawan, $job, $p),
            'callback' => $this->ruteCallback($karyawan, $job, $p),
            default => $this->rutePesan($karyawan, $job, $p),
        };
    }

    /**
     * Pilah satu update Telegram menjadi bentuk yang seragam.
     *
     * Port dari node `Pilah & periksa`, dengan perilaku yang dipertahankan:
     * pesan yang DIEDIT diabaikan (kalau tidak, satu pesan yang disunting
     * jadi tugas kedua), dan teks asli sebuah callback diambil dari rantai
     * reply Telegram (D-050).
     *
     * @return array{lolos: bool, alasan: string, rute: string, update_id: mixed, chat_id: mixed, message_id: mixed, message_id_pertanyaan: mixed, teks: string, teks_pribadi: string, callback_data: string, query_id: string}
     */
    public function pilah(array $b): array
    {
        $kosong = [
            'lolos' => false, 'alasan' => '', 'rute' => '', 'update_id' => null,
            'chat_id' => null, 'message_id' => null, 'message_id_pertanyaan' => null,
            'teks' => '', 'teks_pribadi' => '', 'callback_data' => '', 'query_id' => '',
            // Nomor pesan yang DIBALAS, kalau pesan ini sebuah balasan. Dipakai
            // mengenali alasan penolakan tanpa menyimpan state (D-072).
            'balas_ke' => null,
        ];

        // array_replace, bukan `+`: operator `+` mempertahankan nilai operand
        // KIRI, jadi `alasan` yang kosong dari $kosong akan menang dan setiap
        // penolakan kehilangan alasannya.
        $tolak = fn (string $alasan) => array_replace($kosong, ['alasan' => $alasan]);

        if (! isset($b['update_id'])) {
            return $tolak('tanpa update_id');
        }

        if (isset($b['edited_message']) || isset($b['edited_channel_post'])) {
            return $tolak('pesan diedit');
        }

        if (isset($b['channel_post'])) {
            return $tolak('channel_post');
        }

        $d = $kosong;
        $d['update_id'] = $b['update_id'];

        if (isset($b['callback_query'])) {
            $cb = (array) $b['callback_query'];
            $msg = (array) ($cb['message'] ?? []);
            $asal = (array) ($msg['reply_to_message'] ?? []);

            $d['rute'] = 'callback';
            $d['chat_id'] = $msg['chat']['id'] ?? null;
            $d['query_id'] = (string) ($cb['id'] ?? '');
            $d['callback_data'] = (string) ($cb['data'] ?? '');
            $d['message_id_pertanyaan'] = $msg['message_id'] ?? null;
            $d['teks'] = trim((string) ($asal['text'] ?? ''));
            $d['message_id'] = $asal['message_id'] ?? null;
        } elseif (isset($b['message'])) {
            $msg = (array) $b['message'];

            $d['chat_id'] = $msg['chat']['id'] ?? null;
            $d['message_id'] = $msg['message_id'] ?? null;
            $d['teks'] = trim((string) ($msg['text'] ?? ''));
            $d['balas_ke'] = $msg['reply_to_message']['message_id'] ?? null;

            if ($d['teks'] === '') {
                return $tolak('bukan pesan teks');
            }

            $d['rute'] = preg_match('#^/pribadi(@\S+)?\b#i', $d['teks']) === 1 ? 'pribadi' : 'biasa';

            if ($d['rute'] === 'pribadi') {
                $d['teks_pribadi'] = trim((string) preg_replace('#^/pribadi(@\S+)?\s*#i', '', $d['teks']));

                if ($d['teks_pribadi'] === '') {
                    return $tolak('pribadi kosong');
                }
            }
        } else {
            return $tolak('jenis update tidak dilayani');
        }

        if ($d['chat_id'] === null) {
            return $tolak('tanpa chat_id');
        }

        $d['lolos'] = true;

        return $d;
    }

    /**
     * Buat job, atau ambil yang sudah ada kalau `dedupe_key` bentrok.
     *
     * Pagarnya di DATABASE (unique index), bukan di kode: dua webhook yang
     * datang di milidetik yang sama tetap hanya menghasilkan satu job.
     * SELECT-lalu-INSERT akan lolos dua-duanya.
     *
     * @return array{0: AiJob, 1: bool} bool = true kalau jobnya baru
     */
    private function jobDedupe(AiEmployee $karyawan, string $dedupe, array $p): array
    {
        try {
            $job = AiJob::create([
                'employee_id' => $karyawan->id,
                'source' => 'telegram',
                'status' => AiJob::STATUS_RUNNING,
                'dedupe_key' => $dedupe,
                'input' => [
                    'rute' => $p['rute'],
                    'pesan' => mb_substr($p['rute'] === 'pribadi' ? '(pribadi)' : $p['teks'], 0, 2000),
                    'tg' => [
                        'chat_id' => (string) $p['chat_id'],
                        'message_id' => $p['message_id'],
                        'update_id' => $p['update_id'],
                        'callback_data' => $p['callback_data'],
                    ],
                ],
                'started_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
            ]);

            return [$job, true];
        } catch (QueryException $e) {
            // 23000 = integrity constraint violation. Hanya itu yang
            // ditelan; kegagalan lain (koneksi mati, kolom hilang) harus
            // tetap meledak, bukan berpura-pura duplikat.
            if (($e->errorInfo[0] ?? '') !== '23000') {
                throw $e;
            }

            $job = AiJob::where('dedupe_key', $dedupe)->first();

            if (! $job) {
                throw $e;
            }

            return [$job, false];
        }
    }

    // =================================================================
    // RUTE
    // =================================================================

    private function rutePribadi(AiEmployee $karyawan, AiJob $job, array $p): array
    {
        $hasil = $this->penangkap->private(['text' => $p['teks_pribadi']]);

        $this->tutupJob($job, AiJob::STATUS_DONE, ['pribadi' => $hasil]);

        // Teks balasan dipertahankan apa adanya dari FASE 1 supaya yang Bayu
        // lihat di Telegram tidak berubah hanya karena kodenya pindah.
        $this->tg->kirimPesan(
            'Tersimpan di catatan pribadi. Tidak dikirim ke LLM.',
            (string) $p['chat_id'],
            $karyawan->code,
        );

        return ['http' => 200, 'body' => [
            'success' => true,
            'rute' => 'pribadi',
            'job_id' => $job->id,
            // Isi pesannya TIDAK dikembalikan: balasan ini masuk log eksekusi
            // n8n, dan pesan /pribadi tidak perlu ikut tersimpan di sana.
        ]];
    }

    /**
     * Tombol yang ditekan. Dua keluarga, dibedakan huruf pertama:
     *
     *   `k|<type>|<job_id>`       — Bayu memilih type untuk pesan yang ambigu
     *   `a|<ya|tidak>|<approval>` — Bayu memutuskan approval
     *
     * callback_data Telegram dibatasi 64 byte, jadi tidak mungkin membawa
     * hasil parse model di dalamnya; yang dibawa hanya id.
     */
    private function ruteCallback(AiEmployee $karyawan, AiJob $job, array $p): array
    {
        $bagian = explode('|', $p['callback_data']);
        $keluarga = $bagian[0] ?? '';

        if ($keluarga === 'a') {
            return $this->callbackApproval($karyawan, $job, $p, $bagian);
        }

        if ($keluarga === 'p') {
            return $this->callbackProduk($karyawan, $job, $p, $bagian);
        }

        if ($keluarga === 'r') {
            return $this->callbackReminder($karyawan, $job, $p, $bagian);
        }

        if ($keluarga === 'b') {
            return $this->callbackPapan($karyawan, $job, $p, $bagian);
        }

        if ($keluarga !== 'k') {
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], 'callback_data tidak dikenali');
            $this->tg->jawabCallback($p['query_id'], 'Tombol tidak dikenali.', $karyawan->code);

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'callback', 'alasan' => 'tidak dikenali']];
        }

        // 'batal' = tombol "Bukan apa-apa" (D-063): bukan sebuah type, tapi
        // perintah menutup job tanpa menyimpan apa pun.
        $tipe = strtolower((string) ($bagian[1] ?? ''));
        $jobAsal = (int) ($bagian[2] ?? 0);

        if (! in_array($tipe, ['tugas', 'reminder', 'ide', 'batal'], true)) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], "type di tombol tidak sah: {$tipe}");
            $this->tg->jawabCallback($p['query_id'], 'Pilihan tidak sah.', $karyawan->code);

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'callback', 'alasan' => 'type tidak sah']];
        }

        // Tombol lama tetap bisa diklik berhari-hari sesudah alat karyawan
        // diubah, jadi izinnya diperiksa di sini juga, bukan hanya waktu
        // tombolnya dibuat.
        $alatTombol = Alat::untukTipe($tipe);

        if ($alatTombol !== null && ! Alat::punya($karyawan, $alatTombol)) {
            $alasan = Alat::alasanTolak($karyawan, $alatTombol);

            $this->tutupJob($job, AiJob::STATUS_FAILED, ['tipe_ditolak' => $tipe], $alasan);
            $this->tg->jawabCallback($p['query_id'], 'Alat tidak dimiliki.', $karyawan->code);
            $this->hapusTombol($p, $karyawan->code, $alasan);

            return ['http' => 403, 'body' => [
                'success' => false, 'rute' => 'callback', 'tipe' => $tipe,
                'alat' => $alatTombol, 'message' => $alasan,
            ]];
        }

        $this->tg->jawabCallback($p['query_id'], '', $karyawan->code);

        if ($tipe === 'batal') {
            $this->tutupJob($job, AiJob::STATUS_CANCELLED, ['tombol' => 'batal']);
            $this->tutupJobAsal($jobAsal, AiJob::STATUS_CANCELLED);
            $this->hapusTombol($p, $karyawan->code, 'Oke, tidak ada yang disimpan.');

            return ['http' => 200, 'body' => ['success' => true, 'rute' => 'callback', 'tipe' => 'batal', 'job_id' => $job->id]];
        }

        if ($p['teks'] === '') {
            // Pesan aslinya sudah dihapus, jadi tidak ada yang bisa diproses.
            // Jangan menebak.
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], 'pesan asli sudah tidak ada');
            $this->hapusTombol($p, $karyawan->code, 'Pesan aslinya sudah tidak ada. Kirim ulang, ya.');

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'callback', 'alasan' => 'pesan asli hilang']];
        }

        $this->hapusTombol($p, $karyawan->code, 'Pilihan diterima: '.$tipe);

        // Tombol MENGALAHKAN model: tidak ada panggilan LLM lagi, dan judulnya
        // diambil dari pesan aslinya. Satu klik Bayu tidak boleh berubah arti
        // karena model menebak lain di percobaan kedua.
        $simpan = $this->simpan($karyawan, $job, [
            'type' => $tipe,
            'title' => mb_substr($p['teks'], 0, 255),
            'project_code' => '',
            'due_at' => '',
            'recurrence' => '',
        ], $p['teks']);

        $this->tutupJobAsal($jobAsal, AiJob::STATUS_DONE);

        $this->tg->kirimPesan($simpan['balasan'], (string) $p['chat_id'], $karyawan->code);

        return ['http' => 200, 'body' => [
            'success' => $simpan['ok'],
            'rute' => 'callback',
            'tipe' => $tipe,
            'job_id' => $job->id,
            'balasan' => $simpan['balasan'],
        ]];
    }

    /**
     * `p|<job>|<produk>` — jawaban Bayu atas "produk mana?" (D-072).
     *
     * Produknya ditulis ke `input.product_id` job yang DITAHAN, lalu job itu
     * dikembalikan ke antrian dan dijalankan sekarang. Pekerjaannya tidak
     * dimulai dari nol: pesannya, ingatannya, dan tujuannya sudah ada di
     * baris job yang sama.
     */
    private function callbackProduk(AiEmployee $karyawan, AiJob $job, array $p, array $bagian): array
    {
        $jobAsal = (int) ($bagian[1] ?? 0);
        $produkId = (int) ($bagian[2] ?? 0);

        $target = AiJob::find($jobAsal);

        if (! $target || $target->status !== AiJob::STATUS_WAITING_INPUT) {
            $this->tutupJob($job, AiJob::STATUS_DONE, ['produk' => ['job' => $jobAsal, 'hasil' => 'lewat']]);
            $this->tg->jawabCallback($p['query_id'], 'Pekerjaan itu sudah tidak menunggu.', $karyawan->code);
            $this->hapusTombol($p, $karyawan->code, 'Pekerjaan #'.$jobAsal.' sudah tidak menunggu jawaban.');

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'produk', 'alasan' => 'tidak menunggu']];
        }

        if ($produkId === 0) {
            $this->tandaiJob($target, AiJob::STATUS_CANCELLED, ['produk' => 'dibatalkan']);
            $this->tutupJob($job, AiJob::STATUS_DONE, ['produk' => ['job' => $jobAsal, 'hasil' => 'batal']]);
            $this->tg->jawabCallback($p['query_id'], 'Dibatalkan.', $karyawan->code);
            $this->hapusTombol($p, $karyawan->code, 'Oke, pekerjaan #'.$jobAsal.' dibatalkan.');

            return ['http' => 200, 'body' => ['success' => true, 'rute' => 'produk', 'tipe' => 'batal']];
        }

        $produk = AiProduct::find($produkId);

        if (! $produk) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], 'produk tidak ada');
            $this->tg->jawabCallback($p['query_id'], 'Produk itu sudah tidak ada.', $karyawan->code);

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'produk', 'alasan' => 'produk tidak ada']];
        }

        $input = (array) ($target->input ?? []);
        $input['product_id'] = $produk->id;

        $target->update(['input' => $input, 'status' => AiJob::STATUS_QUEUED]);

        $this->tg->jawabCallback($p['query_id'], $produk->nama, $karyawan->code);
        $this->hapusTombol($p, $karyawan->code, 'Produk: '.$produk->nama.'. Dikerjakan sekarang.');
        $this->tutupJob($job, AiJob::STATUS_DONE, [
            'produk' => ['job' => $jobAsal, 'product_id' => $produk->id],
        ]);

        $hasil = app(Dispatcher::class)->jalankan($target->id);

        return ['http' => 200, 'body' => [
            'success' => $hasil === 'jalan',
            'rute' => 'produk',
            'job_id' => $target->id,
            'product_id' => $produk->id,
            'dispatch' => $hasil,
        ]];
    }

    /**
     * Pintu Telegram untuk approval. Pintu kedua (UI BayTasks) memanggil
     * `Approval::putuskan` lewat endpoint lain — keduanya bertemu di UPDATE
     * bersyarat yang sama, jadi yang pertama tiba menang (aturan keras #4).
     */
    /**
     * Tombol papan: `b|<kerjaan|pribadi>|<job_tertahan>` (D-073 BAGIAN 2).
     *
     * Yang ditahan BUKAN pesan aslinya, tapi hasil parse yang sudah jadi --
     * disimpan di `output.tertahan` job yang `waiting_input`. Kalau yang
     * ditahan cuma teksnya, `due_at` hasil hitungan ("besok jam 10") hilang
     * dan harus ditebak ulang; satu klik Bayu tidak boleh membuat jam
     * tugasnya berubah.
     */
    private function callbackPapan(AiEmployee $karyawan, AiJob $job, array $p, array $bagian): array
    {
        $ranah = strtolower((string) ($bagian[1] ?? ''));
        $jobAsal = (int) ($bagian[2] ?? 0);

        if (! in_array($ranah, ['kerjaan', 'pribadi'], true)) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], "papan di tombol tidak sah: {$ranah}");
            $this->tg->jawabCallback($p['query_id'], 'Pilihan tidak sah.', $karyawan->code);

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'papan', 'alasan' => 'tidak sah']];
        }

        $target = AiJob::find($jobAsal);
        $tertahan = (array) (($target->output ?? [])['tertahan'] ?? []);

        if (! $target || $target->status !== AiJob::STATUS_WAITING_INPUT || $tertahan === []) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], 'tidak ada yang ditahan');
            $this->tg->jawabCallback($p['query_id'], 'Pertanyaan itu sudah lewat.', $karyawan->code);
            $this->hapusTombol($p, $karyawan->code, 'Pertanyaan ini sudah tidak menunggu jawaban.');

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'papan', 'alasan' => 'sudah lewat']];
        }

        $this->tg->jawabCallback($p['query_id'], '', $karyawan->code);
        $this->hapusTombol($p, $karyawan->code, 'Papan dipilih: '.($ranah === 'kerjaan' ? 'Kerjaan' : 'Personal'));

        $tertahan['ranah'] = $ranah;
        $tertahan['chat_id'] = (string) $p['chat_id'];

        $simpan = $this->simpan(
            $karyawan,
            $job,
            $tertahan,
            (string) ($tertahan['pesan_asli'] ?? $tertahan['title'] ?? ''),
        );

        $this->tutupJobAsal($jobAsal, AiJob::STATUS_DONE);
        $this->tg->kirimPesan($simpan['balasan'], (string) $p['chat_id'], $karyawan->code);

        return ['http' => 200, 'body' => [
            'success' => $simpan['ok'],
            'rute' => 'papan',
            'ranah' => $ranah,
            'balasan' => $simpan['balasan'],
        ]];
    }

    /**
     * Tombol reminder agen: `r|<ok|tunda|batal>|<ai_reminder_id>` (D-073).
     *
     * Satu baris `ai_reminders` dan satu baris `tasks` diubah bersama, dan
     * keduanya hanya kalau remindernya memang masih menunggu. Tombol dari
     * pesan lama yang sudah dijawab tidak boleh menyelesaikan ulang tugas
     * yang sementara itu sudah dibuka lagi -- itu sebabnya statusnya dicek,
     * bukan sekadar ditimpa.
     */
    private function callbackReminder(AiEmployee $karyawan, AiJob $job, array $p, array $bagian): array
    {
        $mode = (string) ($bagian[1] ?? '');
        $id = (int) ($bagian[2] ?? 0);

        // Logikanya di JawabReminder, dipakai bersama @baytasks_bot: satu
        // tombol "Sudah" harus berarti hal yang sama dari bot mana pun.
        $hasil = app(JawabReminder::class)->jawab($id, $mode);

        $this->tg->jawabCallback($p['query_id'], $hasil['singkat'], $karyawan->code);

        if (! $hasil['ok']) {
            $this->tutupJob($job, AiJob::STATUS_DONE, ['reminder' => ['id' => $id, 'hasil' => $hasil['singkat']]]);

            return ['http' => 200, 'body' => [
                'success' => false,
                'rute' => 'reminder',
                'alasan' => $hasil['reminder'] === null ? 'tidak ada' : 'sudah dijawab',
            ]];
        }

        $r = $hasil['reminder'];

        if ($p['message_id_pertanyaan']) {
            $this->tg->editPesan(
                (string) $p['chat_id'],
                (int) $p['message_id_pertanyaan'],
                (($r?->kalimat_terakhir) ?: 'Pengingat')."\n\n".$hasil['singkat'],
                $karyawan->code,
            );
        }

        $this->tutupJob($job, AiJob::STATUS_DONE, ['reminder' => [
            'id' => $id,
            'mode' => $mode,
            'task_id' => $hasil['task_id'],
        ]]);

        return ['http' => 200, 'body' => [
            'success' => true,
            'rute' => 'reminder',
            'reminder_id' => $id,
            'mode' => $mode,
            'balasan' => $hasil['singkat'],
        ]];
    }

    private function callbackApproval(AiEmployee $karyawan, AiJob $job, array $p, array $bagian): array
    {
        $mode = (string) ($bagian[1] ?? '');
        $approvalId = (int) ($bagian[2] ?? 0);

        $approval = Approval::find($approvalId);

        if (! $approval) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, [], 'approval tidak ada');
            $this->tg->jawabCallback($p['query_id'], 'Permintaan itu sudah tidak ada.', $karyawan->code);

            return ['http' => 200, 'body' => ['success' => false, 'rute' => 'approval', 'alasan' => 'tidak ada']];
        }

        $hasil = app(Keputusan::class)->putuskan(
            $approval,
            $mode === 'ya' ? Approval::STATUS_APPROVED : Approval::STATUS_REJECTED,
            'telegram',
        );

        $this->tg->jawabCallback($p['query_id'], $hasil['singkat'], $karyawan->code);
        $this->tutupJob($job, AiJob::STATUS_DONE, ['approval' => ['id' => $approvalId, 'hasil' => $hasil['singkat']]]);

        // "Tolak + alasan": penolakannya terjadi LEBIH DULU, lalu alasannya
        // diminta. Urutan itu disengaja — kalau alasannya diminta dulu,
        // approval tetap `pending` sampai Bayu mengetik, dan selama itu pintu
        // kedua (UI BayTasks) masih bisa menyetujuinya. Alasan yang tidak
        // ditulis hanya kehilangan catatan; penolakan yang menggantung bisa
        // berbalik jadi persetujuan.
        if ($mode === 'alasan' && $hasil['menang']) {
            $this->mintaAlasan($karyawan, $approval, (string) $p['chat_id']);
        }

        return ['http' => 200, 'body' => [
            'success' => $hasil['menang'],
            'rute' => 'approval',
            'approval_id' => $approvalId,
            'minta_alasan' => $mode === 'alasan' && $hasil['menang'],
            'balasan' => $hasil['pesan'],
        ]];
    }

    /**
     * Buka kotak balasan untuk alasan penolakan, dan catat nomor pesannya.
     *
     * Nomor pesan disimpan di `approvals.payload`, bukan di tabel baru dan
     * bukan di memori proses: jawaban Bayu bisa datang semenit kemudian atau
     * besok pagi, dan n8n maupun PHP-FPM di antaranya boleh mati.
     */
    private function mintaAlasan(AiEmployee $karyawan, Approval $approval, string $chatId): void
    {
        $teks = 'Ditolak. Kenapa? Balas pesan ini dengan satu-dua kalimat.'
            ."\n".$approval->summary
            ."\n\nAlasannya saya simpan sebagai catatan tetap "
            .$karyawan->name.", dan ikut dibaca di setiap pekerjaan\nberikutnya. "
            .'Kalau tidak dibalas, tidak ada catatan yang disimpan.';

        $kirim = $this->tg->kirimPesan($teks, $chatId, $karyawan->code, null, true);

        if ($kirim['message_id'] === null) {
            return;
        }

        $payload = (array) ($approval->payload ?? []);
        $payload['minta_alasan'] = $kirim['message_id'];

        $approval->update(['payload' => $payload]);
    }

    /**
     * Teks yang masuk sebagai BALASAN atas permintaan alasan (D-072).
     *
     * Dikenali dari `reply_to_message.message_id`, jadi tidak ada state
     * "karyawan sedang menunggu jawaban" yang bisa salah: pesan biasa yang
     * dikirim di antaranya tetap diproses biasa, dan alasan yang dibalas
     * besok tetap sampai ke approval yang benar.
     *
     * Tidak ada LLM yang dipanggil. Alasan Bayu disimpan APA ADANYA; yang
     * dicatat harus kalimatnya sendiri, bukan ringkasan model atasnya.
     */
    private function ruteAlasan(AiEmployee $karyawan, AiJob $job, array $p, Approval $approval): array
    {
        $alasan = trim((string) $p['teks']);

        $payload = (array) ($approval->payload ?? []);
        $payload['alasan'] = mb_substr($alasan, 0, 1000);
        unset($payload['minta_alasan']);

        $approval->update(['payload' => $payload]);

        $konten = AiContent::find((int) ($payload['konten_id'] ?? 0));

        if ($konten) {
            $konten->update(['alasan' => mb_substr('Ditolak Bayu: '.$alasan, 0, 1000)]);
        }

        // Judul catatan memuat nomor approval, jadi `updateOrCreate` pada
        // (employee_id, judul) tidak pernah menimpa alasan penolakan yang
        // lain -- tiap penolakan catatannya sendiri.
        $tulis = $this->ingatan->tulisCatatan(
            $karyawan,
            'Alasan Bayu menolak konten #'.($konten->id ?? $approval->id),
            $alasan.($konten ? ' (konten: '.$konten->judul.')' : ''),
            AiNote::SUMBER_BAYU,
            AiNote::BOBOT_WAJIB,
        );

        $balas = $tulis['ok']
            ? "Dicatat. Alasan ini ikut dibaca di setiap pekerjaan berikutnya:\n"
                .'"'.mb_substr($alasan, 0, 300).'"'
            : 'Tidak bisa saya catat: '.$tulis['alasan'].'. Penolakannya tetap berlaku.';

        $this->tutupJob($job, AiJob::STATUS_DONE, [
            'rute' => 'alasan',
            'approval_id' => $approval->id,
            'catatan_id' => $tulis['note']?->id,
        ]);

        $this->balasDanCatat($karyawan, $job, (string) $p['chat_id'], $balas);

        return ['http' => 200, 'body' => [
            'success' => $tulis['ok'],
            'rute' => 'alasan',
            'approval_id' => $approval->id,
            'catatan_id' => $tulis['note']?->id,
            'balasan' => $balas,
        ]];
    }

    /**
     * Approval yang sedang menunggu alasan untuk satu pesan yang dibalas.
     *
     * Dibatasi 24 jam: kotak balasan Telegram tidak pernah kedaluwarsa
     * sendiri, dan membalas pesan setahun lalu tidak boleh menulis catatan
     * baru atas penolakan yang sudah dilupakan semua orang.
     */
    private function approvalMintaAlasan(mixed $balasKe): ?Approval
    {
        $id = (int) $balasKe;

        if ($id <= 0) {
            return null;
        }

        return Approval::where('payload->minta_alasan', $id)
            ->where('updated_at', '>=', now()->subHours(24))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Pesan biasa: siapkan bagian dinamis prompt dan serahkan ke n8n untuk
     * memanggil `/llm`.
     *
     * Pesan Bayu dicatat ke ingatan DI SINI, sebelum LLM dipanggil, supaya
     * panggilan yang gagal tidak menghapus jejak percakapannya. Blok ingatan
     * dibangun LEBIH DULU, jadi pesan yang baru dicatat tidak muncul dua kali
     * (sekali di RIWAYAT, sekali di PESAN).
     */
    private function rutePesan(AiEmployee $karyawan, AiJob $job, array $p): array
    {
        $chatKey = (string) $p['chat_id'];

        $blok = $this->ingatan->blok($karyawan, $p['teks'], AiMessage::CHANNEL_TELEGRAM, $chatKey);

        $this->ingatan->catatPesan(
            $karyawan,
            AiMessage::CHANNEL_TELEGRAM,
            $chatKey,
            AiMessage::ROLE_BAYU,
            $p['teks'],
            $job->id,
        );

        // Produk dulu, baru uang (D-072). `rute` yang bukan 'pesan' membuat
        // node IF "Perlu LLM?" di gerbang n8n memilih cabang kosong, jadi
        // tidak ada panggilan model — tanpa satu pun perubahan di workflow.
        if (TanyaProduk::perluProduk($karyawan)) {
            $cari = Katalog::untukJob($job);

            if ($cari['produk'] === null) {
                app(TanyaProduk::class)->kirim($karyawan, $job, $chatKey, $cari['pilihan']);

                return ['http' => 200, 'body' => [
                    'success' => true,
                    'rute' => 'tanya-produk',
                    'kode' => $karyawan->code,
                    'job_id' => $job->id,
                    'chat_id' => $chatKey,
                ]];
            }
        }

        return ['http' => 200, 'body' => [
            'success' => true,
            'rute' => 'pesan',
            'kode' => $karyawan->code,
            'job_id' => $job->id,
            'chat_id' => $chatKey,
            'pesan' => $p['teks'],
            // Bentuk dinamis per karyawan, satu tempat dengan jalur serah
            // terima. Sebelum D-072 baris ini memakai bentuk Sekretaris untuk
            // SEMUA karyawan, jadi Designer dan Publisher yang diajak bicara
            // lewat Telegram tidak pernah menerima brand, produk, fakta,
            // maupun gambar yang perlu mereka pasangi caption.
            'isi_pengguna' => app(Dispatcher::class)->isiPengguna(
                $karyawan, $job, $p['teks'], $blok['teks']
            ),
            'ingatan' => [
                'catatan' => $blok['jumlah_catatan'],
                'riwayat' => $blok['jumlah_riwayat'],
            ],
        ]];
    }

    // =================================================================
    // PINTU KELUAR
    // =================================================================

    /**
     * Hasil `/llm` diubah menjadi perbuatan: simpan, tanya balik, atau minta
     * approval. Lalu balas Bayu dan tutup job.
     *
     * @param  array  $hasil  isi `hasil` dari balasan /api/n8n/llm
     * @return array{http: int, body: array}
     */
    public function keluar(int $jobId, array $hasil, ?string $modelUsed = null): array
    {
        $job = AiJob::with('employee')->find($jobId);

        if (! $job || ! $job->employee) {
            return ['http' => 404, 'body' => ['success' => false, 'message' => 'job atau karyawan tidak ada']];
        }

        $karyawan = $job->employee;
        $input = (array) ($job->input ?? []);
        $chatId = (string) (($input['tg']['chat_id'] ?? '') ?: config('kantor_ai.telegram.chat_id'));
        $pesan = (string) ($input['pesan'] ?? '');

        $tipe = $this->tipeNyata((string) ($hasil['type'] ?? ''), $hasil, $karyawan, $job);
        $ambigu = ($hasil['ambigu'] ?? false) === true;

        if ($ambigu || $tipe === '' || $tipe === 'ambigu') {
            return $this->keluarAmbigu($karyawan, $job, $chatId, $hasil);
        }

        // Izin diperiksa SEBELUM apa pun dikerjakan: satu baris JSON dari
        // model tidak boleh membuat karyawan melakukan hal yang bukan
        // pekerjaannya. Lihat Alat untuk alasan lengkapnya.
        $alat = Alat::untukTipe($tipe);

        if ($alat !== null && ! Alat::punya($karyawan, $alat)) {
            $alasan = Alat::alasanTolak($karyawan, $alat);

            $this->tutupJob($job, AiJob::STATUS_FAILED, ['tipe_ditolak' => $tipe], $alasan);
            $this->balasDanCatat($karyawan, $job, $chatId, $alasan);

            Log::warning('[KantorAi] Hasil ditolak: alat tidak dimiliki.', [
                'job' => $job->id, 'karyawan' => $karyawan->code, 'tipe' => $tipe, 'alat' => $alat,
            ]);

            return ['http' => 403, 'body' => [
                'success' => false,
                'tipe' => $tipe,
                'alat' => $alat,
                'message' => $alasan,
            ]];
        }

        if ($tipe === 'ngobrol') {
            $balasan = trim((string) ($hasil['balasan'] ?? ''));

            if ($balasan === '') {
                $balasan = 'Oke.';
            }

            $this->tutupJob($job, AiJob::STATUS_DONE, ['ngobrol' => true]);
            $this->balasDanCatat($karyawan, $job, $chatId, $balasan);

            return ['http' => 200, 'body' => ['success' => true, 'tipe' => 'ngobrol', 'balasan' => $balasan]];
        }

        if ($tipe === 'wa') {
            return $this->keluarWa($karyawan, $job, $chatId, $hasil, $pesan);
        }

        if ($tipe === 'desain') {
            return $this->keluarDesain($karyawan, $job, $chatId, $hasil);
        }

        if ($tipe === 'konten') {
            return $this->keluarKonten($karyawan, $job, $chatId, $hasil);
        }

        if ($tipe === 'keuangan') {
            return $this->keluarKeuangan($karyawan, $job, $chatId, $hasil, $pesan);
        }

        // D-073 BAGIAN 2: ragu papannya -> tanya, jangan tebak. Tugas yang
        // nyasar ke papan yang salah tidak pernah terlihat lagi, dan itu
        // lebih mahal daripada satu tombol.
        //
        // HANYA untuk `tugas`. Reminder TIDAK ditanyai, dan itu disengaja:
        // nilai sebuah reminder ada pada bunyinya, bukan pada kolomnya --
        // "5 menit lagi ingatkan aku mandi" yang dijawab pertanyaan "papan
        // mana?" sudah kehilangan gunanya sebelum sempat berbunyi. Reminder
        // tanpa ranah jatuh ke papan Personal, dan papannya disebut di
        // balasan supaya Bayu bisa memindahnya kalau salah.
        if ($tipe === 'tugas' && ($hasil['ranah'] ?? '') === '') {
            return $this->tanyaPapan($karyawan, $job, $chatId, $hasil, $pesan);
        }

        if ($tipe === 'reminder' && ($hasil['ranah'] ?? '') === '') {
            $hasil['ranah'] = 'pribadi';
        }

        $hasil['chat_id'] = $chatId;

        $simpan = $this->simpan($karyawan, $job, $hasil, $pesan, $modelUsed);

        $this->balasDanCatat($karyawan, $job, $chatId, $simpan['balasan']);

        return ['http' => $simpan['ok'] ? 200 : 422, 'body' => [
            'success' => $simpan['ok'],
            'tipe' => $tipe,
            'balasan' => $simpan['balasan'],
            'hasil' => $simpan['hasil'],
        ]];
    }

    /**
     * Seluruh rantai LLM tidak menjawab, atau workflow patah di tengah.
     *
     * Satu tempat untuk semua kegagalan, dan TIDAK PERNAH diam-diam: job
     * ditandai `failed` dan Bayu diberi tahu. Pesan kegagalan keluar dari
     * jalur yang sama dengan pesan sukses, supaya tidak ada cabang yang
     * kebetulan tidak punya pengirim.
     *
     * @return array{http: int, body: array}
     */
    public function gagal(int $jobId, string $alasan): array
    {
        $job = AiJob::with('employee')->find($jobId);

        if (! $job) {
            return ['http' => 404, 'body' => ['success' => false, 'message' => 'job tidak ada']];
        }

        $input = (array) ($job->input ?? []);
        $chatId = (string) (($input['tg']['chat_id'] ?? '') ?: config('kantor_ai.telegram.chat_id'));

        $this->tutupJob($job, AiJob::STATUS_FAILED, [], $alasan);

        $this->tg->kirimPesan(
            "Gagal memproses pesan ini.\nSebab: ".mb_substr($alasan, 0, 500)
            ."\n\nJob #{$job->id} ditandai failed di BayTasks. Coba kirim ulang.",
            $chatId,
            $job->employee?->code,
        );

        return ['http' => 200, 'body' => [
            'success' => false,
            'rute' => 'gagal',
            'job_id' => $job->id,
            'alasan' => $alasan,
        ]];
    }

    /**
     * Ambigu: tanya balik dengan tombol, job menunggu JAWABAN (bukan izin).
     *
     * `waiting_input`, bukan `waiting_approval` (D-063): sapaan yang tidak
     * terbaca tidak boleh duduk di antrian yang sama dengan permintaan kirim
     * WhatsApp, kalau tidak inbox approval akan ikut menampilkannya.
     */
    private function keluarAmbigu(AiEmployee $karyawan, AiJob $job, string $chatId, array $hasil): array
    {
        $yakin = (int) round(((float) ($hasil['confidence'] ?? 0)) * 100);
        $judul = (string) ($hasil['title'] ?? '');
        $alasan = trim((string) ($hasil['alasan'] ?? ''));

        $teks = "Belum yakin maksudnya ({$yakin}%). Tebakan judul: {$judul}";

        if ($alasan !== '') {
            $teks .= "\nCatatan: ".$alasan;
        }

        $teks .= "\n\nIni yang mana?";

        // Tombol disaring menurut alat karyawan: pintu ini tidak pernah
        // menawarkan hal yang karyawannya tidak boleh kerjakan. Lebih baik
        // daripada menolak sesudah Bayu menekan tombolnya.
        $pilihan = [];

        foreach (['tugas' => 'Tugas', 'reminder' => 'Reminder', 'ide' => 'Ide'] as $kode => $label) {
            $alat = Alat::untukTipe($kode);

            if ($alat === null || Alat::punya($karyawan, $alat)) {
                $pilihan[] = ['text' => $label, 'callback_data' => 'k|'.$kode.'|'.$job->id];
            }
        }

        $tombol = array_values(array_filter([
            $pilihan,
            [['text' => 'Bukan apa-apa', 'callback_data' => 'k|batal|'.$job->id]],
        ]));

        $kirim = $this->tg->kirimPesan($teks, $chatId, $karyawan->code, $tombol);

        $this->tandaiJob($job, AiJob::STATUS_WAITING_INPUT, [
            'ambigu' => ['confidence' => $hasil['confidence'] ?? null, 'title' => $judul],
            'tg_message_id' => $kirim['message_id'],
        ]);

        return ['http' => 200, 'body' => [
            'success' => true,
            'tipe' => 'ambigu',
            'balasan' => $teks,
            'message_id' => $kirim['message_id'],
        ]];
    }

    /**
     * `type` yang bisa dipercaya (FASE 4).
     *
     * Model kadang menulis `type` yang bukan salah satu yang kita kenal.
     * Terukur: job publisher #1488 menjawab `"type": "json_object"` — ia
     * menyalin nilai `response_format` yang kita kirim sendiri, padahal
     * caption-nya lengkap dan benar. Jobnya "selesai" tanpa approval dan
     * tanpa paket: kegagalan paling buruk, yang tidak kelihatan.
     *
     * Jadi kalau `type`-nya tidak dikenal, bentuk isinya yang dibaca — dan
     * HANYA kalau karyawannya memang memegang alat untuk itu. Pemeriksaan
     * izin di pemanggil tetap jalan sesudah ini; ini menebak NAMANYA, tidak
     * pernah memberi hak.
     *
     * @param  array<string, mixed>  $hasil
     */
    private function tipeNyata(string $tipe, array $hasil, AiEmployee $karyawan, AiJob $job): string
    {
        $dikenal = ['ngobrol', 'ambigu', 'tugas', 'task', 'reminder', 'ide', 'idea', 'wa', 'serah-terima', 'desain', 'konten'];

        if (in_array($tipe, $dikenal, true)) {
            return $tipe;
        }

        $tebak = null;

        if (isset($hasil['html']) && is_string($hasil['html']) && Alat::punya($karyawan, Alat::BUAT_DESAIN)) {
            $tebak = 'desain';
        } elseif (isset($hasil['caption']) && is_array($hasil['caption']) && Alat::punya($karyawan, Alat::SIAPKAN_KONTEN)) {
            $tebak = 'konten';
        }

        if ($tebak === null) {
            return $tipe;
        }

        Log::info('[KantorAi] type tidak dikenal, dibaca dari bentuk isinya.', [
            'job' => $job->id,
            'karyawan' => $karyawan->code,
            'type_model' => $tipe,
            'dibaca_sebagai' => $tebak,
        ]);

        return $tebak;
    }

    /**
     * `desain` — Designer menulis HTML, Laravel yang me-render (FASE 4).
     *
     * HTML selalu disimpan, bahkan ketika rendernya gagal. Itu disengaja:
     * yang mahal adalah panggilan modelnya, bukan rendernya, jadi render
     * yang gagal karena browsernya sibuk tidak boleh membuat pekerjaan model
     * hilang. Baris `ai_contents`-nya tetap ada dan bisa dirender ulang
     * gratis.
     */
    private function keluarDesain(AiEmployee $karyawan, AiJob $job, string $chatId, array $hasil): array
    {
        $produk = Katalog::untukJob($job)['produk'];
        $d = SkemaDesainer::periksa($hasil, Katalog::fakta($produk));

        if (! $d['ok']) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, ['desain' => ['alasan' => $d['alasan']]], $d['alasan']);
            $this->balasDanCatat($karyawan, $job, $chatId, 'Desain gagal: '.$d['alasan']);

            return ['http' => 422, 'body' => ['success' => false, 'tipe' => 'desain', 'message' => $d['alasan']]];
        }

        $input = (array) ($job->input ?? []);

        $konten = AiContent::create([
            'goal_id' => ($input['goal_id'] ?? null) ?: null,
            'step_id' => ($input['step_id'] ?? null) ?: null,
            'job_id' => $job->id,
            'employee_id' => $karyawan->id,
            // Produk menempel ke barisnya, bukan hanya ke promptnya: Publisher
            // nanti perlu tahu kartu ini mempromosikan apa, dan itu tidak
            // boleh disimpulkan ulang dari judulnya (D-072).
            'product_id' => $produk?->id,
            'judul' => $d['title'],
            'konsep' => $d['konsep'],
            'html' => $d['html'],
            'status' => AiContent::STATUS_DRAF,
        ]);

        $render = $this->perender->render(
            $d['html'],
            'konten-'.$konten->id,
            $d['lebar'],
            $d['tinggi'],
        );

        if (! $render['ok']) {
            $konten->update(['status' => AiContent::STATUS_GAGAL, 'alasan' => $render['error']]);

            $this->tutupJob($job, AiJob::STATUS_FAILED, [
                'type' => 'desain',
                'title' => $d['title'],
                'konten_id' => $konten->id,
                'render' => ['ok' => false, 'error' => $render['error']],
            ], 'render gagal: '.$render['error']);

            $this->balasDanCatat(
                $karyawan, $job, $chatId,
                'Desain "'.$d['title'].'" sudah jadi tapi rendernya gagal: '.$render['error']
                    ."\nHTML-nya tersimpan (konten #".$konten->id.'), jadi bisa dirender ulang tanpa memanggil model lagi.'
            );

            return ['http' => 500, 'body' => [
                'success' => false,
                'tipe' => 'desain',
                'konten_id' => $konten->id,
                'message' => $render['error'],
            ]];
        }

        $konten->update([
            'gambar_path' => $render['path'],
            'gambar_bytes' => $render['bytes'],
            'gambar_lebar' => $render['lebar'],
            'gambar_tinggi' => $render['tinggi'],
            'render_ms' => $render['ms'],
        ]);

        $keterangan = 'Desain: '.$d['title']
            ."\nProduk: ".($produk?->nama ?? 'belum ditentukan')
            .($d['konsep'] !== '' ? "\n".$d['konsep'] : '');

        if ($d['peringatan'] !== []) {
            $keterangan .= "\n\nCatatan: ".implode('; ', $d['peringatan']);
        }

        $this->tg->kirimFoto($render['path'], $keterangan, $chatId, $karyawan->code);

        $this->tutupJob($job, AiJob::STATUS_DONE, [
            'type' => 'desain',
            'title' => $d['title'],
            'konten_id' => $konten->id,
            'render' => [
                'ok' => true,
                'bytes' => $render['bytes'],
                'ukuran' => $render['lebar'].'x'.$render['tinggi'],
                'ms' => $render['ms'],
            ],
            'peringatan' => $d['peringatan'],
        ]);

        // Dicatat di ingatan sebagai teks, bukan gambar: yang perlu diingat
        // karyawan adalah APA yang dibuat, dan gambarnya sudah ada barisnya.
        $this->ingatanKeluar($karyawan, $job, $chatId, 'Desain selesai: '.$d['title']);

        return ['http' => 200, 'body' => [
            'success' => true,
            'tipe' => 'desain',
            'konten_id' => $konten->id,
            'render_ms' => $render['ms'],
            'peringatan' => $d['peringatan'],
        ]];
    }

    /**
     * `konten` — Publisher menyusun caption, lalu MINTA IZIN (FASE 4).
     *
     * Penerbitan adalah aksi keluar, jadi wajib lewat approval (aturan keras
     * #7). Selama API sosmed belum ada, yang terjadi sesudah disetujui adalah
     * paket siap posting dikirim ke Telegram — dan approval-nya tetap nyata,
     * bukan formalitas: tanpa persetujuan Bayu, tidak ada paket yang keluar.
     */
    private function keluarKonten(AiEmployee $karyawan, AiJob $job, string $chatId, array $hasil): array
    {
        $produk = Katalog::untukJob($job)['produk'];
        $k = SkemaPublisher::periksa($hasil, Katalog::fakta($produk));

        if (! $k['ok']) {
            $this->tutupJob($job, AiJob::STATUS_FAILED, ['konten' => ['alasan' => $k['alasan']]], $k['alasan']);
            $this->balasDanCatat($karyawan, $job, $chatId, 'Caption gagal disusun: '.$k['alasan']);

            return ['http' => 422, 'body' => ['success' => false, 'tipe' => 'konten', 'message' => $k['alasan']]];
        }

        $input = (array) ($job->input ?? []);
        $goalId = (int) ($input['goal_id'] ?? 0);

        // Caption menempel ke DESAIN YANG SAMA yang dilihat Publisher waktu
        // menulisnya (Katalog::desainUntuk, urutan yang sama dengan waktu
        // promptnya dibangun). Sebelum D-072 pencariannya hanya lewat
        // `goal_id`, jadi job dari pesan Telegram selalu membuat baris baru
        // tanpa gambar -- itu sebabnya paket #9 dan #11 keluar "caption saja".
        $konten = Katalog::desainUntuk($job, $produk);

        if (! $konten) {
            $konten = AiContent::create([
                'goal_id' => $goalId ?: null,
                'step_id' => ($input['step_id'] ?? null) ?: null,
                'job_id' => $job->id,
                'employee_id' => $karyawan->id,
                'product_id' => $produk?->id,
                'judul' => $k['title'],
                'status' => AiContent::STATUS_DRAF,
            ]);
        }

        $konten->update([
            'caption' => $k['caption'],
            'hashtag' => $k['hashtag'],
            'jadwal_at' => $k['jadwal'],
            'product_id' => $konten->product_id ?: $produk?->id,
            'status' => AiContent::STATUS_MENUNGGU,
        ]);

        // PAKET TANPA GAMBAR TIDAK MINTA IZIN TERBIT (D-072).
        //
        // Sebelum ini approval tetap dibuat, tetap bisa disetujui, dan
        // hasilnya "Paket siap posting sudah dikirim (caption saja, gambarnya
        // tidak ada)" -- sesuatu yang tidak bisa diposting disebut siap
        // posting. Caption-nya TIDAK dibuang: ia tersimpan sebagai draf dan
        // bisa dipakai begitu desainnya ada, jadi pekerjaan modelnya tidak
        // hangus.
        if (! $konten->punyaGambar()) {
            $konten->update([
                'status' => AiContent::STATUS_DRAF,
                'alasan' => 'belum ada gambar, jadi belum boleh minta izin terbit',
            ]);

            $teks = 'Caption sudah jadi tapi BELUM ada gambarnya, jadi saya tidak'
                ."\nmeminta izin terbit. Paket tanpa PNG bukan paket siap posting."
                ."\n\nTersimpan sebagai draf: konten #".$konten->id.' — '.$konten->judul
                ."\nProduk: ".($produk?->nama ?? 'belum ditentukan')
                ."\nCaption: ".implode(', ', array_keys($k['caption']))
                ."\n\nMinta Designer membuat kartunya dulu, lalu suruh saya"
                ."\nmenyusun caption lagi — caption ini tetap ada di BayTasks.";

            $this->tutupJob($job, AiJob::STATUS_DONE, [
                'type' => 'konten',
                'title' => $konten->judul,
                'konten_id' => $konten->id,
                'product_id' => $produk?->id,
                'tanpa_gambar' => true,
                'klaim' => $k['klaim'],
            ]);

            $this->balasDanCatat($karyawan, $job, $chatId, $teks);

            return ['http' => 200, 'body' => [
                'success' => true,
                'tipe' => 'konten',
                'konten_id' => $konten->id,
                'approval_id' => null,
                'tanpa_gambar' => true,
                'balasan' => $teks,
            ]];
        }

        $approval = Approval::create([
            'job_id' => $job->id,
            'summary' => mb_substr('Terbitkan konten: '.$konten->judul, 0, 255),
            'payload' => [
                'aksi' => 'terbit',
                'konten_id' => $konten->id,
                // Caption TIDAK disalin ke sini: dibaca ulang dari
                // `ai_contents` saat disetujui, supaya suntingan Bayu di
                // BayTasks ikut terpakai dan tidak ada salinan yang menua.
            ],
            'status' => Approval::STATUS_PENDING,
            'expires_at' => WaktuKantorAi::untukDatabase(
                WaktuKantorAi::sekarang()->addHours(Approval::JAM_KEDALUWARSA)
            ),
            'tg_chat_id' => $chatId,
        ]);

        $konten->update(['approval_id' => $approval->id]);

        $ringkas = 'Minta izin terbitkan konten.'
            ."\n".$konten->judul
            ."\nProduk: ".($produk?->nama ?? 'belum ditentukan')
            ."\nGambar: ".basename((string) $konten->gambar_path)
                .' (konten #'.$konten->id.')'
            .($k['jadwal'] ? "\nUsul terbit: ".substr((string) $k['jadwal'], 0, 16).' WIB' : '')
            ."\nCaption: ".implode(', ', array_keys($k['caption']));

        if ($k['dipotong'] !== []) {
            $ringkas .= "\nDipotong karena lewat batas: ".implode(', ', $k['dipotong']);
        }

        if ($k['kosong'] !== []) {
            $ringkas .= "\nTidak diisi: ".implode(', ', $k['kosong']);
        }

        // Peringatan klaim ditaruh DI SINI, di pesan yang sama dengan
        // tombolnya, bukan cuma di log: approval yang disetujui tanpa Bayu
        // pernah melihat peringatannya sama saja dengan tidak ada
        // peringatan.
        if ($k['klaim'] !== []) {
            $baris = [];

            foreach ($k['klaim'] as $kode => $temuan) {
                $baris[] = '  '.$kode.': '.implode(', ', $temuan);
            }

            $ringkas .= "\n\nKLAIM TANPA DATA — tidak ada di fakta produk "
                .($produk?->nama ?? 'produk ini').":\n"
                .implode("\n", $baris)
                ."\nPeriksa dulu sebelum menyetujui, atau sunting caption-nya di BayTasks.";
        }

        $ringkas .= "\n\nBerlaku ".Approval::JAM_KEDALUWARSA
            .' jam. Bisa juga diputuskan dari halaman Kantor AI di BayTasks.';

        $kirim = $this->tg->kirimPesan(
            $ringkas,
            $chatId,
            $karyawan->code,
            Keputusan::tombolKonten($approval->id),
        );

        if ($kirim['message_id'] !== null) {
            $approval->update(['tg_message_id' => $kirim['message_id']]);
        }

        $this->tandaiJob($job, AiJob::STATUS_WAITING_APPROVAL, [
            'type' => 'konten',
            'title' => $konten->judul,
            'konten_id' => $konten->id,
            'approval_id' => $approval->id,
            'dipotong' => $k['dipotong'],
            'kosong' => $k['kosong'],
            'klaim' => $k['klaim'],
        ]);

        return ['http' => 200, 'body' => [
            'success' => true,
            'tipe' => 'konten',
            'konten_id' => $konten->id,
            'approval_id' => $approval->id,
            'balasan' => $ringkas,
        ]];
    }

    /**
     * `wa` — aksi KELUAR, jadi wajib lewat approval (aturan keras #7).
     *
     * Nomor HP tidak pernah dikirim ke LLM (aturan keras #8). Model hanya
     * memberi `kontak` berupa NAMA; nomornya dicari di sini, di
     * `finance_contacts`, dan hanya dipakai untuk menyusun link `wa.me`
     * setelah Bayu menyetujui. Jadi nomornya tidak pernah lewat model, dan
     * tidak pernah ikut ke `ai_messages`.
     *
     * Tanpa node Wait (D-018): approval hidup sebagai baris `approvals` dengan
     * `expires_at`, bukan sebagai eksekusi n8n yang menggantung 72 jam. Alasan
     * praktisnya terukur di sesi ini — n8n di-restart rutin, dan setiap restart
     * membunuh eksekusi yang sedang menunggu.
     */
    private function keluarWa(AiEmployee $karyawan, AiJob $job, string $chatId, array $hasil, string $pesan): array
    {
        $kontak = trim((string) ($hasil['kontak'] ?? ''));
        $isi = trim((string) ($hasil['title'] ?? '')) ?: $pesan;

        $approval = Approval::create([
            'job_id' => $job->id,
            'summary' => mb_substr('Kirim WhatsApp ke '.($kontak !== '' ? $kontak : '(kontak belum jelas)'), 0, 255),
            'payload' => [
                'aksi' => 'wa',
                'kontak' => $kontak,
                'isi' => mb_substr($isi, 0, 1000),
                // Nomornya TIDAK disimpan di sini: dicari ulang saat
                // disetujui, supaya nomor yang berubah di buku kontak ikut
                // terpakai dan tidak ada salinan nomor yang menua di JSON.
            ],
            'status' => Approval::STATUS_PENDING,
            'expires_at' => WaktuKantorAi::untukDatabase(
                WaktuKantorAi::sekarang()->addHours(Approval::JAM_KEDALUWARSA)
            ),
            'tg_chat_id' => $chatId,
        ]);

        $teks = "Minta izin kirim WhatsApp.\nKe: ".($kontak !== '' ? $kontak : '(belum jelas)')
            ."\nIsi: ".$isi
            ."\n\nBerlaku ".Approval::JAM_KEDALUWARSA.' jam. Bisa juga diputuskan dari halaman Kantor AI di BayTasks.';

        $kirim = $this->tg->kirimPesan($teks, $chatId, $karyawan->code, [[
            ['text' => 'Kirim', 'callback_data' => 'a|ya|'.$approval->id],
            ['text' => 'Jangan', 'callback_data' => 'a|tidak|'.$approval->id],
        ]]);

        if ($kirim['message_id'] !== null) {
            $approval->update(['tg_message_id' => $kirim['message_id']]);
        }

        $this->tandaiJob($job, AiJob::STATUS_WAITING_APPROVAL, [
            'wa' => ['approval_id' => $approval->id, 'kontak' => $kontak],
        ]);

        return ['http' => 200, 'body' => [
            'success' => true,
            'tipe' => 'wa',
            'approval_id' => $approval->id,
            'balasan' => $teks,
        ]];
    }

    /**
     * Catat transaksi keuangan (D-073 BAGIAN 2).
     *
     * DIPAKAI ULANG, bukan dibuat ulang: penulisannya lewat
     * `AiToolExecutor::execute('record_transaction')` milik AI lama, yang di
     * dalamnya memanggil endpoint internal `/api/finance/transactions`. Jadi
     * validasi kategori, pemilihan akun, dan bentuk barisnya persis sama
     * dengan yang sudah Bayu pakai berbulan-bulan -- termasuk kalau nanti
     * diperbaiki, keduanya ikut membaik.
     *
     * Kategorinya TIDAK ditebak di sini. Daftar resmi diminta dari tool yang
     * sama, lalu dicocokkan kata per kata; yang tidak cocok dikirim apa
     * adanya dan ditolak eksekutor dengan daftar yang sah -- itu penolakan
     * yang jujur, bukan transaksi yang masuk dengan kategori karangan.
     *
     * @return array{http: int, body: array}
     */
    private function keluarKeuangan(AiEmployee $karyawan, AiJob $job, string $chatId, array $v, string $pesan): array
    {
        $jumlah = (float) ($v['jumlah'] ?? 0);
        $arah = (string) ($v['arah'] ?? 'keluar');
        $judul = (string) ($v['title'] ?? '');

        if ($jumlah <= 0) {
            $teks = 'Jumlahnya belum jelas, jadi tidak saya catat. Sebut angkanya, ya.';
            $this->tutupJob($job, AiJob::STATUS_FAILED, ['keuangan' => $v], 'jumlah kosong');
            $this->balasDanCatat($karyawan, $job, $chatId, $teks);

            return ['http' => 422, 'body' => ['success' => false, 'tipe' => 'keuangan', 'balasan' => $teks]];
        }

        $eksekutor = app(\App\Services\Ai\AiToolExecutor::class);
        $tipeTransaksi = $arah === 'masuk' ? 'income' : 'expense';

        $daftar = (array) ($eksekutor->execute('get_finance_categories', [])[$tipeTransaksi] ?? []);
        $kategori = $this->kategoriKeuangan($judul.' '.$pesan, $daftar);

        $hasil = $eksekutor->execute('record_transaction', [
            'type' => $tipeTransaksi,
            'amount' => $jumlah,
            'description' => $judul !== '' ? $judul : mb_substr($pesan, 0, 120),
            'category' => $kategori,
        ]);

        // ATURAN JUJUR (D-073 0d): yang dilaporkan adalah apa yang benar-benar
        // tersimpan, bukan apa yang diminta.
        if (($hasil['success'] ?? false) !== true) {
            $alasan = (string) ($hasil['error'] ?? 'tidak tersimpan');
            $teks = 'Gagal mencatat: '.$alasan;

            if (! empty($hasil['valid_categories'])) {
                $teks .= "\nKategori yang sah: ".implode(', ', (array) $hasil['valid_categories']);
            }

            $this->tutupJob($job, AiJob::STATUS_FAILED, ['keuangan' => $hasil], $alasan);
            $this->balasDanCatat($karyawan, $job, $chatId, $teks);

            return ['http' => 422, 'body' => ['success' => false, 'tipe' => 'keuangan', 'balasan' => $teks]];
        }

        $id = $hasil['transaction']['transaction']['id']
            ?? $hasil['transaction']['data']['id']
            ?? $hasil['transaction']['id']
            ?? null;

        $baris = [
            ($arah === 'masuk' ? 'Pemasukan' : 'Pengeluaran').' tercatat: '
                .($hasil['description_used'] ?? $judul),
            'Jumlah: Rp '.number_format($jumlah, 0, ',', '.'),
            'Kategori: '.($hasil['category_used'] ?? $kategori),
            'Akun: '.($hasil['account_name'] ?? '-'),
        ];

        if ($id !== null) {
            $baris[] = 'Id: '.$id;
        }

        $teks = implode("\n", $baris);

        $this->tutupJob($job, AiJob::STATUS_DONE, ['keuangan' => $hasil]);
        $this->balasDanCatat($karyawan, $job, $chatId, $teks);

        return ['http' => 200, 'body' => [
            'success' => true,
            'tipe' => 'keuangan',
            'balasan' => $teks,
            'hasil' => $hasil,
        ]];
    }

    /**
     * Pilih kategori dari daftar resmi dengan pencocokan kata.
     *
     * Sengaja tanpa panggilan model kedua: nama kategori di BayTasks berbahasa
     * Inggris ("Consumption", "Transport") sementara pesan Bayu berbahasa
     * Indonesia, jadi yang dibutuhkan peta kata, bukan kepintaran. Kalau tidak
     * ada yang cocok, dikembalikan kategori pertama -- dan eksekutor tetap
     * yang berhak menolak.
     */
    private function kategoriKeuangan(string $teks, array $daftar): string
    {
        if ($daftar === []) {
            return 'Other';
        }

        $teks = mb_strtolower($teks);

        $peta = (array) config('kantor_ai.keuangan.kata_kategori', []);

        foreach ($peta as $kata => $kategori) {
            if (str_contains($teks, (string) $kata)) {
                foreach ($daftar as $k) {
                    if (mb_strtolower((string) $k) === mb_strtolower((string) $kategori)) {
                        return (string) $k;
                    }
                }
            }
        }

        // Nama kategori yang kebetulan disebut Bayu apa adanya.
        foreach ($daftar as $k) {
            if (str_contains($teks, mb_strtolower((string) $k))) {
                return (string) $k;
            }
        }

        return (string) ($daftar[0] ?? 'Other');
    }

    /**
     * Simpan hasil ke tabel BayTasks dan susun ringkasannya.
     *
     * Teks ringkasan dipertahankan dari node `Rangkum` FASE 1, termasuk
     * urutan barisnya: itu yang sudah Bayu baca puluhan kali, dan tidak ada
     * alasan mengubahnya hanya karena kodenya pindah.
     *
     * @return array{ok: bool, balasan: string, hasil: array}
     */
    private function simpan(
        AiEmployee $karyawan,
        AiJob $job,
        array $v,
        string $pesan,
        ?string $modelUsed = null,
    ): array {
        $tipe = (string) ($v['type'] ?? '');
        $judul = (string) ($v['title'] ?? '');
        $due = (string) ($v['due_at'] ?? '');
        $ulang = (string) ($v['recurrence'] ?? '');
        $project = (string) ($v['project_code'] ?? '');

        // D-073 BAGIAN 2: tugas kerja ke papan Kerjaan, tugas pribadi ke
        // papan Personal. Ide tidak punya papan.
        $ranah = (string) ($v['ranah'] ?? '');
        $papan = $this->papanUntuk($ranah);
        $chatId = (string) ($v['chat_id'] ?? '');

        try {
            $hasil = match ($tipe) {
                'ide' => $this->penangkap->idea([
                    'text' => $pesan,
                    'category' => $judul !== '' ? $judul : null,
                    'project_code' => $project !== '' ? $project : null,
                ]),
                'reminder' => $this->penangkap->reminder([
                    'title' => $judul,
                    'description' => $pesan,
                    'due_at' => $due,
                    'recurrence' => $ulang !== '' ? $ulang : null,
                    'project_code' => $project !== '' ? $project : null,
                    'board_id' => $papan,
                    'bot' => $karyawan->code,
                    'chat_id' => $chatId !== '' ? $chatId : null,
                ]),
                default => $this->penangkap->task([
                    'title' => $judul,
                    'description' => $pesan,
                    'due_at' => $due !== '' ? $due : null,
                    'recurrence' => $ulang !== '' ? $ulang : null,
                    'project_code' => $project !== '' ? $project : null,
                    'board_id' => $papan,
                ]),
            };
        } catch (ValidationException $e) {
            $pesanGagal = implode(' ', array_map(
                fn ($m) => is_array($m) ? implode(' ', $m) : (string) $m,
                $e->errors(),
            ));

            $this->tutupJob($job, AiJob::STATUS_FAILED, [], $pesanGagal);

            Log::warning('[KantorAi] Gerbang gagal menyimpan hasil.', [
                'job' => $job->id, 'tipe' => $tipe, 'alasan' => $pesanGagal,
            ]);

            return [
                'ok' => false,
                'balasan' => 'Tidak bisa disimpan: '.$pesanGagal,
                'hasil' => [],
            ];
        }

        $label = ['tugas' => 'Tugas', 'reminder' => 'Reminder', 'ide' => 'Ide'][$tipe] ?? $tipe;
        $baris = [$label.' tersimpan: '.$judul];

        if ($due !== '') {
            $baris[] = 'Waktu: '.$due.' WIB';
        }

        if ($ulang !== '') {
            $baris[] = 'Ulang: '.$ulang;
        }

        if ($project !== '') {
            $baris[] = 'Project: '.$project;
        }

        if ($tipe !== 'ide' && $ranah !== '') {
            $baris[] = 'Papan: '.($ranah === 'kerjaan' ? 'Kerjaan' : 'Personal');
        }

        if ($tipe === 'reminder' && isset($hasil['dikirim_oleh'])) {
            $baris[] = 'Dikirim oleh: '.$hasil['dikirim_oleh'];
        }

        $id = $hasil['task']['id'] ?? $hasil['idea']['id'] ?? null;

        if ($id !== null) {
            $baris[] = 'Id: '.$id;
        }

        $model = $modelUsed ?? $job->model_used;

        if ($model !== null && $model !== '') {
            $baris[] = 'Model: '.$model;
        }

        $this->tutupJob($job, AiJob::STATUS_DONE, [$tipe => $hasil]);

        return [
            'ok' => true,
            'balasan' => mb_substr(implode("\n", $baris), 0, 4000),
            'hasil' => $hasil,
        ];
    }

    // =================================================================
    // BANTU
    // =================================================================

    /**
     * Papan tujuan dari ranah (D-073 BAGIAN 2).
     *
     * Ranah kosong TIDAK jatuh ke papan bawaan diam-diam: pemanggilnya yang
     * bertanya lebih dulu. Nilai bawaan di sini hanya jaring pengaman untuk
     * jalur lama yang belum mengirim ranah sama sekali.
     */
    private function papanUntuk(string $ranah): int
    {
        return match ($ranah) {
            'kerjaan' => (int) config('kantor_ai.board.kerjaan', 2),
            'pribadi' => (int) config('kantor_ai.board.pribadi', 4),
            default => (int) config('services.n8n.board_id', 1),
        };
    }

    /**
     * Tanya papan mana, dengan hasil parse ditahan apa adanya.
     *
     * @return array{http: int, body: array}
     */
    private function tanyaPapan(AiEmployee $karyawan, AiJob $job, string $chatId, array $v, string $pesan): array
    {
        $judul = (string) ($v['title'] ?? '');

        $teks = 'Tugasnya masuk papan mana?'."\n".$judul;

        if (($v['due_at'] ?? '') !== '') {
            $teks .= "\nWaktu: ".$v['due_at'].' WIB';
        }

        $tombol = [[
            ['text' => 'Kerjaan', 'callback_data' => 'b|kerjaan|'.$job->id],
            ['text' => 'Personal', 'callback_data' => 'b|pribadi|'.$job->id],
        ]];

        $kirim = $this->tg->kirimPesan($teks, $chatId, $karyawan->code, $tombol);

        // Hasil parse disimpan utuh: jawaban Bayu hanya menambahkan papannya.
        $v['pesan_asli'] = $pesan;

        $this->tandaiJob($job, AiJob::STATUS_WAITING_INPUT, [
            'tertahan' => $v,
            'tg_message_id' => $kirim['message_id'],
        ]);

        return ['http' => 200, 'body' => [
            'success' => true,
            'tipe' => 'tanya_papan',
            'balasan' => $teks,
            'message_id' => $kirim['message_id'],
        ]];
    }

    /**
     * Catat ke ingatan TANPA mengirim pesan teks.
     *
     * Dipakai jalur desain: fotonya sudah dikirim dengan keterangannya
     * sendiri, jadi mengirim pesan teks lagi hanya membuat ponsel berbunyi
     * dua kali untuk satu pekerjaan.
     */
    private function ingatanKeluar(AiEmployee $karyawan, AiJob $job, string $chatId, string $teks): void
    {
        [$channel, $chatKey] = Ingatan::koordinat((array) ($job->input ?? []));

        $this->ingatan->catatPesan(
            $karyawan,
            $channel,
            $chatKey !== '' ? $chatKey : $chatId,
            AiMessage::ROLE_KARYAWAN,
            $teks,
            $job->id,
        );
    }

    private function balasDanCatat(AiEmployee $karyawan, AiJob $job, string $chatId, string $teks): void
    {
        $this->tg->kirimPesan($teks, $chatId, $karyawan->code);

        // DIKIRIM ke chat Bayu, tapi DICATAT di koordinat job: untuk job
        // serah terima itu thread karyawan pengirim, bukan chat Bayu.
        [$channel, $chatKey] = Ingatan::koordinat((array) ($job->input ?? []));

        $this->ingatan->catatPesan(
            $karyawan,
            $channel,
            $chatKey !== '' ? $chatKey : $chatId,
            AiMessage::ROLE_KARYAWAN,
            $teks,
            $job->id,
        );
    }

    private function hapusTombol(array $p, string $kode, string $teks): void
    {
        if ($p['message_id_pertanyaan'] === null) {
            return;
        }

        $this->tg->editPesan(
            (string) $p['chat_id'],
            (int) $p['message_id_pertanyaan'],
            $teks,
            $kode,
        );
    }

    /** Job yang sudah tidak akan berubah lagi. */
    private function tutupJob(AiJob $job, string $status, array $tambahan = [], ?string $error = null): void
    {
        $output = (array) ($job->output ?? []);

        $job->fill([
            'status' => $status,
            'output' => array_replace($output, $tambahan),
            'finished_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
        ]);

        if ($error !== null) {
            $job->error = mb_substr($error, 0, 2000);
        }

        $job->save();
    }

    /** Job yang masih menunggu sesuatu: tidak diberi `finished_at`. */
    private function tandaiJob(AiJob $job, string $status, array $tambahan = []): void
    {
        $output = (array) ($job->output ?? []);

        $job->fill([
            'status' => $status,
            'output' => array_replace($output, $tambahan),
        ])->save();
    }

    /**
     * Job yang MELAHIRKAN pertanyaan ikut ditutup waktu tombolnya dijawab.
     *
     * Tanpa ini, job `waiting_input` yang asli menggantung selamanya dan
     * nanti dipungut penyapu kedaluwarsa walaupun Bayu sudah menjawab.
     */
    private function tutupJobAsal(int $jobAsal, string $status): void
    {
        if ($jobAsal <= 0) {
            return;
        }

        DB::table('ai_jobs')
            ->where('id', $jobAsal)
            ->whereIn('status', [AiJob::STATUS_WAITING_INPUT, AiJob::STATUS_RUNNING])
            ->update([
                'status' => $status,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * @return array{http: int, body: array}
     */
    private function tolak(int $http, string $alasan, string $kode): array
    {
        Log::warning('[KantorAi] Gerbang menolak webhook.', ['kode' => $kode, 'alasan' => $alasan]);

        // Tidak ada balasan Telegram: yang mengetuk belum terbukti Bayu.
        return ['http' => $http, 'body' => ['success' => false, 'rute' => 'tolak', 'alasan' => $alasan]];
    }
}
