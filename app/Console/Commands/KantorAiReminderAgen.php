<?php

namespace App\Console\Commands;

use App\Models\AiEmployee;
use App\Models\AiReminder;
use App\Services\IzinNotifikasi;
use App\Services\KantorAi\LlmService;
use App\Services\KantorAi\TelegramKantorAi;
use App\Support\WaktuKantorAi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reminder agen (D-073 BAGIAN 3).
 *
 * Bedanya dengan reminder lama: kalimatnya ditulis model sesuai konteks,
 * ulangannya berbeda tiap kali, dan ada tombol untuk menjawabnya.
 *
 * EDGE CASE yang sengaja ditangani di sini -- ditulis dulu sebelum kodenya
 * (aturan keras #11), karena semuanya pernah benar-benar terjadi di proyek
 * ini:
 *
 * 1. SCHEDULER MATI, lalu hidup lagi dengan tumpukan reminder lewat waktu.
 *    Yang lewat lebih dari satu jam TIDAK dikirim susulan; statusnya jadi
 *    `menyerah` supaya masuk rekap pagi. Dibanjiri 20 pesan sekaligus jam
 *    tiga pagi lebih buruk daripada tidak diingatkan.
 * 2. DUA PUTARAN BERSAMAAN (worker lambat, scheduler menumpuk). Satu
 *    Cache::lock 50 detik, dan status diubah SEBELUM pesan dikirim.
 * 3. LLM GAGAL atau lambat. Ada kalimat cadangan; reminder tetap berangkat.
 *    Yang tidak boleh: reminder batal gara-gara model sedang rewel.
 * 4. TELEGRAM MENOLAK (token dirotasi, bot diblokir). Jawaban dibaca,
 *    kegagalan dicatat, dan barisnya TIDAK dianggap terkirim -- jadi dicoba
 *    lagi di putaran berikutnya, bukan hilang diam-diam.
 * 5. JAM DIAM dan Sleep Mode. Dipakai ulang dari IzinNotifikasi yang sudah
 *    ada, bukan aturan jam baru yang harus dirawat terpisah.
 * 6. TASK SUDAH SELESAI lewat jalur lain (papan BayTasks, bot lama). Dicek
 *    tiap putaran: kalau `completed_at` terisi, reminder ikut selesai tanpa
 *    mengirim apa pun.
 */
class KantorAiReminderAgen extends Command
{
    protected $signature = 'kantor-ai:reminder-agen';

    protected $description = 'Kirim pengingat yang kalimatnya ditulis model, dengan tombol Sudah / Tunda / Batal';

    /** Lewat sejauh ini, susulannya tidak berguna lagi. */
    private const BATAS_TELAT_MENIT = 60;

    public function handle(TelegramKantorAi $tg): int
    {
        $kunci = Cache::lock('kantor-ai:reminder-agen', 50);

        if (! $kunci->get()) {
            return self::SUCCESS;
        }

        try {
            return $this->jalankan($tg);
        } finally {
            $kunci->release();
        }
    }

    private function jalankan(TelegramKantorAi $tg): int
    {
        $sekarang = WaktuKantorAi::sekarang();

        $antre = AiReminder::where('status', AiReminder::STATUS_MENUNGGU)
            ->where('kirim_ke', '<=', $sekarang)
            ->orderBy('kirim_ke')
            ->limit(20)
            ->get();

        if ($antre->isEmpty()) {
            return self::SUCCESS;
        }

        // Jam diam dan Sleep Mode diperiksa SEKALI, bukan per baris.
        $izin = IzinNotifikasi::periksa('', true);
        $terkirim = 0;
        $ditunda = 0;

        foreach ($antre as $r) {
            $task = $r->task;

            if (! $task) {
                $r->update(['status' => AiReminder::STATUS_BATAL]);

                continue;
            }

            // Edge case 6: sudah selesai di tempat lain.
            if ($task->completed_at !== null) {
                $r->update([
                    'status' => AiReminder::STATUS_SELESAI,
                    'dijawab_pada' => $sekarang,
                ]);

                continue;
            }

            // Edge case 1: terlalu telat untuk berguna.
            if ($r->kirim_ke->diffInMinutes($sekarang) > self::BATAS_TELAT_MENIT) {
                $r->update(['status' => AiReminder::STATUS_MENYERAH]);
                Log::info('[kantor-ai:reminder-agen] Dilewati karena terlalu telat.', [
                    'reminder' => $r->id,
                    'telat_menit' => $r->kirim_ke->diffInMinutes($sekarang),
                ]);

                continue;
            }

            // Edge case 5: jam diam. Bukan dibuang -- digeser.
            if (! $izin['boleh']) {
                $r->update(['kirim_ke' => $sekarang->copy()->addMinutes(AiReminder::JEDA_MENIT)]);
                $ditunda++;

                continue;
            }

            if ($this->kirimSatu($tg, $r, $task, $sekarang)) {
                $terkirim++;
            }
        }

        if ($terkirim > 0 || $ditunda > 0) {
            $this->info("terkirim={$terkirim} ditunda={$ditunda}");
        }

        return self::SUCCESS;
    }

    private function kirimSatu(TelegramKantorAi $tg, AiReminder $r, $task, $sekarang): bool
    {
        $kalimat = $this->kalimat($r, $task);

        $tombol = [[
            ['text' => '✅ Sudah', 'callback_data' => 'r|ok|'.$r->id],
            ['text' => '⏰ Tunda 10 menit', 'callback_data' => 'r|tunda|'.$r->id],
            ['text' => '❌ Batal', 'callback_data' => 'r|batal|'.$r->id],
        ]];

        $hasil = $tg->kirimPesan($kalimat, $r->chat_id ?: null, $r->bot, $tombol);

        // Edge case 4: jawaban Telegram dibaca, bukan diasumsikan.
        if (($hasil['ok'] ?? false) !== true) {
            Log::error('[kantor-ai:reminder-agen] Telegram menolak.', [
                'reminder' => $r->id,
                'hasil' => $hasil,
            ]);

            // Tidak dihitung sebagai ingatan: dicoba lagi menit depan.
            $r->update(['kirim_ke' => $sekarang->copy()->addMinute()]);

            return false;
        }

        $ke = $r->sudah_diingatkan + 1;

        $r->update([
            'sudah_diingatkan' => $ke,
            'kalimat_terakhir' => $kalimat,
            'message_id_terakhir' => $hasil['message_id'] ?? null,
            'kirim_ke' => $sekarang->copy()->addMinutes(AiReminder::JEDA_MENIT),
            'status' => $ke >= AiReminder::MAKS_INGAT
                ? AiReminder::STATUS_MENYERAH
                : AiReminder::STATUS_MENUNGGU,
        ]);

        Log::info('[kantor-ai:reminder-agen] Terkirim.', [
            'reminder' => $r->id,
            'task' => $task->id,
            'ke' => $ke,
            'message_id' => $hasil['message_id'] ?? null,
        ]);

        return true;
    }

    /**
     * Kalimat pengingat, ditulis model sesuai konteksnya.
     *
     * Model murah tanpa thinking (D-016): ini satu kalimat, bukan karangan.
     * Kalau model gagal, kalimat cadangan dipakai -- reminder tidak boleh
     * batal gara-gara model sedang rewel (edge case 3).
     */
    private function kalimat(AiReminder $r, $task): string
    {
        $ke = $r->sudah_diingatkan + 1;
        $jam = WaktuKantorAi::sekarang()->format('H:i');
        $jatuh = $task->due_at ? date('H:i', strtotime((string) $task->due_at)) : $jam;

        $cadangan = $ke === 1
            ? "Waktunya: {$task->title} (dijadwalkan {$jatuh})."
            : "Masih menunggu: {$task->title}. Ini pengingat ke-{$ke}.";

        $karyawan = AiEmployee::where('code', $r->bot)->first();

        if (! $karyawan) {
            return $cadangan;
        }

        $riwayat = $r->kalimat_terakhir
            ? "Kalimat yang sudah dipakai sebelumnya (JANGAN diulang):\n\"{$r->kalimat_terakhir}\""
            : 'Ini pengingat pertama.';

        $aturan = <<<ATURAN
        Kamu menulis SATU pengingat pendek untuk Bayu di Telegram.
        Jawab JSON: {"kalimat": "..."}.

        Aturan:
        - Bahasa Indonesia sehari-hari, maksimal dua kalimat, tanpa emoji.
        - Sebut pekerjaannya apa adanya. Jangan menambah detail yang tidak ada.
        - Jangan menjanjikan apa pun dan jangan bilang "sudah dicatat".
        - Pengingat ke-2 dan seterusnya WAJIB berbeda kalimatnya dari yang
          sebelumnya, dan boleh terdengar makin to the point -- tapi tidak
          menghakimi dan tidak memaksa.
        - Jawab HANYA kalimatnya, tanpa tanda kutip dan tanpa penjelasan.
        ATURAN;

        $isi = <<<ISI
        Pekerjaan: {$task->title}
        Dijadwalkan: {$jatuh} WIB
        Sekarang: {$jam} WIB
        Pengingat ke: {$ke} dari 4

        {$riwayat}
        ISI;

        // BUKAN karyawan baru: ini Sekretaris yang sama, dipinjam sebentar
        // dengan prompt khusus satu kalimat. Salinan di memori (tidak
        // disimpan) supaya prompt penggolong miliknya tidak tertimpa, dan
        // `thinking` dimatikan karena ini satu kalimat, bukan karangan
        // (D-016: model murah, tanpa thinking).
        $set = (array) ($karyawan->model_settings ?? []);
        $set['thinking'] = false;
        $set['batas_keluar'] = 256;

        $penulis = new AiEmployee([
            'code' => $karyawan->code,
            'name' => $karyawan->name,
            'system_prompt' => $aturan,
            'model_primary' => $karyawan->model_primary,
            'model_fallback' => $karyawan->model_fallback,
            'model_settings' => $set,
        ]);
        $penulis->id = $karyawan->id;

        try {
            $jawab = app(LlmService::class)->jalankan($penulis, $isi, [
                'type' => 'object',
                'properties' => ['kalimat' => ['type' => 'string']],
                'required' => ['kalimat'],
            ]);

            $teks = trim((string) ($jawab['json']['kalimat'] ?? ''));

            if (($jawab['ok'] ?? false) && $teks !== '' && mb_strlen($teks) <= 300) {
                return $teks;
            }

            Log::warning('[kantor-ai:reminder-agen] Jawaban model tidak dipakai, pakai cadangan.', [
                'reminder' => $r->id,
                'error' => $jawab['error'] ?? '',
                'panjang' => mb_strlen($teks),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[kantor-ai:reminder-agen] Model gagal menulis kalimat, pakai cadangan.', [
                'reminder' => $r->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $cadangan;
    }
}
