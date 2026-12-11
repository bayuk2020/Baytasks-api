<?php

namespace App\Services\KantorAi;

use App\Models\AiNotice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Penjaga workflow n8n (D-072): memastikan gerbang dan workflow job AKTIF,
 * dan mengaktifkannya kembali kalau tidak.
 *
 * Kenapa ada, dan ini bukan kehati-hatian berlebihan: kegagalan yang sama
 * sudah terjadi DUA KALI di mesin ini. `n8n import:workflow` menonaktifkan
 * workflow yang diimpornya (D-067), dan gerbang yang nonaktif membuat
 * Telegram menerima `404 Not Found` untuk SETIAP update. Akibatnya bukan
 * "satu tombol tidak jalan": seluruh pesan masuk hilang, tanpa satu baris
 * pun di `ai_jobs`, tanpa error di mana pun. Dari sisi Bayu, keempat botnya
 * sekadar diam.
 *
 * Yang tidak boleh dilakukan penjaga ini:
 *   - Membelanjakan uang untuk memeriksa. Workflow job TIDAK di-POST:
 *     POST ke situ menjalankan sesuatu. Yang diperiksa hanya apakah
 *     webhooknya TERDAFTAR, lewat kalimat 404 yang berbeda.
 *   - Me-restart n8n sendiri. Kalau prosesnya mati, yang dilakukan hanya
 *     memberi tahu — restart otomatis yang gagal berulang akan jadi
 *     lingkaran yang lebih sulit dibaca daripada n8n yang jelas mati.
 *   - Membanjiri Telegram. Perbaikan nyata dikabarkan setiap kali (jarang,
 *     dan penting); "n8n tidak bisa dihubungi" dikabarkan sekali sehari
 *     lewat `ai_notices`.
 */
final class JagaN8n
{
    /** Kalimat n8n untuk webhook yang terdaftar tapi methodnya beda. */
    private const PERTANDA_AKTIF = 'not registered for GET requests';

    public function __construct(private TelegramKantorAi $tg) {}

    /**
     * Satu putaran periksa-dan-perbaiki.
     *
     * @return array{aktif: bool, hasil: array<int, array<string, mixed>>, perbaikan: int, mati: bool}
     */
    public function putaran(): array
    {
        $cfg = (array) config('kantor_ai.n8n.jaga', []);

        if (! ($cfg['aktif'] ?? false)) {
            return ['aktif' => false, 'hasil' => [], 'perbaikan' => 0, 'mati' => false];
        }

        $hasil = [];
        $perbaikan = 0;
        $mati = false;

        foreach ((array) ($cfg['workflow'] ?? []) as $wf) {
            $periksa = $this->periksa($wf);

            // Flag tersimpan diperiksa TERPISAH dari webhooknya, dan bisa
            // berbeda: n8n yang sedang jalan tetap melayani webhook workflow
            // yang sudah dinonaktifkan sampai restart berikutnya (terukur
            // 2026-12-11). "Hidup sekarang, hilang sesudah restart" tetap
            // sebuah kerusakan, jadi diperlakukan sebagai mati.
            $flag = $this->flagTersimpan((string) ($wf['id'] ?? ''), $cfg);

            if ($flag === false) {
                $periksa['keadaan'] = 'mati';
                $periksa['catatan'] = 'flag active=false di n8n (webhook masih terdaftar sampai restart)';
            }

            $periksa['flag_active'] = $flag;

            if ($periksa['keadaan'] === 'hidup') {
                $hasil[] = $periksa;

                continue;
            }

            if ($periksa['keadaan'] === 'tak-terhubung') {
                $mati = true;
                $hasil[] = $periksa;

                continue;
            }

            // Mati tapi n8n hidup: aktifkan ulang, lalu periksa LAGI. Tanpa
            // periksa ulang, laporannya cuma "saya menjalankan perintahnya",
            // bukan "pintunya hidup".
            $aktifkan = $this->aktifkan((string) $wf['id'], $cfg);
            $ulang = $this->periksa($wf);

            $periksa['perbaikan'] = $aktifkan;
            $periksa['sesudah'] = $ulang['keadaan'];
            $hasil[] = $periksa;

            if ($ulang['keadaan'] === 'hidup') {
                $perbaikan++;
            }

            $this->kabarkanPerbaikan($wf, $aktifkan, $ulang['keadaan']);
        }

        if ($mati) {
            $this->kabarkanMati();
        }

        return ['aktif' => true, 'hasil' => $hasil, 'perbaikan' => $perbaikan, 'mati' => $mati];
    }

