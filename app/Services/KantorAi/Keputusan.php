<?php

namespace App\Services\KantorAi;

use App\Models\AiJob;
use App\Models\Approval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SATU tempat keputusan approval diambil, apa pun pintunya (aturan keras #4).
 *
 * Dua pintu memanggil kelas ini: tombol Telegram (lewat `Gerbang`) dan UI
 * BayTasks (lewat `ApprovalController`). Keduanya bertemu di satu UPDATE
 * bersyarat di `Approval::putuskan`, jadi yang pertama tiba menang dan yang
 * kalah mendapat "sudah diputuskan via <channel>" — bukan keputusan kedua.
 *
 * Tanpa node Wait (D-018). Approval hidup sebagai BARIS di `approvals` dengan
 * `expires_at`, bukan sebagai eksekusi n8n yang menggantung 72 jam. Ini bukan
 * preferensi: n8n di-restart rutin di mesin ini (sekali di sesi ini saja),
 * dan setiap restart membunuh eksekusi yang sedang menunggu — approval yang
 * hidup di n8n akan hilang tanpa jejak. Akibatnya `approvals.resume_url`
 * tidak lagi ditulis maupun dibaca; kolomnya dibiarkan ada supaya tidak ada
 * ALTER yang tidak perlu.
 */
class Keputusan
{
    public function __construct(private TelegramKantorAi $tg) {}

    /**
     * @param  string  $via  'telegram' | 'baytasks'
     * @return array{menang: bool, singkat: string, pesan: string, status: string}
     */
    public function putuskan(Approval $approval, string $status, string $via): array
    {
        $menang = Approval::putuskan($approval->id, $status, $via);

        $approval->refresh();

        if (! $menang) {
            // Dua kemungkinan, dan Bayu perlu tahu bedanya: pintu lain sudah
            // memutuskan, atau waktunya habis.
            if ($approval->status === Approval::STATUS_PENDING) {
                $this->kedaluwarsakan($approval);

                return [
                    'menang' => false,
                    'singkat' => 'Sudah kedaluwarsa.',
                    'pesan' => 'Permintaan ini sudah kedaluwarsa (lewat '.Approval::JAM_KEDALUWARSA
                        .' jam), jadi tidak dijalankan.',
                    'status' => Approval::STATUS_EXPIRED,
                ];
            }

            $lain = $approval->diputuskanVia() ?? 'pintu lain';

            return [
                'menang' => false,
                'singkat' => 'Sudah diputuskan via '.$lain.'.',
                'pesan' => 'Sudah diputuskan via '.$lain.'. Tidak ada yang berubah.',
                'status' => $approval->status,
            ];
        }

        $pesan = $status === Approval::STATUS_APPROVED
            ? $this->jalankan($approval)
            : 'Oke, tidak dikirim.';

        $this->tutupJob($approval, $status);
        $this->editTelegram($approval, $pesan);

        return [
            'menang' => true,
            'singkat' => $status === Approval::STATUS_APPROVED ? 'Disetujui.' : 'Ditolak.',
            'pesan' => $pesan,
            'status' => $status,
        ];
    }

    /**
     * Jalankan aksi yang baru disetujui.
     *
     * Untuk `wa`: nomornya dicari SEKARANG di `finance_contacts`, bukan
     * disalin ke `payload` waktu approval dibuat. Dua alasan: nomor yang
     * berubah di buku kontak ikut terpakai, dan tidak ada salinan nomor yang
     * menua di JSON. Nomor itu tidak pernah dikirim ke LLM (aturan keras #8)
     * — model hanya pernah melihat NAMA kontaknya.
     *
     * Yang dikirim ke Bayu adalah LINK `wa.me`, bukan pesan WhatsApp yang
     * terkirim sendiri: Kantor AI tidak punya akses WhatsApp, dan satu klik
     * Bayu di link itu adalah pagar terakhir sebelum pesan benar-benar keluar.
     */
    private function jalankan(Approval $approval): string
    {
        $p = (array) ($approval->payload ?? []);

        if (($p['aksi'] ?? '') !== 'wa') {
            return 'Disetujui. Tidak ada aksi otomatis untuk jenis ini.';
        }

        $kontak = trim((string) ($p['kontak'] ?? ''));
        $isi = (string) ($p['isi'] ?? '');

        $nomor = $this->nomorKontak($kontak);

        if ($nomor === null) {
            return "Disetujui, tapi nomor '{$kontak}' tidak ada di buku kontak BayTasks. "
                ."Tambahkan dulu di Finance > Kontak, atau kirim manual.\n\nIsi pesan:\n".$isi;
        }

        $link = 'https://wa.me/'.$nomor.'?text='.rawurlencode($isi);

        return "Disetujui. Tinggal klik ini untuk membuka WhatsApp ke {$kontak}:\n".$link;
    }

    /**
     * Nomor dari `finance_contacts`, dinormalkan ke format internasional
     * tanpa `+` — bentuk yang diterima `wa.me`.
     *
     * Pencarian nama persis dulu, baru LIKE. Persis lebih dulu supaya
     * "Budi" tidak memilih "Budi Santoso" kalau dua-duanya ada.
     */
    private function nomorKontak(string $nama): ?string
    {
        if ($nama === '') {
            return null;
        }

        $baris = DB::table('finance_contacts')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($nama)])
            ->whereNotNull('phone')
            ->first(['phone']);

        if (! $baris) {
            $baris = DB::table('finance_contacts')
                ->where('name', 'like', '%'.$nama.'%')
                ->whereNotNull('phone')
                ->first(['phone']);
        }

        if (! $baris) {
            return null;
        }

        $nomor = preg_replace('/\D/', '', (string) $baris->phone);

        if ($nomor === '' || $nomor === null) {
            return null;
        }

        // 08xx → 628xx. wa.me menolak nomor berawalan 0.
        if (str_starts_with($nomor, '0')) {
            $nomor = '62'.substr($nomor, 1);
        }

        return $nomor;
    }

    /** Tandai satu approval kedaluwarsa, dan jobnya ikut. */
    public function kedaluwarsakan(Approval $approval): bool
    {
        $terubah = DB::table('approvals')
            ->where('id', $approval->id)
            ->where('status', Approval::STATUS_PENDING)
            ->update([
                'status' => Approval::STATUS_EXPIRED,
                'decided_at' => now(),
                'updated_at' => now(),
            ]);

        if ($terubah !== 1) {
            return false;
        }

        $approval->refresh();
        $this->tutupJob($approval, Approval::STATUS_EXPIRED);
        $this->editTelegram(
            $approval,
            'Lewat '.Approval::JAM_KEDALUWARSA.' jam tanpa keputusan, jadi tidak dijalankan.'
        );

        return true;
    }

    /**
     * Job yang menunggu izin ikut berubah status.
     *
     * `expired` untuk approval yang mati, `cancelled` untuk yang ditolak —
     * bukan `failed`. Yang ditolak Bayu bukan kegagalan sistem, dan kalau
     * dihitung sebagai `failed` angka kegagalan di halaman Kantor AI jadi
     * tidak berarti apa-apa.
     */
    private function tutupJob(Approval $approval, string $statusApproval): void
    {
        $status = match ($statusApproval) {
            Approval::STATUS_APPROVED => AiJob::STATUS_DONE,
            Approval::STATUS_EXPIRED => AiJob::STATUS_EXPIRED,
            default => AiJob::STATUS_CANCELLED,
        };

        DB::table('ai_jobs')
            ->where('id', $approval->job_id)
            ->where('status', AiJob::STATUS_WAITING_APPROVAL)
            ->update([
                'status' => $status,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Ganti isi pesan Telegram dan buang tombolnya.
     *
     * Inilah yang membuat pintu yang kalah terlihat: keputusan dari UI
     * BayTasks tetap menghapus tombol di Telegram, jadi tidak ada tombol mati
     * yang menunggu diklik.
     */
    private function editTelegram(Approval $approval, string $pesan): void
    {
        if ($approval->tg_chat_id === null || $approval->tg_message_id === null) {
            return;
        }

        $kode = $this->kodeKaryawan($approval);

        $ok = $this->tg->editPesan(
            (string) $approval->tg_chat_id,
            (int) $approval->tg_message_id,
            $approval->summary."\n\n".$pesan,
            $kode,
        );

        if (! $ok) {
            Log::warning('[KantorAi] Pesan approval gagal diedit.', ['approval' => $approval->id]);
        }
    }

    private function kodeKaryawan(Approval $approval): ?string
    {
        $job = AiJob::with('employee')->find($approval->job_id);

        return $job?->employee?->code;
    }
}
