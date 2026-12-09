<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga route /api/n8n/*. Satu header bersama, dicek ke config('services.n8n.key').
 *
 * Kenapa bukan `auth:sanctum` dengan ability `n8n`: menambah middleware auth ke
 * route lama berisiko mematikan frontend dan bot yang sudah jalan, sedangkan
 * header di route BARU tidak punya efek samping ke mana pun. Keputusan dan
 * alasan lengkapnya di D-025. Ini pengamanan sementara untuk tahap uji coba,
 * bukan bentuk akhirnya.
 *
 * Catatan penting: endpoint /api/n8n/* dipanggil n8n di mesin yang SAMA lewat
 * 127.0.0.1, jadi header ini tidak pernah lewat internet. Yang dijaga di sini
 * adalah akses dari luar lewat api.kabyra.my.id, karena seluruh route API lain
 * di aplikasi ini memang terbuka tanpa autentikasi.
 */
class VerifyN8nKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.n8n.key', '');

        // GAGAL TERTUTUP. Kalau N8N_KEY belum diisi di .env, menolak semuanya
        // jauh lebih baik daripada membandingkan dua string kosong dan
        // membuka endpoint tulis ke siapa pun yang menemukannya.
        if ($expected === '') {
            Log::error('[VerifyN8nKey] N8N_KEY belum diisi di .env, semua permintaan /api/n8n/* ditolak.');

            return response()->json([
                'success' => false,
                'message' => 'Endpoint n8n belum dikonfigurasi di server.',
            ], 503);
        }

        $given = (string) $request->header('X-N8N-Key', '');

        // hash_equals, bukan !==: perbandingan waktu-tetap, supaya lama
        // kegagalan tidak membocorkan berapa banyak karakter awal yang benar.
        if ($given === '' || ! hash_equals($expected, $given)) {
            Log::warning('[VerifyN8nKey] X-N8N-Key salah atau tidak ada.', [
                'ip' => $request->ip(),
                'path' => $request->path(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'X-N8N-Key tidak sah.',
            ], 401);
        }

        return $next($request);
    }
}