    /**
     * Keadaan satu workflow: 'hidup' | 'mati' | 'tak-terhubung'.
     *
     * @param  array<string, mixed>  $wf
     * @return array<string, mixed>
     */
    public function periksa(array $wf): array
    {
        $url = (string) ($wf['url'] ?? '');
        $cara = (string) ($wf['cara'] ?? 'daftar');

        $dasar = ['id' => $wf['id'] ?? '', 'nama' => $wf['nama'] ?? '', 'cara' => $cara];

        if ($url === '') {
            return $dasar + ['keadaan' => 'mati', 'http' => 0, 'catatan' => 'url kosong'];
        }

        try {
            $r = $cara === 'post'
                // Secret kosong: Laravel menolak di langkah pertama, jadi
                // tidak ada job dan tidak ada model yang dipanggil. Yang
                // dibuktikan justru rantai lengkapnya — n8n hidup, node
                // HTTP-nya bisa memanggil Laravel, dan Laravel menjawab.
                ? Http::timeout(10)->post($url, [])
                : Http::timeout(10)->get($url);
        } catch (\Throwable $e) {
            return $dasar + [
                'keadaan' => 'tak-terhubung',
                'http' => 0,
                'catatan' => mb_substr($e->getMessage(), 0, 160),
            ];
        }

        $http = $r->status();
        $isi = mb_substr($r->body(), 0, 300);

        if ($cara === 'post') {
            return $dasar + [
                'keadaan' => $http === 200 ? 'hidup' : 'mati',
                'http' => $http,
                'catatan' => $http === 200 ? '' : $isi,
            ];
        }

        $terdaftar = str_contains($isi, self::PERTANDA_AKTIF);

        return $dasar + [
            'keadaan' => $terdaftar ? 'hidup' : 'mati',
            'http' => $http,
            'catatan' => $terdaftar ? '' : $isi,
        ];
    }

    /**
     * Flag `active` yang TERSIMPAN di n8n, lewat API publiknya.
     *
     * Mengembalikan null kalau tidak bisa dipastikan — kunci API belum
     * diisi, n8n menolak, atau jawabannya tidak berbentuk. Null berarti
     * "tidak tahu", dan tidak tahu tidak boleh memicu perbaikan: penjaga
     * yang mengaktifkan ulang workflow setiap 5 menit karena tidak bisa
     * membaca flagnya lebih buruk daripada penjaga yang diam.
     *
     * @param  array<string, mixed>  $cfg
     */
    public function flagTersimpan(string $id, array $cfg): ?bool
    {
        $base = rtrim((string) ($cfg['api_base'] ?? ''), '/');
        $key = (string) ($cfg['api_key'] ?? '');

        if ($id === '' || $base === '' || $key === '') {
            return null;
        }

        try {
            $r = Http::timeout(10)
                ->withHeaders(['X-N8N-API-KEY' => $key])
                ->get($base.'/workflows/'.$id);
        } catch (\Throwable $e) {
            Log::info('[KantorAi] Flag active n8n tidak terbaca.', [
                'workflow' => $id,
                'sebab' => mb_substr($e->getMessage(), 0, 160),
            ]);

            return null;
        }

        if (! $r->successful()) {
            return null;
        }

        $nilai = $r->json('active');

        return is_bool($nilai) ? $nilai : null;
    }

