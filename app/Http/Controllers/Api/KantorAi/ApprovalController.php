<?php

namespace App\Http\Controllers\Api\KantorAi;

use App\Http\Controllers\Controller;
use App\Models\AiJob;
use App\Models\Approval;
use App\Services\KantorAi\Keputusan;
use App\Support\WaktuKantorAi;
use Illuminate\Http\Request;

/**
 * Pintu KEDUA untuk approval: UI BayTasks (FASE 2).
 *
 * Pintu pertama adalah tombol Telegram, di `Gerbang`. Keduanya memanggil
 * `Keputusan::putuskan`, yang bertumpu pada satu UPDATE bersyarat — jadi yang
 * pertama tiba menang dan yang kalah mendapat "sudah diputuskan via
 * <channel>" (aturan keras #4).
 *
 * Tanpa auth, mengikuti pola route lain di aplikasi ini (`finance/*` juga
 * begitu): ini aplikasi satu pengguna di localhost, dan menambahkan auth ke
 * sebagian route saja akan mematikan frontend yang sudah jalan (D-025).
 * Dicatat di docs/BACKLOG.md, tidak ditambal di FASE 2.
 */
class ApprovalController extends Controller
{
    public function __construct(private Keputusan $keputusan) {}

    /**
     * Inbox approval. `pending` saja secara default: itu yang perlu
     * tindakan, dan daftar yang dicampur riwayat membuat inbox tidak bisa
     * dipakai sebagai daftar kerja.
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $status = $data['status'] ?? Approval::STATUS_PENDING;

        $rows = Approval::query()
            ->with(['job.employee'])
            ->when($status !== 'semua', fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')
            ->limit($data['limit'] ?? 50)
            ->get();

        return response()->json([
            'success' => true,
            'approvals' => $rows->map(fn (Approval $a) => $this->bentuk($a))->all(),
        ]);
    }

    public function show(int $id)
    {
        $approval = Approval::with(['job.employee'])->find($id);

        if (! $approval) {
            return response()->json(['success' => false, 'message' => 'Approval tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'approval' => $this->bentuk($approval)]);
    }

    /**
     * Keputusan dari UI. Satu endpoint untuk setuju dan tolak: dua endpoint
     * berarti dua jalur yang bisa berbeda, dan yang harus tetap sama persis
     * adalah bagian atomiknya.
     */
    public function putuskan(Request $request, int $id)
    {
        $data = $request->validate([
            'keputusan' => ['required', 'string', 'in:setuju,tolak'],
        ]);

        $approval = Approval::find($id);

        if (! $approval) {
            return response()->json(['success' => false, 'message' => 'Approval tidak ditemukan.'], 404);
        }

        $hasil = $this->keputusan->putuskan(
            $approval,
            $data['keputusan'] === 'setuju' ? Approval::STATUS_APPROVED : Approval::STATUS_REJECTED,
            'baytasks',
        );

        return response()->json([
            // success = permintaannya terlayani. `menang` = pintu INI yang
            // memutuskan. Dua hal berbeda: klik yang kalah tetap dilayani
            // dengan benar, dan UI harus bisa membedakannya untuk memilih
            // kalimat yang ditampilkan.
            'success' => true,
            'menang' => $hasil['menang'],
            'status' => $hasil['status'],
            'pesan' => $hasil['pesan'],
            'approval' => $this->bentuk($approval->fresh(['job.employee'])),
        ], $hasil['menang'] ? 200 : 409);
    }

    private function bentuk(Approval $a): array
    {
        $job = $a->job;

        return [
            'id' => $a->id,
            'job_id' => $a->job_id,
            'summary' => $a->summary,
            // `payload` dikembalikan apa adanya KECUALI nomor: nomor tidak
            // pernah disimpan di payload, jadi tidak ada yang perlu disensor
            // di sini — tapi itu benar hanya selama aksi `wa` tetap mencari
            // nomornya belakangan (lihat Keputusan::jalankan).
            'payload' => $a->payload,
            'status' => $a->status,
            'decided_via' => $a->decided_via,
            'decided_at' => WaktuKantorAi::iso($a->decided_at),
            'expires_at' => WaktuKantorAi::iso($a->expires_at),
            'sisa_jam' => $a->expires_at && $a->status === Approval::STATUS_PENDING
                ? max(0, (int) round(now()->diffInMinutes($a->expires_at, false) / 60))
                : null,
            'created_at' => WaktuKantorAi::iso($a->created_at),
            'karyawan' => $job?->employee ? [
                'code' => $job->employee->code,
                'name' => $job->employee->name,
            ] : null,
            'job_status' => $job?->status,
            'job_terbuka' => $job ? in_array($job->status, AiJob::STATUS_TERBUKA, true) : null,
        ];
    }
}
