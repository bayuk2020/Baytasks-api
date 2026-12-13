<?php

namespace App\Services\KantorAi;

use Illuminate\Support\Facades\Log;

/**
 * Pengirim pesan Telegram untuk Kantor AI.
 *
 * Tidak memakai TelegramService yang sudah ada karena kelas itu membaca
 * `env('TELEGRAM_BOT_TOKEN')` langsung di dalam method — token bot PRODUKSI,
 * tanpa cara menimpanya. Fase 1 hanya boleh memakai bot test (aturan keras
 * #5), jadi tokennya dibaca dari config.
 *
 * ## Kenapa LARAVEL yang mengirim, bukan node Telegram di n8n (FASE 2)
 *
 * Bukan selera. Node Telegram n8n butuh **credential per bot**, dibuat
 * tangan di UI n8n. Begitu setiap karyawan punya bot sendiri, satu workflow
 * gerbang yang generik TIDAK BISA memakai node itu: ia akan butuh satu
 * credential dan satu node per karyawan, dan itu persis yang dihapus oleh
 * "satu workflow untuk semua bot". Laravel bisa generik karena tokennya
 * dibaca dari `config('kantor_ai.bot.<kode>.token')`.
 *
 * Alasan kedua: keputusan approval bisa datang dari UI BayTasks, di mana n8n
 * tidak terlibat sama sekali. Yang mengedit pesan Telegram setelah itu harus
 * Laravel. Memecah "mengirim" dan "mengedit" ke dua sistem adalah cara
 * paling rapi untuk kehilangan `message_id`.
 *
 * Mengirim pesan keluar TIDAK menyentuh webhook bot produksi — yang dilarang
 * D-027 adalah memindahkan webhook-nya.
 */
class TelegramKantorAi
{
    /**
     * Token bot untuk satu karyawan.
     *
     * `$kode` kosong = notifikasi sistem (budget habis, saldo rendah), yang
     * memang bukan milik karyawan mana pun dan memakai bot default.
     */
    /**
     * Token bot satu karyawan, atau token notifikasi kalau tanpa kode.
     *
     * Pesan karyawan TIDAK pernah jatuh ke token notifikasi. Dulu iya, dan
     * akibatnya terukur: `kantor_ai.telegram.token` jatuh ke
     * TELEGRAM_BOT_TOKEN, jadi balasan dan tombol approval Sekretaris keluar
     * dari bot PRODUKSI (@baytasks_bot). Tombol dari bot produksi mengirim
     * callback ke webhook produksi, yang tidak pernah dilihat Kantor AI --
     * jadi pintu approval Telegram kelihatan hidup padahal mati. Lebih baik
     * tidak terkirim dan tercatat di log daripada terkirim dari bot yang
     * salah (aturan keras #5, D-027).
     *
     * Tanpa kode (notifikasi anggaran FASE 1) cadangan itu tetap ada: isinya
     * hanya satu arah, tidak ada tombol, dan sudah didokumentasikan di
     * config/kantor_ai.php.
     */
    public function token(?string $kode = null): string
    {
        $bawaan = (string) config('kantor_ai.telegram.token', '');

        if ($kode === null || $kode === '') {
            return $bawaan;
        }

        // Karyawan tanpa tokennya sendiri DIAM. Tidak ada cadangan, dan itu
        // disengaja: `kantor_ai.telegram.token` jatuh ke `TELEGRAM_BOT_TOKEN`
        // — bot PRODUKSI — kalau `KANTOR_AI_TELEGRAM_TOKEN` kosong, dan di
        // mesin ini memang kosong. Cadangan apa pun di sini berarti karyawan
        // mengirim dari bot produksi, yang dilarang (aturan keras #5,
        // D-027). Itu sudah pernah terjadi dua kali di FASE 2.
        //
        // Harganya nyata dan harus disebut: approval bisa tercatat `pending`
        // selama 72 jam tanpa Bayu pernah melihatnya — terjadi pada approval
        // #131 (publisher, aksi `terbit`). Jalan keluarnya BUKAN melonggarkan
        // aturan ini, tapi mengisi `KANTOR_AI_TELEGRAM_TOKEN` dengan token
        // bot TEST (C1 FASE 4), lalu `kantor-ai:kirim-ulang-approval`.
        return (string) config('kantor_ai.bot.'.strtolower($kode).'.token', '');
    }

