<?php

namespace App\Services\KantorAi;

use Illuminate\Support\Facades\Log;

/**
 * Pengirim notifikasi Telegram untuk Kantor AI.
 *
 * Tidak memakai TelegramService yang sudah ada karena kelas itu membaca
 * `env('TELEGRAM_BOT_TOKEN')` langsung di dalam method — token bot PRODUKSI,
 * tanpa cara menimpanya. Fase 1 hanya boleh memakai bot test (aturan keras
 * #5), jadi tokennya dibaca dari config: `KANTOR_AI_TELEGRAM_TOKEN` kalau
 * ada, baru jatuh ke token produksi.
 *
 * Mengirim pesan keluar TIDAK menyentuh webhook bot produksi — yang dilarang
 * D-027 adalah memindahkan webhook-nya. Tapi selama KANTOR_AI_TELEGRAM_TOKEN
 * belum diisi, notifikasi ini akan muncul di chat produksi, dan itu disebut
 * di docs/LANGKAH-MANUAL.md supaya tidak jadi kejutan.
 */
class TelegramKantorAi
{
    /** @return bool true kalau Telegram menerima pesannya. */
    public function kirim(string $pesan, ?string $chatId = null): bool
    {
        $token = (string) config('kantor_ai.telegram.token', '');
        $chatId ??= (string) config('kantor_ai.telegram.chat_id', '');

        if ($token === '' || $chatId === '') {
            // Gagal tertutup dan BERSUARA: notifikasi yang hilang tanpa jejak
            // adalah cara paling rapi untuk tidak pernah tahu budget habis.
            Log::warning('[KantorAi] Notifikasi Telegram tidak terkirim: token atau chat_id kosong.');

            return false;
        }

        $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'chat_id' => $chatId,
                'text' => $pesan,
                'disable_web_page_preview' => true,
            ], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ]);

        $resp = curl_exec($ch);
        $kode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($kode !== 200) {
            Log::warning('[KantorAi] Telegram menolak notifikasi.', [
                'http' => $kode,
                'curl' => $err,
                // Isi balasan Telegram TIDAK memuat token, jadi aman dicatat.
                'balasan' => mb_substr((string) $resp, 0, 300),
            ]);

            return false;
        }

        return true;
    }
}
