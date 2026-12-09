<?php

namespace App\Http\Controllers\Api\N8n;

use App\Http\Controllers\Controller;
use App\Services\KantorAi\Penangkap;
use Illuminate\Http\Request;

/**
 * Tempat keluaran Sekretaris mendarat: tugas, reminder, ide, dan pesan
 * /pribadi.
 *
 * Sejak FASE 2 controller ini hanya validasi + delegasi. Logikanya pindah ke
 * `Services\KantorAi\Penangkap`, karena gerbang Telegram generik menyimpan
 * hasilnya sendiri tanpa perjalanan HTTP bolak-balik lewat n8n — dan dua
 * salinan aturan `due_at`/`recurrence`/`project_code` pasti berbeda suatu
 * hari.
 *
 * Endpoint-endpoint ini TIDAK dihapus: eval memakainya, dan begitu juga
 * pemanggil lain yang tidak lewat gerbang. Semua memakai tabel yang sudah ada
 * supaya BayTasks tetap satu-satunya sumber data (D-002). Waktu masuk dan
 * keluar ISO-8601 +07:00.
 */
class CaptureController extends Controller
{
    public function __construct(private Penangkap $penangkap) {}

    public function task(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'due_at' => ['nullable', 'string', 'max:40'],
            'recurrence' => ['nullable', 'string', 'max:20'],
            'project_code' => ['nullable', 'string', 'max:20'],
            'priority' => ['nullable', 'string', 'in:low,med,high,urgent'],
            'reminder' => ['nullable', 'string', 'in:0m,10m,1h,1d'],
            'board_id' => ['nullable', 'integer'],
        ]);

        return response()->json($this->penangkap->task($data), 201);
    }

    public function reminder(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            // Wajib di sini: reminder tanpa waktu tidak akan pernah terkirim.
            'due_at' => ['required', 'string', 'max:40'],
            'recurrence' => ['nullable', 'string', 'max:20'],
            'project_code' => ['nullable', 'string', 'max:20'],
            'priority' => ['nullable', 'string', 'in:low,med,high,urgent'],
            'reminder' => ['nullable', 'string', 'in:0m,10m,1h,1d'],
            'board_id' => ['nullable', 'integer'],
        ]);

        return response()->json($this->penangkap->reminder($data), 201);
    }

    public function idea(Request $request)
    {
        $data = $request->validate([
            'text' => ['required', 'string'],
            'category' => ['nullable', 'string', 'max:255'],
            'project_code' => ['nullable', 'string', 'max:20'],
            'next_action' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json($this->penangkap->idea($data), 201);
    }

    public function private(Request $request)
    {
        $data = $request->validate([
            'text' => ['required', 'string'],
            'occurred_at' => ['nullable', 'string', 'max:40'],
        ]);

        return response()->json($this->penangkap->private($data), 201);
    }
}
