<?php

namespace App\Services\KantorAi;

use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Models\AiMessage;
use App\Models\Approval;
use App\Support\WaktuKantorAi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dispatcher job (FASE 2): yang membuat job yang belum dikerjakan akhirnya
 * dikerjakan, dan yang sudah telat akhirnya mati.
 *
 * Dipanggil dua jalur: scheduler Laravel tiap 5 menit, dan langsung (event)
 * waktu sebuah job baru dibuat lewat serah terima. Dua jalur yang sama
 * fungsinya, bukan dua implementasi — yang kedua hanya memanggil `jalankan()`
 * untuk satu job supaya Bayu tidak menunggu sampai menit berikutnya.
 *
 * ## Edge case yang dipagari di sini, bukan ditemukan nanti
 *
 * - **Dua dispatcher bersamaan.** Job diklaim dengan UPDATE bersyarat
 *   (`queued` → `running`), pola yang sama dengan approval. Jadi cron yang
 *   bertumpuk dengan pemicu event tetap hanya menjalankan satu kali.
 *   `withoutOverlapping()` di scheduler adalah pagar kedua, bukan satu-satunya.
 * - **Job yang selalu gagal.** `dispatch_count` dibatasi. Tanpa itu, satu job
 *   rusak dicoba tiap 5 menit selama 72 jam = 864 panggilan LLM.
 * - **n8n mati.** Dispatcher tidak bisa menjalankan apa pun, jadi job tetap
 *   `queued` dan akhirnya kedaluwarsa. Itu yang diinginkan: BayTasks tetap
 *   jalan, dan tidak ada antrian yang membengkak diam-diam.
 * - **Job yang dijadwalkan ke jam off-peak.** `scheduled_at` di masa depan
 *   tidak diambil, tapi juga TIDAK ikut dihitung telat — batas 72 jamnya
 *   dihitung dari `scheduled_at`, bukan `created_at`.
 */
class Dispatcher
{
    /**
     * Batas 72 jam untuk job terbuka (perintah induk). Berbeda dari batas 24
     * jam `waiting_input` (D-063), yang diurus `KedaluwarsaTanyaBalik`.
     */
    public const JAM_KEDALUWARSA = 72;

    /** Berapa kali satu job boleh dicoba sebelum ditandai gagal. */
    public const MAKS_PERCOBAAN = 3;

    public function __construct(
        private Ingatan $ingatan,
        private Keputusan $keputusan,
    ) {}

    /**
     * Satu putaran penuh: sapu yang telat, lalu jalankan yang menunggu.
     *
     * @return array{kedaluwarsa_job: int, kedaluwarsa_approval: int, dijalankan: int, gagal: int}
     */
    public function putaran(int $batas = 10): array
    {
        return [
            'kedaluwarsa_approval' => $this->sapuApproval(),
            'kedaluwarsa_job' => $this->sapuJob(),
            ...$this->jalankanAntrian($batas),
        ];
    }

    /**
     * Approval yang lewat `expires_at`. Dijalankan LEBIH DULU daripada sapu
     * job: `Keputusan::kedaluwarsakan` sekaligus menutup job yang menunggunya
     * dan mengedit pesan Telegram, jadi job itu tidak perlu disapu dua kali
     * dengan alasan yang berbeda.
     */
    public function sapuApproval(): int
    {
        $jumlah = 0;

        Approval::kedaluwarsa()->orderBy('id')->chunkById(100, function ($rows) use (&$jumlah) {
            foreach ($rows as $approval) {
                if ($this->keputusan->kedaluwarsakan($approval)) {
                    $jumlah++;
                }
            }
        });

        if ($jumlah > 0) {
            Log::info('[KantorAi] Approval kedaluwarsa disapu.', ['jumlah' => $jumlah]);
        }

        return $jumlah;
    }

    /**
     * Job terbuka yang lewat 72 jam → `expired`.
     *
     * `waiting_input` TIDAK disentuh di sini: batasnya 24 jam dan sudah ada
     * penyapunya sendiri (D-063). Dua penyapu untuk satu status berarti dua
     * batas waktu yang bisa berbeda.
     *
     * `waiting_approval` juga tidak: yang menentukan hidupnya adalah
     * `approvals.expires_at`, dan sapuApproval() yang menutupnya. Kalau
     * disapu di sini juga, job bisa `expired` sementara approvalnya masih
     * `pending` dan tombolnya masih bisa diklik.
     */
    public function sapuJob(): int
    {
        $batas = WaktuKantorAi::sekarang()->subHours(self::JAM_KEDALUWARSA);

        return DB::table('ai_jobs')
            ->whereIn('status', [AiJob::STATUS_QUEUED, AiJob::STATUS_RUNNING])
            // COALESCE: job yang dijadwalkan ke jam off-peak tidak boleh
            // dihitung telat sejak dibuat.
            ->whereRaw('COALESCE(scheduled_at, created_at) <= ?', [WaktuKantorAi::untukDatabase($batas)])
            ->update([
                'status' => AiJob::STATUS_EXPIRED,
                'finished_at' => now(),
                'updated_at' => now(),
                'error' => 'lewat '.self::JAM_KEDALUWARSA.' jam tanpa dijalankan',
            ]);
    }