    /** Secret webhook yang sah untuk satu karyawan. */
    public function secret(string $kode): string
    {
        return (string) config('kantor_ai.bot.'.strtolower($kode).'.secret', '');
    }

    /**
     * @return bool true kalau Telegram menerima pesannya.
     *
     * Tanda tangan lama dipertahankan: BudgetLlm dan `kantor-ai:cek-saldo`
     * memanggilnya dan memperlakukan hasilnya sebagai bool.
     */
    public function kirim(string $pesan, ?string $chatId = null): bool
    {
        return $this->kirimPesan($pesan, $chatId)['ok'];
    }

    /**
     * Kirim satu pesan, dan kembalikan `message_id`-nya.
     *
     * `message_id` dipakai approval: tanpa itu, pesan tombol tidak bisa
     * diedit setelah keputusan datang dari pintu yang lain.
     *
     * @param  array|null  $tombol  inline keyboard: [[['text'=>..,'callback_data'=>..]]]
     * @param  bool  $mintaBalasan  buka kotak balasan Telegram (force_reply)
     * @return array{ok: bool, message_id: ?int, http: int}
     */
    public function kirimPesan(
        string $pesan,
        ?string $chatId = null,
        ?string $kode = null,
        ?array $tombol = null,
        bool $mintaBalasan = false,
    ): array {
        $chatId ??= (string) config('kantor_ai.telegram.chat_id', '');

        $body = [
            'chat_id' => $chatId,
            'text' => $pesan,
            'disable_web_page_preview' => true,
        ];

        if ($tombol !== null && $tombol !== []) {
            $body['reply_markup'] = ['inline_keyboard' => $tombol];
        }

        // `force_reply`: Telegram membuka kotak balasan yang sudah menempel
        // ke pesan ini. Itu yang membuat jawaban bebas-teks bisa dikenali
        // tanpa menyimpan state "sedang menunggu jawaban" di mana pun —
        // update yang masuk membawa `reply_to_message.message_id` sendiri
        // (D-072, alasan penolakan).
        if ($mintaBalasan) {
            $body['reply_markup'] = ['force_reply' => true, 'selective' => false];
        }

        $r = $this->panggil('sendMessage', $body, $kode, $chatId);

        return [
            'ok' => $r['ok'],
            'message_id' => isset($r['hasil']['result']['message_id'])
                ? (int) $r['hasil']['result']['message_id']
                : null,
            'http' => $r['http'],
        ];
    }

    /**
     * Ganti isi pesan yang sudah terkirim, dan buang tombolnya.
     *
     * Inilah yang membuat pintu yang kalah terlihat: begitu satu pintu
     * memutuskan, tombol di Telegram hilang, jadi tidak ada yang mengklik
     * tombol mati lalu bertanya-tanya kenapa tidak terjadi apa-apa.
     */
    public function editPesan(
        string $chatId,
        int $messageId,
        string $pesan,
        ?string $kode = null,
        ?array $tombol = null,
    ): bool {
        $body = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $pesan,
            'disable_web_page_preview' => true,
            // Kirim reply_markup kosong secara EKSPLISIT. Tanpa field ini
            // Telegram membiarkan tombol lama tetap menempel.
            'reply_markup' => ['inline_keyboard' => $tombol ?? []],
        ];

