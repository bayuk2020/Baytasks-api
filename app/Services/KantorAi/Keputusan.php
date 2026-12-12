<?php

namespace App\Services\KantorAi;

use App\Models\AiContent;
use App\Models\AiJob;
use App\Models\Approval;
use App\Support\WaktuKantorAi;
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
     * Tombol approval konten. SATU daftar, dipakai Gerbang (approval baru)
     * dan `kantor-ai:kirim-ulang-approval`.
     *
     * Satu tempat karena dua daftar yang terpisah memang sudah pernah
     * berbeda isinya, dan tidak ada yang memberi tahu. Tombol ketiga
     * ("Tolak + alasan") hanya berguna kalau muncul di SEMUA pintu (D-072).
     *
     * @return array<int, array<int, array{text: string, callback_data: string}>>
     */
    public static function tombolKonten(int $approvalId): array
    {
        return [
            [
                ['text' => 'Terbitkan', 'callback_data' => 'a|ya|'.$approvalId],
                ['text' => 'Jangan', 'callback_data' => 'a|tidak|'.$approvalId],
            ],
            [
                ['text' => 'Tolak + alasan', 'callback_data' => 'a|alasan|'.$approvalId],
            ],
        ];
    }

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
            : $this->tolak($approval);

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
    /**
     * Approval yang DITOLAK: kontennya harus ikut turun dari `menunggu`.
     *
     * Terukur pada approval #197: Bayu menekan "Jangan", approval jadi
     * `rejected`, jobnya ditutup — dan `ai_contents` #27 tetap `menunggu`
     * selamanya. Akibatnya dua: papan BayTasks menampilkannya seolah masih
     * menunggu izin yang sudah tidak ada, dan `Katalog::desainUntuk` yang
     * mencari desain `draf` tidak pernah melihatnya lagi, jadi kartunya
     * tidak bisa dipakai ulang tanpa membayar Designer lagi.
     *
     * Dikembalikan ke `draf`, bukan dihapus: HTML dan PNG-nya masih bagus,
     * yang ditolak adalah penerbitannya.
     */
    private function tolak(Approval $approval): string
    {
        $p = (array) ($approval->payload ?? []);

        if (($p['aksi'] ?? '') !== 'terbit') {
            return 'Oke, tidak dikirim.';
        }

        $konten = AiContent::find((int) ($p['konten_id'] ?? 0));

        if (! $konten || $konten->status !== AiContent::STATUS_MENUNGGU) {
            return 'Oke, tidak dikirim.';
        }

        $konten->update([
            'status' => AiContent::STATUS_DRAF,
            'alasan' => 'tidak disetujui lewat '.($approval->diputuskanVia() ?? 'approval'),
        ]);

        return "Oke, tidak diterbitkan.\n\nKonten #".$konten->id
            .' dikembalikan jadi draf, gambar dan caption-nya tetap ada.';
    }

    private function jalankan(Approval $approval): string
    {
        $p = (array) ($approval->payload ?? []);
        $aksi = (string) ($p['aksi'] ?? '');

        if ($aksi === 'terbit') {
            return $this->terbitkan($approval, $p);
        }

        if ($aksi !== 'wa') {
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
     * Konten yang disetujui: kirim paket siap posting (FASE 4).
     *
     * API sosmed belum ada, jadi "terbit" hari ini berarti gambar dan caption
     * sampai ke Telegram Bayu dalam satu paket yang tinggal disalin. Begitu
     * Meta Graph API dipasang (C1), yang berubah hanya isi method ini —
     * pintu approval, bentuk payload, dan jalur Publisher tidak tersentuh.
     *
     * Caption dibaca ULANG dari `ai_contents`, bukan dari payload approval:
     * kalau Bayu menyunting caption di BayTasks sebelum menyetujui, yang
     * terkirim harus suntingannya, bukan salinan yang menua di JSON. Pola
     * yang sama dengan nomor WhatsApp di jalur `wa`.
     *
     * @param  array<string, mixed>  $p
     */
    private function terbitkan(Approval $approval, array $p): string
    {
        $konten = AiContent::find((int) ($p['konten_id'] ?? 0));

        if (! $konten) {
            return 'Disetujui, tapi barisnya sudah tidak ada di BayTasks.';
        }

        $kode = $this->kodeKaryawan($approval);
        $chat = (string) ($approval->tg_chat_id ?: config('kantor_ai.telegram.chat_id', ''));

        // TANPA PNG BUKAN PAKET SIAP POSTING (D-072).
        //
        // Pintu pertama ada di Publisher: approval tanpa gambar tidak lagi
        // dibuat. Pintu ini yang kedua, untuk approval yang lahir SEBELUM
        // aturan itu ada dan untuk berkas yang terhapus di antara izin dan
        // keputusan. Kontennya tidak ditandai `terkirim`: statusnya kembali
        // ke `draf`, jadi caption-nya tetap ada dan bisa dipakai begitu
        // gambarnya jadi.
        if (! $konten->punyaGambar()) {
            $konten->update([
                'status' => AiContent::STATUS_DRAF,
                'alasan' => 'disetujui tapi tidak ada PNG, jadi tidak dikirim sebagai siap posting',
            ]);

            $pesan = 'Disetujui, tapi paketnya TIDAK dikirim sebagai siap posting:'
                ."\ntidak ada PNG di konten #".$konten->id.'.'
                .($konten->gambar_path ? "\nBerkas yang dicatat tidak ada lagi: "
                    .basename((string) $konten->gambar_path) : '')
                ."\n\nCaption-nya tetap tersimpan sebagai draf. Suruh Designer"
                ."\nmembuat kartunya, lalu minta izin terbit lagi.";

            $this->tg->kirimPesan($pesan, $chat, $kode);

            return $pesan;
        }

        $teks = SkemaPublisher::paket(
            (string) $konten->judul,
            (array) ($konten->caption ?? []),
            (array) ($konten->hashtag ?? []),
            $konten->jadwal_at?->format('Y-m-d H:i:s'),
        );

        // Gambar dulu, lalu caption sebagai pesan terpisah. Caption Telegram
        // dibatasi 1024 karakter, sementara caption Instagram saja boleh
        // 2200 -- menempelkannya ke foto akan memotong justru bagian yang
        // mau Bayu salin.
        $foto = $this->tg->kirimFoto(
            (string) $konten->gambar_path,
            'Terbit: '.$konten->judul,
            $chat,
            $kode,
        );

        // Gambarnya gagal terkirim: paketnya tetap tidak "siap posting".
        // Caption tanpa gambar adalah separuh paket, dan separuh paket yang
        // disebut selesai adalah kegagalan yang tidak kelihatan.
        if (! ($foto['ok'] ?? false)) {
            $konten->update([
                'status' => AiContent::STATUS_DRAF,
                'alasan' => 'PNG gagal terkirim ke Telegram (HTTP '.($foto['http'] ?? 0).')',
            ]);

            $pesan = 'Disetujui, tapi gambarnya GAGAL terkirim (HTTP '.($foto['http'] ?? 0).'),'
                ."\njadi paketnya tidak saya sebut siap posting. Caption tetap"
                ."\ntersimpan di konten #".$konten->id.'.';

            $this->tg->kirimPesan($pesan, $chat, $kode);

            return $pesan;
        }

        $this->tg->kirimPesan($teks, $chat, $kode);

        $konten->update([
            'status' => AiContent::STATUS_TERKIRIM,
            'terkirim_at' => WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang()),
        ]);

        return 'Disetujui. Paket siap posting sudah dikirim: gambar '
            .basename((string) $konten->gambar_path).' + caption.'
            .' API sosmed belum dipasang, jadi penerbitannya masih manual.';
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