    /**
     * Aktifkan ulang lewat CLI n8n.
     *
     * `publish:workflow --id=<id>` lebih dulu, `update:workflow
     * --id=<id> --active=true` sebagai cadangan. Urutannya diukur, bukan
     * ditebak: n8n di mesin ini menjawab `update:workflow` dengan "WARNING:
     * The update:workflow command is deprecated. Please use:
     * publish:workflow". Perintah lama masih bekerja hari ini, jadi ia
     * dipertahankan sebagai cadangan untuk versi n8n yang belum punya
     * `publish:workflow` — tapi yang dicoba pertama yang tidak deprecated.
     *
     * Lewat Process, bukan `exec()`: Process memberi exit code dan keluaran
     * yang bisa ditulis ke log. Batas 180 detik karena CLI n8n memuat
     * seluruh daftar node dulu — di mesin ini puluhan detik, dan itu wajar,
     * bukan tanda macet.
     *
     * @param  array<string, mixed>  $cfg
     * @return array{ok: bool, catatan: string}
     */
    public function aktifkan(string $id, array $cfg): array
    {
        $bin = (string) ($cfg['cli'] ?? '');
        $node = (string) ($cfg['node'] ?? 'node');

        if ($id === '' || $bin === '') {
            return ['ok' => false, 'catatan' => 'id atau jalur CLI n8n belum diisi'];
        }

        $catatan = [];

        foreach ([
            ['publish:workflow', '--id='.$id],
            ['update:workflow', '--id='.$id, '--active=true'],
        ] as $perintah) {
            try {
                $p = new Process(array_merge([$node, $bin], $perintah));
                $p->setTimeout(180);
                $p->run();

                $keluar = trim($p->getOutput()."\n".$p->getErrorOutput());
                $catatan[] = $perintah[0].': '.mb_substr($keluar, -160);

                if ($p->isSuccessful()) {
                    return ['ok' => true, 'catatan' => mb_substr(implode(' | ', $catatan), 0, 400)];
                }
            } catch (ProcessFailedException|\Throwable $e) {
                $catatan[] = $perintah[0].': '.mb_substr($e->getMessage(), 0, 160);
            }
        }

        return ['ok' => false, 'catatan' => mb_substr(implode(' | ', $catatan), 0, 400)];
    }

    /** @param  array<string, mixed>  $wf */
    private function kabarkanPerbaikan(array $wf, array $aktifkan, string $sesudah): void
    {
        $nama = (string) ($wf['nama'] ?? $wf['id'] ?? '?');

        $teks = $sesudah === 'hidup'
            ? "Workflow n8n \"{$nama}\" sempat NONAKTIF dan sudah saya aktifkan ulang."
                ."\nSelama mati, semua yang lewat pintu itu hilang tanpa jejak."
                ."\nBiasanya ini akibat `n8n import:workflow`, yang menonaktifkan (D-067)."
            : "Workflow n8n \"{$nama}\" NONAKTIF dan GAGAL saya aktifkan ulang."
                ."\nSelama ini pesan Telegram ke Kantor AI tidak akan sampai."
                ."\nJalankan sendiri:"
                ."\n  n8n update:workflow --id=".($wf['id'] ?? '?')." --active=true"
                ."\nKeluaran: ".($aktifkan['catatan'] ?: '(kosong)');

        $this->tg->kirim($teks);

        Log::warning('[KantorAi] Penjaga n8n bertindak.', [
            'workflow' => $nama,
            'aktifkan_ok' => $aktifkan['ok'],
            'sesudah' => $sesudah,
            'catatan' => $aktifkan['catatan'],
        ]);
    }

    /**
     * n8n tidak bisa dihubungi: sekali sehari saja.
     *
     * Dibatasi karena kalau servicenya mati, penjaga ini berjalan 288 kali
     * sehari — dan 288 pesan yang sama membuat pesan ke-289 tidak dibaca
     * siapa pun.
     */
    private function kabarkanMati(): void
    {
        if (! AiNotice::klaim('n8n_tak_terhubung')) {
            return;
        }

        $this->tg->kirim(
            "n8n tidak bisa dihubungi di 127.0.0.1:5678."
            ."\nBayTasks tetap jalan; yang berhenti hanya karyawan AI."
            ."\nCek: (Get-Service n8n).Status"
            ."\nHidupkan: Start-ScheduledTask -TaskName \"Restart-n8n\""
            ."\n\nPesan ini dikirim sekali sehari selama keadaannya sama."
        );
    }
}
