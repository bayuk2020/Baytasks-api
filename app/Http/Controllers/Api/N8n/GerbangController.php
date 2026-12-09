<?php

namespace App\Http\Controllers\Api\N8n;

use App\Http\Controllers\Controller;
use App\Services\KantorAi\Gerbang;
use Illuminate\Http\Request;

/**
 * Gerbang Telegram generik (FASE 2) — dua endpoint untuk SEMUA karyawan.
 *
 *   POST /api/n8n/tg/masuk   verifikasi + pilah + dedupe + siapkan prompt
 *   POST /api/n8n/tg/keluar  hasil /llm diubah jadi perbuatan + balasan
 *
 * Keduanya di belakang `n8n.key` (aturan keras #6): yang boleh memanggil
 * hanya n8n. Secret webhook Telegram diperiksa DI DALAM `masuk`, bukan oleh
 * middleware, karena secretnya per karyawan.
 *
 * Kenapa `secret` dikirim n8n sebagai field, bukan diteruskan sebagai header:
 * n8n meneruskan header masuk dengan nama yang sudah dinormalkan dan kadang
 * dipotong tergantung versi node HTTP. Satu field eksplisit lebih mudah
 * dibaca dan tidak bisa berubah arti waktu n8n diperbarui.
 */
class GerbangController extends Controller
{
    public function __construct(private Gerbang $gerbang) {}

    public function masuk(Request $request)
    {
        $data = $request->validate([
            'kode' => ['required', 'string', 'max:50'],
            // Boleh kosong: webhook tanpa secret memang harus ditolak, dan
            // yang menolaknya adalah hash_equals di dalam Gerbang, bukan
            // validator — supaya "kosong" dan "salah" ditangani satu jalur.
            'secret' => ['present', 'nullable', 'string', 'max:300'],
            'update' => ['required', 'array'],
        ]);

        $r = $this->gerbang->masuk(
            $data['kode'],
            (string) ($data['secret'] ?? ''),
            $data['update'],
        );

        return response()->json($r['body'], $r['http']);
    }

    public function keluar(Request $request)
    {
        $data = $request->validate([
            'job_id' => ['required', 'integer', 'exists:ai_jobs,id'],
            'hasil' => ['required', 'array'],
            'model' => ['nullable', 'string', 'max:80'],
        ]);

        $r = $this->gerbang->keluar($data['job_id'], $data['hasil'], $data['model'] ?? null);

        return response()->json($r['body'], $r['http']);
    }
}