    /**
     * Ambil job `queued` yang sudah waktunya dan jalankan satu-satu.
     *
     * @return array{dijalankan: int, gagal: int}
     */
    public function jalankanAntrian(int $batas = 10): array
    {
        $ids = DB::table('ai_jobs')
            ->where('status', AiJob::STATUS_QUEUED)
            ->where(function ($q) {
                $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($batas)
            ->pluck('id');

        $jalan = 0;
        $gagal = 0;

        foreach ($ids as $id) {
            $hasil = $this->jalankan((int) $id);

            if ($hasil === 'jalan') {
                $jalan++;
            } elseif ($hasil === 'gagal') {
                $gagal++;
            }
        }

        return ['dijalankan' => $jalan, 'gagal' => $gagal];
    }

    /**
     * Klaim satu job dan serahkan ke n8n.
     *
     * @return string 'jalan' | 'gagal' | 'lewat' | 'tanya'
     */
    public function jalankan(int $jobId): string
    {
        $job = AiJob::find($jobId);

        if (! $job || $job->status !== AiJob::STATUS_QUEUED) {
            return 'lewat';
        }

        // Produk dulu, baru uang. Job Designer/Publisher tanpa produk yang
        // jelas ditahan di sini — sebelum diklaim, sebelum n8n, sebelum satu
        // token pun dibayar (D-072).
        if ($this->produkBelumJelas($job)) {
            return 'tanya';
        }

        if ((int) ($job->dispatch_count ?? 0) >= self::MAKS_PERCOBAAN) {
            DB::table('ai_jobs')->where('id', $jobId)->update([
                'status' => AiJob::STATUS_FAILED,
                'error' => 'gagal '.self::MAKS_PERCOBAAN.' kali, tidak dicoba lagi',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

            return 'gagal';
        }

        // KLAIM ATOMIK. Dua dispatcher yang melihat job yang sama tetap hanya
        // satu yang mendapatkannya; yang kalah dapat 0 baris terubah.
        $dapat = DB::table('ai_jobs')
            ->where('id', $jobId)
            ->where('status', AiJob::STATUS_QUEUED)
            ->update([
                'status' => AiJob::STATUS_RUNNING,
                'started_at' => now(),
                'dispatch_count' => DB::raw('COALESCE(dispatch_count, 0) + 1'),
                'updated_at' => now(),
            ]);

        if ($dapat !== 1) {
            return 'lewat';
        }

        $url = (string) config('kantor_ai.n8n.webhook_job', '');

        if ($url === '') {
            // Tidak ada tujuan: job dikembalikan ke antrian, BUKAN ditandai
            // gagal. Kalau ditandai gagal, menyalakan dispatcher nanti tidak
            // akan menyelamatkan job yang menumpuk sekarang.
            $this->kembalikan($jobId, 'belum ada webhook job n8n (kantor_ai.n8n.webhook_job)');

            return 'lewat';
        }

        $ok = $this->panggilN8n($url, [
            'job_id' => $jobId,
            // Kunci sekali-pakai per job. Webhook n8n TERBUKA ke publik
            // (tunnel mengizinkan ^/webhook/), dan workflow jobnya memanggil
            // Laravel dengan X-N8N-Key miliknya sendiri — jadi tanpa kunci ini
            // siapa pun yang menebak sebuah job_id bisa menyuruh job berjalan,
            // dan itu memakai uang. Membuat credential header di n8n butuh UI
            // (C1); HMAC ini tidak butuh apa pun.
            'kunci' => $this->kunciJob($jobId),
        ]);

        if (! $ok) {
            $this->kembalikan($jobId, 'n8n tidak menjawab');

            return 'gagal';
        }

        return 'jalan';
    }

    /**
     * Buat job untuk karyawan LAIN: serah terima (FASE 2).
     *
     * Serah terima lewat `ai_jobs`, bukan lewat pesan Telegram antar bot:
     * satu sumber data (aturan keras #1), dan serah terima yang hilang harus
     * tetap terlihat di BayTasks.
     *
     * `pesan` disimpan sebagai riwayat karyawan TUJUAN juga, supaya karyawan
     * itu punya konteks waktu jobnya dijalankan nanti — tapi dengan
     * `chat_key` khusus serah terima, bukan chat Telegram Bayu, supaya
     * percakapan Bayu tidak tercampur instruksi antar karyawan.
     */
    public function serahTerima(
        AiEmployee $dari,
        string $kodeTujuan,
        string $pesan,
        ?AiJob $jobInduk = null,
        ?\DateTimeInterface $jadwal = null,
        array $tambahan = [],
    ): array {
        // Izin ada di PENGIRIM, bukan penerima: karyawan yang tidak punya
        // alat serah terima tidak boleh membuat pekerjaan untuk orang lain,
        // sekalipun modelnya memintanya.
        if (! Alat::punya($dari, Alat::SERAH_TERIMA)) {
            return [
                'ok' => false,
                'alasan' => Alat::alasanTolak($dari, Alat::SERAH_TERIMA),
                'job' => null,
            ];
        }

        $tujuan = AiEmployee::where('code', strtolower($kodeTujuan))->first();

        if (! $tujuan) {
            return ['ok' => false, 'alasan' => "karyawan '{$kodeTujuan}' tidak ada", 'job' => null];
        }

        if (! $tujuan->is_active) {
            return ['ok' => false, 'alasan' => "karyawan '{$tujuan->code}' nonaktif", 'job' => null];
        }

        $job = AiJob::create([
            'employee_id' => $tujuan->id,
            'parent_job_id' => $jobInduk?->id,
            'source' => 'serah-terima',
            'status' => AiJob::STATUS_QUEUED,
            'scheduled_at' => $jadwal ? WaktuKantorAi::untukDatabase($jadwal) : null,
            // `$tambahan` di DEPAN supaya kunci di bawah selalu menang:
            // pemanggil boleh menitipkan goal_id/step_id, tapi tidak boleh
            // menimpa rute, pengirim, atau tujuan chat.
            'input' => $tambahan + [
                'rute' => 'serah-terima',
                'dari' => $dari->code,
                'pesan' => mb_substr($pesan, 0, 2000),
                'tg' => [
                    // Balasan job serah terima tetap ke chat Bayu: dia yang
                    // perlu tahu hasilnya, bukan karyawan pengirim.
                    'chat_id' => (string) config('kantor_ai.telegram.chat_id', ''),
                ],
            ],
        ]);

        $this->ingatan->catatPesan(
            $tujuan,
            AiMessage::CHANNEL_WEB,
            'serah-terima:'.$dari->code,
            AiMessage::ROLE_BAYU,
            $pesan,
            $job->id,
        );

        // Pemicu EVENT, bukan menunggu cron: kalau n8n hidup, jobnya jalan
        // sekarang. Kalau tidak, cron 5 menit tetap jadi jaring.
        if ($jadwal === null) {
            $this->jalankan($job->id);
        }

        return ['ok' => true, 'alasan' => '', 'job' => $job->fresh()];
    }

    /**
     * Konteks satu job untuk dijalankan n8n: karyawan, pesan, dan bagian
     * dinamis prompt yang sudah lengkap dengan ingatan.
     */
    public function konteks(AiJob $job): array
    {
        $karyawan = $job->employee;
        $input = (array) ($job->input ?? []);
        $pesan = (string) ($input['pesan'] ?? '');
        $chatId = (string) ($input['tg']['chat_id'] ?? '');

        [$channel, $chatKey] = Ingatan::koordinat($input);

        $blok = $this->ingatan->blok($karyawan, $pesan, $channel, $chatKey);

        return [
            'job_id' => $job->id,
            'kode' => $karyawan->code,
            'status' => $job->status,
            'chat_id' => $chatId,
            'pesan' => $pesan,
            'isi_pengguna' => $this->isiPengguna($karyawan, $job, $pesan, $blok['teks']),
            'ingatan' => ['catatan' => $blok['jumlah_catatan'], 'riwayat' => $blok['jumlah_riwayat']],
        ];
    }

    /**
     * Bagian DINAMIS prompt, sesuai karyawannya (FASE 4).
     *
     * Sampai FASE 3 semua karyawan memakai bentuk Sekretaris, dan itu benar
     * selama semuanya mengubah pesan jadi tugas. Designer dan Publisher
     * bukan itu: Designer butuh brand dan produk, Publisher butuh tahu
     * desain mana yang sedang ia tulis caption-nya.
     *
     * PUBLIC, dan dipakai DUA pemanggil. Sebelum D-072 hanya jalur serah
     * terima (job dari CEO) yang lewat sini; jalur pesan Telegram langsung
     * memakai bentuk Sekretaris untuk SEMUA karyawan. Akibatnya terukur:
     * Designer dan Publisher yang Bayu ajak bicara lewat Telegram tidak
     * pernah menerima brand kit, tidak pernah menerima fakta, dan Publisher
     * tidak pernah tahu ada gambar — persis kerusakan konten #9 dan #11.
     * Satu tempat, dua pemanggil (`Gerbang::rutePesan` dan `konteks()`).
     *
     * Bagian STATIS-nya tetap dari `ai_employees.system_prompt` masing-masing,
     * jadi tidak ada prompt yang di-hardcode di sini.
     */
    public function isiPengguna(AiEmployee $karyawan, AiJob $job, string $pesan, string $ingatan): string
    {
        if (! in_array($karyawan->code, ['designer', 'publisher'], true)) {
            return SkemaSekretaris::isiPengguna($pesan, null, $ingatan);
        }

        $produk = Katalog::untukJob($job)['produk'];

        if ($karyawan->code === 'designer') {
            return SkemaDesainer::isiPengguna($pesan, null, $ingatan, $produk);
        }

        return SkemaPublisher::isiPengguna(
            $pesan.Katalog::blokDesain(Katalog::desainUntuk($job, $produk)),
            null,
            $ingatan,
            $produk,
        );
    }

    /**
     * Tahan job Designer/Publisher yang produknya belum jelas (D-072).
     *
     * Dipanggil SEBELUM job diklaim, jadi job yang ditahan tidak menghabiskan
     * `dispatch_count` dan tetap bisa dilanjutkan lewat tombol. Bayu yang
     * menjawab; tidak ada model yang dipanggil hanya untuk bertanya.
     */
    private function produkBelumJelas(AiJob $job): bool
    {
        $karyawan = $job->employee;

        if (! $karyawan || ! TanyaProduk::perluProduk($karyawan)) {
            return false;
        }

        $cari = Katalog::untukJob($job);

        if ($cari['produk'] !== null) {
            return false;
        }

        $chat = (string) ((($job->input['tg']['chat_id'] ?? '') ?: '')
            ?: config('kantor_ai.telegram.chat_id', ''));

        app(TanyaProduk::class)->kirim($karyawan, $job, $chat, $cari['pilihan']);

        return true;
    }

    /**
     * HMAC job_id dengan kunci n8n. Bukan token acak yang disimpan: tidak
     * perlu kolom baru, tidak perlu dibersihkan, dan tetap tidak bisa dipalsu
     * tanpa `services.n8n.key`.
     */
    public function kunciJob(int $jobId): string
    {
        return hash_hmac('sha256', 'job:'.$jobId, (string) config('services.n8n.key', ''));
    }

    public function kunciJobSah(int $jobId, string $kunci): bool
    {
        return hash_equals($this->kunciJob($jobId), $kunci);
    }

    /** Job yang gagal diserahkan dikembalikan ke antrian apa adanya. */
    private function kembalikan(int $jobId, string $alasan): void
    {
        DB::table('ai_jobs')->where('id', $jobId)->update([
            'status' => AiJob::STATUS_QUEUED,
            'error' => mb_substr($alasan, 0, 2000),
            'updated_at' => now(),
        ]);

        Log::warning('[KantorAi] Job dikembalikan ke antrian.', ['job' => $jobId, 'alasan' => $alasan]);
    }

    /**
     * POST ke webhook n8n dengan header X-N8N-Key (aturan keras #6).
     *
     * Timeout pendek dan sengaja: dispatcher hanya perlu tahu bahwa n8n
     * MENERIMA jobnya. Yang menunggu LLM selesai adalah eksekusi n8n, bukan
     * proses scheduler Laravel — kalau ditunggu, satu job lambat memblokir
     * seluruh putaran.
     */
    private function panggilN8n(string $url, array $body): bool
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-N8N-Key: '.(string) config('services.n8n.key', ''),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);

        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($http < 200 || $http >= 300) {
            Log::warning('[KantorAi] Webhook job n8n menolak.', [
                'http' => $http, 'curl' => $err, 'balasan' => mb_substr((string) $resp, 0, 300),
            ]);

            return false;
        }

        return true;
    }
}
