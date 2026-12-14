<?php

namespace App\Http\Controllers\Api\KantorAi;

use App\Http\Controllers\Controller;
use App\Models\Idea;
use App\Models\IdeaLampiran;
use App\Models\Project;
use App\Models\Task;
use App\Support\WaktuKantorAi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bank Ide (D-073 BAGIAN 4, dilengkapi D-075).
 *
 * Tabel `ideas` sudah ada sejak lama dan hanya bisa diisi -- tidak pernah bisa
 * dilihat. Ide yang masuk ke tempat yang tidak pernah dibuka sama saja dengan
 * ide yang dibuang.
 *
 * Status dipetakan ke istilah yang dipakai Bayu, bukan sebaliknya: tabelnya
 * sudah berisi data lama dengan nilai `new/triaged/doing/done/dropped`, dan
 * mengubah isinya berarti ALTER tabel lama (dilarang, D-057).
 *
 *   Baru            = new
 *   Dipertimbangkan = triaged
 *   Jadi tugas      = doing
 *   Arsip           = dropped (dan `done` ikut ditampilkan di sana)
 *
 * Gambar dan tautan TIDAK menambah kolom di `ideas`; keduanya tinggal di
 * tabel baru `ai_idea_lampiran`.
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

    private const MAKS_GAMBAR_KB = 4096;

    public function index(Request $request): JsonResponse
    {
        $q = Idea::query()->with(['project', 'lampiran']);

        if ($status = (string) $request->query('status', '')) {
            if (! isset(self::STATUS[$status])) {
                return response()->json(['message' => 'status tidak dikenal'], 422);
            }

            // Dibungkus closure, dan itu bukan gaya: tanpa kurung, `orWhere`
            // di bawah akan lepas dari filter project dan pencarian, jadi
            // "Arsip + project P1" malah mengembalikan SEMUA ide `done`.
            $q->where(function ($w) use ($status) {
                $w->where('status', self::STATUS[$status]);

                // `done` tidak punya kotak sendiri di layar; ide yang sudah
                // tuntas tetap harus bisa ditemukan, jadi ikut di Arsip.
                if ($status === 'arsip') {
                    $w->orWhere('status', Idea::STATUS_DONE);
                }
            });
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
            // Kolom yang diminta HARUS yang benar-benar ada: `projects` punya
            // id, user_id, name, emoji -- tidak ada `code`. Versi pertama
            // halaman ini meminta `code` dan setiap pembukaan halaman berakhir
            // 500 (terukur 14 Des 2026).
            'project' => Project::orderBy('name')->get(['id', 'name', 'emoji']),
        ]);
    }

    /** Tulis ide langsung dari layar, tanpa lewat Telegram atau n8n. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'text' => 'required|string|min:3',
            'category' => 'nullable|string|max:120',
            'next_action' => 'nullable|string|max:255',
            'project_id' => 'nullable|integer|exists:projects,id',
            'status' => 'nullable|string|in:'.implode(',', array_keys(self::STATUS)),
        ]);

        $idea = Idea::create([
            'text' => $data['text'],
            'category' => $data['category'] ?? null,
            'next_action' => $data['next_action'] ?? null,
            'project_id' => $data['project_id'] ?? null,
            'status' => self::STATUS[$data['status'] ?? 'baru'],
        ]);

        return response()->json(['ide' => $this->bentuk($idea->fresh(['project', 'lampiran']))], 201);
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

        return response()->json(['ide' => $this->bentuk($idea->fresh(['project', 'lampiran']))]);
    }

    /**
     * Hapus ide beserta lampirannya.
     *
     * Berkas gambarnya ikut dibuang. Baris lampiran yang hilang sementara
     * berkasnya tetap tinggal hanya menumpuk sampah yang tidak pernah bisa
     * ditemukan lagi dari layar mana pun.
     */
    public function destroy(int $id): JsonResponse
    {
        $idea = Idea::with('lampiran')->findOrFail($id);

        DB::transaction(function () use ($idea) {
            foreach ($idea->lampiran as $l) {
                $l->hapusBerkas();
                $l->delete();
            }

            $idea->delete();
        });

        return response()->json(['ok' => true]);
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
                'title' => ($data['title'] ?? '') ?: mb_substr($idea->text, 0, 120),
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
            'ide' => $this->bentuk($idea->fresh(['project', 'lampiran'])),
            'task' => ['id' => $task->id, 'title' => $task->title, 'board_id' => $task->board_id],
        ], 201);
    }

    /**
     * Tambah lampiran: satu berkas gambar, atau satu tautan.
     *
     * Berkasnya disimpan dengan nama acak, bukan nama aslinya: nama berkas
     * dari luar bisa memuat karakter yang menipu dan bisa menimpa berkas lain
     * yang kebetulan bernama sama.
     */
    public function tambahLampiran(Request $request, int $id): JsonResponse
    {
        $idea = Idea::findOrFail($id);

        $data = $request->validate([
            'jenis' => 'required|in:gambar,tautan',
            'gambar' => 'required_if:jenis,gambar|file|mimes:jpg,jpeg,png,webp,gif|max:'.self::MAKS_GAMBAR_KB,
            'url' => 'required_if:jenis,tautan|nullable|url|max:2048',
            'judul' => 'nullable|string|max:255',
        ]);

        if ($data['jenis'] === 'gambar') {
            $berkas = $request->file('gambar');
            $nama = 'bank-ide/'.Str::uuid()->toString().'.'.strtolower($berkas->getClientOriginalExtension());
            $berkas->storeAs('', $nama, 'public');
            $isi = $nama;
        } else {
            $isi = $data['url'];
        }

        $lampiran = IdeaLampiran::create([
            'idea_id' => $idea->id,
            'jenis' => $data['jenis'],
            'isi' => $isi,
            'judul' => $data['judul'] ?? null,
            'urutan' => (int) IdeaLampiran::where('idea_id', $idea->id)->max('urutan') + 1,
        ]);

        return response()->json([
            'lampiran' => $this->bentukLampiran($lampiran),
            'ide' => $this->bentuk($idea->fresh(['project', 'lampiran'])),
        ], 201);
    }

    public function hapusLampiran(int $id, int $lampiranId): JsonResponse
    {
        $lampiran = IdeaLampiran::where('idea_id', $id)->findOrFail($lampiranId);

        $lampiran->hapusBerkas();
        $lampiran->delete();

        return response()->json(['ok' => true]);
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
            'project' => $i->project
                ? ['id' => $i->project->id, 'name' => $i->project->name, 'emoji' => $i->project->emoji]
                : null,
            'lampiran' => $i->lampiran
                ->sortBy('urutan')
                ->map(fn (IdeaLampiran $l) => $this->bentukLampiran($l))
                ->values()
                ->all(),
            'created_at' => $i->created_at ? WaktuKantorAi::iso($i->created_at) : null,
        ];
    }

    private function bentukLampiran(IdeaLampiran $l): array
    {
        return [
            'id' => $l->id,
            'jenis' => $l->jenis,
            'url' => $l->alamat(),
            'judul' => $l->judul,
        ];
    }
}