        return $this->panggil('editMessageText', $body, $kode, $chatId)['ok'];
    }

    /**
     * Hentikan animasi "loading" di tombol yang baru diklik.
     *
     * Wajib dalam 10 detik, kalau tidak Telegram menampilkan tanda seru di
     * sisi Bayu walaupun keputusannya sudah tercatat.
     */
    public function jawabCallback(string $callbackId, string $teks = '', ?string $kode = null): bool
    {
        return $this->panggil('answerCallbackQuery', [
            'callback_query_id' => $callbackId,
            'text' => mb_substr($teks, 0, 200),
        ], $kode, null)['ok'];
    }

    /**
     * @return array{ok: bool, http: int, hasil: array}
     */
    /**
     * Kirim satu foto dengan keterangan (FASE 4).
     *
     * Beda jalur dari `kirimPesan`: Telegram menerima berkas lewat
     * multipart/form-data, bukan JSON, jadi tidak bisa lewat `panggil()`.
     *
     * Dua batas Telegram yang ditangani di sini, bukan dibiarkan jadi error
     * yang membingungkan:
     *   - foto maksimal 10 MB lewat `sendPhoto`; yang lebih besar dikirim
     *     sebagai dokumen (`sendDocument`, batas 50 MB) supaya tetap sampai.
     *   - `caption` maksimal 1024 karakter; yang lebih panjang dipotong di
     *     sini dan sisanya tanggung jawab pemanggil (biasanya dikirim
     *     sebagai pesan teks terpisah sesudahnya).
     *
     * @return array{ok: bool, message_id: ?int, http: int, sebagai: string}
     */
    public function kirimFoto(string $path, string $keterangan = '', ?string $chatId = null, ?string $kode = null): array
    {
        $chatId ??= (string) config('kantor_ai.telegram.chat_id', '');
        $token = $this->token($kode);

        if ($token === '' || $chatId === '' || ! is_file($path)) {
            Log::warning('[KantorAi] Foto tidak dikirim.', [
                'kode' => $kode,
                'ada_token' => $token !== '',
                'ada_berkas' => is_file($path),
            ]);

            return ['ok' => false, 'message_id' => null, 'http' => 0, 'sebagai' => ''];
        }

        $bytes = (int) filesize($path);
        $sebagai = $bytes > 10 * 1024 * 1024 ? 'document' : 'photo';
        $metode = $sebagai === 'photo' ? 'sendPhoto' : 'sendDocument';

        $ch = curl_init("https://api.telegram.org/bot{$token}/{$metode}");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'chat_id' => $chatId,
                'caption' => mb_substr($keterangan, 0, 1024),
                $sebagai => new \CURLFile($path, 'image/png', basename($path)),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Lebih panjang daripada kirim teks: yang naik ratusan KB lewat
            // sambungan rumah, bukan satu baris JSON.
            CURLOPT_TIMEOUT => 90,
        ]);

        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($http !== 200) {
            Log::warning('[KantorAi] Telegram menolak foto.', [
                'http' => $http,
                'curl' => $err,
                'resp' => mb_substr((string) $resp, 0, 300),
            ]);

            return ['ok' => false, 'message_id' => null, 'http' => $http, 'sebagai' => $sebagai];
        }

        $data = json_decode((string) $resp, true);

        return [
            'ok' => (bool) ($data['ok'] ?? false),
            'message_id' => isset($data['result']['message_id']) ? (int) $data['result']['message_id'] : null,
            'http' => $http,
            'sebagai' => $sebagai,
        ];
    }

    private function panggil(string $metode, array $body, ?string $kode, ?string $chatId): array
    {
        $token = $this->token($kode);

        if ($token === '' || ($chatId !== null && $chatId === '')) {
            // Gagal tertutup dan BERSUARA: pesan yang hilang tanpa jejak
            // adalah cara paling rapi untuk tidak pernah tahu ada yang rusak.
            Log::error('[KantorAi] Telegram tidak dipanggil: token atau chat_id kosong.', [
                'metode' => $metode,
                'kode' => $kode,
            ]);

            return ['ok' => false, 'http' => 0, 'hasil' => []];
        }

        $ch = curl_init("https://api.telegram.org/bot{$token}/{$metode}");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ]);

        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($http !== 200) {
            // Log::ERROR, bukan warning, dan itu disengaja: `.env` mesin ini
            // memakai LOG_LEVEL=error, jadi seluruh Log::warning dan Log::info
            // dibuang tanpa jejak. Terukur 13 Des 2026: reminder #34 gagal
            // terkirim dua kali dengan `http: 0`, dan pesan curl-nya -- satu-
            // satunya keterangan yang berguna -- hilang karena ditulis sebagai
            // warning. Pesan yang tidak pernah berangkat adalah kegagalan,
            // bukan peringatan.
            Log::error('[KantorAi] Telegram menolak panggilan.', [
                'metode' => $metode,
                'http' => $http,
                'curl' => $err,
                // Balasan Telegram TIDAK memuat token, jadi aman dicatat.
                'balasan' => mb_substr((string) $resp, 0, 300),
            ]);

            return ['ok' => false, 'http' => $http, 'hasil' => []];
        }

        return [
            'ok' => true,
            'http' => $http,
            'hasil' => (array) (json_decode((string) $resp, true) ?? []),
        ];
    }
}
