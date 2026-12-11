<?php

namespace App\Console\Commands;

use App\Models\AiContent;
use App\Models\AiProduct;
use App\Models\Approval;
use App\Services\KantorAi\Keputusan;
use App\Services\KantorAi\PemeriksaKlaim;
use App\Services\KantorAi\SkemaPublisher;
use App\Services\KantorAi\TelegramKantorAi;
use Illuminate\Console\Command;

/**
 * Kirim ulang satu approval yang pesannya tidak pernah sampai (FASE 4).
 *
 * Ada karena kegagalan yang nyata: approval bisa tercatat `pending` lengkap
 * dengan kedaluwarsa 72 jam sementara pesannya tidak pernah terkirim —
 * waktu itu karena tidak ada token bot yang boleh dipakai. Tanpa perintah
 * ini, satu-satunya jalan adalah menjalankan ulang seluruh job dan membayar
 * modelnya lagi untuk pekerjaan yang sudah selesai.
 *
 * Perintah ini TIDAK memutuskan apa pun. Ia hanya mengantar ulang pesan dan
 * tombolnya; keputusannya tetap milik Bayu.
 */
class KantorAiKirimUlangApproval extends Command
{
    protected $signature = 'kantor-ai:kirim-ulang-approval {id : nomor approval}';

    protected $description = 'Kirim ulang pesan approval yang belum sampai ke Telegram';

    public function handle(TelegramKantorAi $tg): int
    {
        $approval = Approval::with('job.employee')->find((int) $this->argument('id'));

        if (! $approval) {
            $this->error('Approval tidak ada.');

            return self::FAILURE;
        }

        if ($approval->status !== Approval::STATUS_PENDING) {
            $this->error('Approval sudah '.$approval->status.'. Tidak dikirim ulang.');

            return self::FAILURE;
        }

        $kode = $approval->job?->employee?->code;
        $chat = (string) ($approval->tg_chat_id ?: config('kantor_ai.telegram.chat_id', ''));

        if ($tg->token($kode) === '') {
            $this->error('Belum ada token bot yang boleh dipakai untuk "'.($kode ?? '-').'".');
            $this->line('Isi KANTOR_AI_TELEGRAM_TOKEN dengan token bot TEST di .env, lalu ulangi.');

            return self::FAILURE;
        }

        $p = (array) ($approval->payload ?? []);
        $konten = ($p['aksi'] ?? '') === 'terbit'
            ? AiContent::find((int) ($p['konten_id'] ?? 0))
            : null;

        // Gambarnya ikut kalau ada: approval "terbitkan konten" tanpa
        // kontennya hanya pertanyaan yang tidak bisa dijawab.
        if ($konten && $konten->punyaGambar()) {
            $tg->kirimFoto((string) $konten->gambar_path, 'Konten: '.$konten->judul, $chat, $kode);
        }

        $teks = $approval->summary.PHP_EOL.PHP_EOL;

        if ($konten) {
            $teks .= SkemaPublisher::paket(
                (string) $konten->judul,
                (array) ($konten->caption ?? []),
                (array) ($konten->hashtag ?? []),
                $konten->jadwal_at?->format('Y-m-d H:i:s'),
            ).PHP_EOL.PHP_EOL;
        }

        // Klaim diperiksa ULANG di sini, bukan cuma waktu approval dibuat.
        // Approval #131 lahir sebelum D-071 ada, jadi paketnya pernah sampai
        // ke Telegram tanpa satu peringatan pun -- "latihan tiga kali
        // seminggu" dan "warnanya belum turun", dua-duanya tidak ada di data.
        // Pintu yang menjaga hanya pada kiriman pertama bukan pintu.
        if ($konten) {
            // Fakta milik PRODUK konten ini, bukan satu daftar global
            // (D-072). Konten tanpa produk tidak punya satu fakta pun yang
            // sah -- jadi setiap klaim di dalamnya memang klaim tanpa data.
            $produk = $konten->product_id ? AiProduct::find($konten->product_id) : null;
            $fakta = $produk?->faktaBersih() ?? [];
            $baris = [];

            foreach ((array) ($konten->caption ?? []) as $platform => $isi) {
                $temuan = PemeriksaKlaim::tanpaData((string) $isi, $fakta);

                if ($temuan !== []) {
                    $baris[] = '  '.$platform.': '.implode(', ', $temuan);
                }
            }

            // Teks KARTU ikut diperiksa, bukan hanya caption. Klaim di dalam
            // gambar justru yang paling sulit dicabut: caption bisa disunting
            // sebelum diposting, gambar harus dirender ulang.
            if ($konten->html) {
                $temuan = PemeriksaKlaim::tanpaData(
                    PemeriksaKlaim::teksHtml((string) $konten->html),
                    $fakta
                );

                if ($temuan !== []) {
                    $baris[] = '  kartu (teks di gambar): '.implode(', ', $temuan);
                }
            }

            if ($baris !== []) {
                $teks .= 'KLAIM TANPA DATA — tidak ada di fakta produk '
                    .($produk?->nama ?? '(produk belum ditentukan)').':'.PHP_EOL
                    .implode(PHP_EOL, $baris).PHP_EOL
                    .'Periksa dulu sebelum menyetujui, atau sunting caption-nya di BayTasks.'
                    .PHP_EOL.PHP_EOL;
            }
        }

        $teks .= 'Berlaku sampai '.$approval->expires_at.'.';

        $kirim = $tg->kirimPesan($teks, $chat, $kode, Keputusan::tombolKonten($approval->id));

        if (! ($kirim['ok'] ?? false)) {
            $this->error('Telegram menolak: HTTP '.($kirim['http'] ?? 0));

            return self::FAILURE;
        }

        if ($kirim['message_id'] !== null) {
            $approval->update(['tg_message_id' => $kirim['message_id']]);
        }

        $this->info('Terkirim. message_id '.($kirim['message_id'] ?? '-').'.');

        return self::SUCCESS;
    }
}
