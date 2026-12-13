<?php

namespace App\Http\Controllers\Api\KantorAi;

use App\Http\Controllers\Controller;
use App\Models\Idea;
use App\Models\Project;
use App\Models\Task;
use App\Support\WaktuKantorAi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Bank Ide (D-073 BAGIAN 4).
 *
 * Tabel `ideas` sudah ada sejak lama dan hanya bisa diisi -- tidak pernah
 * bisa dilihat. Terukur 13 Des 2026: 2 baris, dan Bayu tidak punya satu pun
 * layar untuk membukanya. Ide yang masuk ke tempat yang tidak pernah dibuka
 * sama saja dengan ide yang dibuang.
 *
 * Status dipetakan ke istilah yang dipakai Bayu, bukan sebaliknya: tabelnya
 * sudah berisi data lama dengan nilai `new/triaged/doing/done/dropped`, dan
 * mengubah isinya berarti ALTER tabel lama (dilarang, D-057).
 *
 *   Baru          = new
 *   Dipertimbangkan = triaged
 *   Jadi tugas    = doing
 *   Arsip         = dropped (dan `done` ikut ditampilkan di sana)
 */
class BankIdeController extends Controller
{
    /** Istilah layar -> nilai yang benar-benar tersimpan. */
    public const STATUS = [
        'baru' => Idea::STATUS_NEW,
        'dipertimbangkan' => Idea::STATUS_TRIAGED,
        'jadi_tugas' => Idea::STATUS_DOING,
        'arsip' => Idea::STATUS_DROPPED,
    ];

    public function index(Request $request): JsonResponse
    {
        $q = Idea::query()->with('project');

        if ($status = (string) $request->query('status', '')) {
            if (! isset(self::STATUS[$status])) {
                return response()->json(['message' => 'status tidak dikenal'], 422);
            }

            $q->where('status', self::STATUS[$status]);

            // `done` tidak punya kotak sendiri di layar; ide yang sudah
            // tuntas tetap harus bisa ditemukan, jadi ikut di Arsip.
            if ($status === 'arsip') {
                $q->orWhere('status', Idea::STATUS_DONE);
            }
        }

        if ($project = (int) $request->query('project_id', 0)) {
            $q->where('project_id', $project);
        }

        if ($cari = trim((string) $request->query('cari', ''))) {
            $q->where(function ($w) use ($cari) {
                $w->where('text', 'like', '%'.$cari.'%')
                    ->orWhere('category', 'like', '%'.$cari.'%')
                    ->orWhere('next_action', 'like', '%'.$cari.'%');
            });
        }

        $ide = $q->orderByDesc('created_at')->limit(300)->get()
            ->map(fn (Idea $i) => $this->bentuk($i))
            ->values();

        return response()->json([
            'ide' => $ide,
            'jumlah' => [
                'baru' => Idea::where('status', Idea::STATUS_NEW)->count(),
                'dipertimbangkan' => Idea::where('status', Idea::STATUS_TRIAGED)->count(),
                'jadi_tugas' => Idea::where('status', Idea::STATUS_DOING)->count(),
                'arsip' => Idea::whereIn('status', [Idea::STATUS_DROPPED, Idea::STATUS_DONE])->count(),
            ],
            'project' => Project::orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $idea = Idea::findOrFail($id);

        $data = $request->validate([
            'text' => 'sometimes|string|min:3',
            'category' => 'sometimes|nullable|string|max:120',
            'next_action' => 'sometimes|nullable|string|max:255',
            'project_id' => 'sometimes|nullable|integer|exists:projects,id',
            'status' => 'sometimes|string|in:'.implode(',', array_keys(self::STATUS)),
        ]);

        if (isset($data['status'])) {
            $data['status'] = self::STATUS[$data['status']];
        }

        $idea->update($data);

        return response()->json(['ide' => $this->bentuk($idea->fresh('project'))]);
    }

    /**
     * Jadikan tugas.
     *
     * Idenya TIDAK dihapus dan tidak dipindah -- statusnya jadi `doing` dan
     * teksnya tetap utuh. Tugas yang lahir dari sebuah ide biasanya bukan
     * akhir dari idenya: masih ada turunan lain yang mungkin dikerjakan
     * nanti, dan jejak asalnya hilang kalau barisnya dipindahkan.
     */
    public function jadikanTugas(Request $request, int $id): JsonResponse
    {
        $idea = Idea::findOrFail($id);

        $data = $request->validate([
            'board_id' => 'required|integer|exists:boards,id',
            'title' => 'sometimes|nullable|string|max:255',
            'due_at' => 'sometimes|nullable|date',
        ]);

        if ($idea->status === Idea::STATUS_DOING) {
            return response()->json([
                'message' => 'Ide ini sudah pernah dijadikan tugas.',
            ], 409);
        }

        $task = DB::transaction(function () use ($idea, $data) {
            $task = Task::create([
                'board_id' => $data['board_id'],
                'user_id' => 1,
                'title' => $data['title'] ?: mb_substr($idea->text, 0, 120),
                'description' => "Dari Bank Ide #{$idea->id}:\n".$idea->text
                    .($idea->next_action ? "\n\nLangkah pertama: ".$idea->next_action : ''),
                'column_key' => 'todo',
                'priority' => 'med',
                'due_at' => $data['due_at'] ?? null,
                'position' => 0,
                'reminded' => false,
            ]);

            $idea->update(['status' => Idea::STATUS_DOING]);

            return $task;
        });

        return response()->json([
            'ide' => $this->bentuk($idea->fresh('project')),
            'task' => ['id' => $task->id, 'title' => $task->title, 'board_id' => $task->board_id],
        ], 201);
    }

    private function bentuk(Idea $i): array
    {
        $layar = array_flip(self::STATUS)[$i->status] ?? 'arsip';

        return [
            'id' => $i->id,
            'text' => $i->text,
            'category' => $i->category,
            'next_action' => $i->next_action,
            'status' => $layar,
            'project' => $i->project ? ['id' => $i->project->id, 'name' => $i->project->name] : null,
            'created_at' => $i->created_at ? WaktuKantorAi::iso($i->created_at) : null,
        ];
    }
}
