<?php

namespace App\Console\Commands;

use App\Models\AiNotice;
use App\Services\KantorAi\TelegramKantorAi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Cek saldo DeepSeek sekali sehari, beri tahu kalau di bawah ambang.
 *
 * Perintah induk menyebut ini sebagai "workflow harian" di n8n. Dikerjakan di
 * scheduler Laravel, bukan n8n, dengan alasan yang sama seperti D-028: cron
 * reminder sudah ada di Laravel, dan menaruh pengingat uang di n8n berarti
 * notifikasi saldo ikut mati setiap kali n8n mati — padahal saat n8n mati
 * itulah Bayu paling tidak akan sadar. Di sini satu service yang sudah jalan
 * 24 jam menanggung keduanya. (Aturan kerja perintah induk #3: pilih opsi
 * paling sederhana yang tidak merusak yang sudah jalan, catat, lanjut.)
 */
class CekSaldoDeepseekCommand extends Command
{
    protected $signature = 'kantor-ai:cek-saldo {--kering : Jangan kirim notifikasi, tampilkan saja}';

    protected $description = 'Cek saldo DeepSeek dan beri tahu Bayu kalau di bawah ambang.';

    public function handle(TelegramKantorAi $tg): int
    {
        $cfg = (array) config('kantor_ai.provider.deepseek', []);
        $url = (string) ($cfg['saldo_url'] ?? '');

        if ($url === '') {
            $this->error('config kantor_ai.provider.deepseek.saldo_url kosong.');

            return self::FAILURE;
        }

        $key = '';

        foreach ((array) ($cfg['env_key'] ?? []) as $nama) {
            $isi = (string) env($nama, '');

            if ($isi !== '') {
                $key = trim(explode(',', $isi)[0]);

                break;
            }
        }

        if ($key === '') {
            $this->warn('DEEPSEEK_API_KEYS kosong, saldo tidak bisa dicek.');

            return self::SUCCESS;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$key, 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);

        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($http !== 200) {
            Log::warning('[KantorAi] Cek saldo DeepSeek gagal.', ['http' => $http, 'curl' => $err]);
            $this->error("Gagal: HTTP {$http} {$err}");

            return self::FAILURE;
        }

        $data = json_decode((string) $resp, true);
        $saldo = null;

        foreach ((array) ($data['balance_infos'] ?? []) as $b) {
            if (($b['currency'] ?? '') === 'USD') {
                $saldo = (float) ($b['total_balance'] ?? 0);
            }
        }

        if ($saldo === null) {
            $this->warn('Balasan DeepSeek tidak memuat saldo USD.');

            return self::FAILURE;
        }

        $ambang = (float) config('kantor_ai.budget.saldo_minimal_usd', 1.0);

        $this->line(sprintf('Saldo DeepSeek: $%.2f (ambang $%.2f)', $saldo, $ambang));

        if ($saldo >= $ambang) {
            return self::SUCCESS;
        }

        if ($this->option('kering')) {
            $this->warn('Di bawah ambang. --kering: notifikasi tidak dikirim.');

            return self::SUCCESS;
        }

        // Sekali sehari, dijaga unique (code, tanggal) di database — bukan
        // oleh variabel di memori yang hilang setiap service restart.
        if (! AiNotice::klaim(AiNotice::SALDO_RENDAH, ['saldo_usd' => $saldo, 'ambang_usd' => $ambang])) {
            $this->line('Notifikasi saldo sudah dikirim hari ini.');

            return self::SUCCESS;
        }

        $tg->kirim(sprintf(
            "Saldo DeepSeek tinggal \$%.2f (ambang \$%.2f).\n"
                ."Kalau habis, karyawan AI otomatis pindah ke provider gratis.",
            $saldo,
            $ambang
        ));

        $this->warn('Notifikasi saldo rendah dikirim.');

        return self::SUCCESS;
    }
}
