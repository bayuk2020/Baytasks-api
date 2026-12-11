<?php

namespace App\Services\KantorAi;

use App\Models\AiEmployee;
use App\Models\AiJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * "Produk mana?" — pertanyaan balik sebelum satu sen dibelanjakan (D-072).
 *
 * Kenapa ini pintu sendiri dan bukan satu baris di prompt: kalau pertanyaannya
 * diserahkan ke model, modelnya sudah dipanggil — artinya token sudah dibayar
 * untuk sebuah pertanyaan, dan lebih buruk, model yang diminta bertanya
 * kadang menjawab saja. Yang terukur di sesi ini: Publisher tidak bertanya
 * "produk mana", ia memutuskan sendiri bahwa produknya adalah KARTU (konten
 * #9, #11). Jadi pertanyaannya ditanyakan KODE, sebelum LLM dipanggil.
 *
 * Statusnya `waiting_input`, bukan `waiting_approval` (D-063): ini pertanyaan,
 * bukan permintaan izin, dan inbox approval tidak boleh terisi pertanyaan.
 * Penyapu 24 jam `KedaluwarsaTanyaBalik` yang sudah ada yang menutupnya.
 */
final class TanyaProduk
{
    /** Tombol paling banyak, supaya pesannya tetap bisa dibaca di ponsel. */
    public const MAKS_TOMBOL = 8;

    public function __construct(private TelegramKantorAi $tg) {}

    /** Karyawan yang pekerjaannya tidak berarti apa-apa tanpa produk. */
    public static function perluProduk(AiEmployee $karyawan): bool
    {
        return Alat::punya($karyawan, Alat::BUAT_DESAIN)
            || Alat::punya($karyawan, Alat::SIAPKAN_KONTEN);
    }

    /**
     * Kirim pertanyaannya dan tandai job `waiting_input`.
     *
     * @param  Collection<int, \App\Models\AiProduct>  $pilihan
     */
    public function kirim(AiEmployee $karyawan, AiJob $job, string $chatId, Collection $pilihan): bool
    {
        $pesan = (string) (($job->input['pesan'] ?? '') ?: '');

        $teks = 'Produk mana yang dipromosikan?';

        if ($pesan !== '') {
            $teks .= "\nPekerjaan: ".mb_substr($pesan, 0, 200);
        }

        $teks .= $pilihan->isEmpty()
            ? "\n\nKatalog masih KOSONG, jadi tidak ada yang bisa dipilih."
                ."\nIsi dulu di halaman Katalog BayTasks, atau:"
                ."\n  php artisan db:seed --class=KantorAiKatalogSeeder"
            : "\n\nSaya tidak menebak produknya. Pilih satu, dan pekerjaannya"
                ."\nlangsung dilanjutkan dengan fakta produk itu.";

        $tombol = [];

        foreach ($pilihan->take(self::MAKS_TOMBOL) as $p) {
            $tombol[] = [[
                'text' => mb_substr((string) $p->nama, 0, 40),
                'callback_data' => 'p|'.$job->id.'|'.$p->id,
            ]];
        }

        $tombol[] = [['text' => 'Batalkan', 'callback_data' => 'p|'.$job->id.'|0']];

        $kirim = $this->tg->kirimPesan($teks, $chatId, $karyawan->code, $tombol);

        $output = (array) ($job->output ?? []);
        $output['tanya_produk'] = [
            'pilihan' => $pilihan->pluck('nama')->all(),
            'tg_message_id' => $kirim['message_id'] ?? null,
        ];

        $job->update([
            'status' => AiJob::STATUS_WAITING_INPUT,
            'output' => $output,
        ]);

        Log::info('[KantorAi] Job ditahan: produk belum ditentukan.', [
            'job' => $job->id,
            'karyawan' => $karyawan->code,
            'pilihan' => $pilihan->count(),
        ]);

        return ($kirim['message_id'] ?? null) !== null;
    }
}
