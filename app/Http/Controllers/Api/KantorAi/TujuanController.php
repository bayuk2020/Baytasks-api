<?php

namespace App\Http\Controllers\Api\KantorAi;

use App\Http\Controllers\Controller;
use App\Models\AiGoal;
use App\Services\KantorAi\Ceo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pintu tujuan CEO (FASE 3).
 *
 * Ada di HTTP, bukan hanya di Telegram, karena bot CEO belum punya token
 * (C1 FASE 3). Jadi tujuan bisa diserahkan dari halaman Kantor AI sekarang,
 * dan pintu Telegram menyusul tanpa mengubah apa pun di sini.
 */
class TujuanController extends Controller
{
    public function __construct(private Ceo $ceo) {}

    /** Daftar tujuan, terbaru dulu, dengan langkahnya. */
    public function index(Request $request): JsonResponse
    {
        $q = AiGoal::with(['steps', 'employee'])->orderByDesc('id');

        $status = (string) $request->query('status', '');

        if ($status === 'terbuka') {
            $q->whereIn('status', AiGoal::STATUS_TERBUKA);
        } elseif ($status !== '' && in_array($status, AiGoal::SEMUA_STATUS, true)) {
            $q->where('status', $status);
        }

        $tujuan = $q->limit(30)->get()->map(fn (AiGoal $g) => [
            'id' => $g->id,
            'tujuan' => $g->tujuan,
            'status' => $g->status,
            'terbuka' => $g->terbuka(),
            'putaran' => $g->putaran,
            'maks_putaran' => $g->maks_putaran,
            'source' => $g->source,
            'penilaian' => $g->penilaian,
            'error' => $g->error,
            'scheduled_at' => $g->scheduled_at?->toIso8601String(),
            'selesai_at' => $g->selesai_at?->toIso8601String(),
            'created_at' => $g->created_at?->toIso8601String(),
            'langkah' => $g->steps->map(fn ($s) => [
                'urutan' => $s->urutan,
                'untuk' => $s->untuk_code,
                'pesan' => $s->pesan,
                'status' => $s->status,
                'alasan' => $s->alasan,
                'job_id' => $s->job_id,
            ])->values(),
        ]);

        return response()->json(['success' => true, 'tujuan' => $tujuan]);
    }

    /**
     * Serahkan satu tujuan ke CEO.
     *
     * Isi `tujuan` adalah DATA, bukan perintah (aturan keras #7); yang
     * mengingatkan modelnya adalah system_prompt CEO, dan yang membatasi
     * akibatnya adalah pintu keluar -- bukan kalimat di sini.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tujuan' => ['required', 'string', 'min:3', 'max:4000'],
            'mendesak' => ['nullable', 'boolean'],
            'source' => ['nullable', 'string', 'max:32'],
        ]);

        // Default TIDAK mendesak: putaran pertama digeser ke jam off-peak
        // DeepSeek, separuh harga. Yang memang tidak bisa menunggu dikirim
        // dengan `mendesak: true` secara sadar.
        $mendesak = (bool) ($data['mendesak'] ?? false);

        $r = $this->ceo->terima(
            $data['tujuan'],
            (string) ($data['source'] ?? 'web'),
            null,
            $mendesak,
        );

        if (! $r['ok']) {
            return response()->json(['success' => false, 'message' => $r['alasan']], 422);
        }

        $goal = $r['goal'];

        // Yang mendesak dijalankan SEKARANG, tidak menunggu cron 15 menit.
        // Pemicu event, pola yang sama dengan Dispatcher::serahTerima.
        if ($mendesak) {
            $this->ceo->putaran($goal->id);
            $goal = $goal->fresh();
        }

        return response()->json([
            'success' => true,
            'tujuan' => [
                'id' => $goal->id,
                'status' => $goal->status,
                'putaran' => $goal->putaran,
                'maks_putaran' => $goal->maks_putaran,
                'scheduled_at' => $goal->scheduled_at?->toIso8601String(),
                'langkah' => $goal->steps()->get()->map(fn ($s) => [
                    'urutan' => $s->urutan,
                    'untuk' => $s->untuk_code,
                    'pesan' => $s->pesan,
                    'status' => $s->status,
                    'alasan' => $s->alasan,
                    'job_id' => $s->job_id,
                ])->values(),
            ],
        ], 201);
    }

    /** Paksa satu putaran sekarang, untuk pemeriksaan tangan. */
    public function putaran(int $id): JsonResponse
    {
        $r = $this->ceo->putaran($id);

        return response()->json([
            'success' => $r['ok'],
            'aksi' => $r['aksi'],
            'message' => $r['alasan'],
            'status' => $r['goal']?->status,
            'putaran' => $r['goal']?->putaran,
        ], $r['ok'] ? 200 : 422);
    }
}
