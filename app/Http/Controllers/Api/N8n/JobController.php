<?php

namespace App\Http\Controllers\Api\N8n;

use App\Http\Controllers\Controller;
use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Models\Project;
use App\Services\KantorAi\Dispatcher;
use App\Support\WaktuKantorAi;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Buat dan perbarui ai_jobs. Inilah yang membuat BayTasks tetap berguna saat
 * n8n mati: job masuk antrian `queued` di MySQL, dan dipungut saat n8n hidup lagi.
 */
class JobController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_code' => ['required', 'string', 'max:50'],
            'source' => ['required', 'string', 'in:telegram,web,cron,claude_code'],
            'project_code' => ['nullable', 'string', 'max:20'],
            'input' => ['nullable', 'array'],
            // Daftarnya dibaca dari AiJob::SEMUA_STATUS, bukan ditulis ulang:
            // dua daftar yang sama di dua tempat pasti berbeda suatu hari.
            'status' => ['nullable', 'string', Rule::in(AiJob::SEMUA_STATUS)],
            // Id eksekusi n8n -- MURNI jejak balik untuk menelusuri kegagalan.
            // Sejak D-046 kolom ini TIDAK lagi dipakai sebagai kunci anti-dobel.
            'n8n_execution_id' => ['nullable', 'string', 'max:64'],
            // Kunci anti-dobel. Untuk Telegram: `tg-<bot_id>-<update_id>`.
            // Unique di database, jadi webhook kembar yang datang bersamaan
            // pun tidak bisa membuat dua job (D-046).
            'dedupe_key' => ['nullable', 'string', 'max:120'],
        ]);

        $employee = AiEmployee::where('code', $data['employee_code'])->first();

        if (! $employee) {
            return response()->json([
                'success' => false,
                'message' => "Karyawan '{$data['employee_code']}' tidak ditemukan.",
            ], 404);
        }

        if (! $employee->is_active) {
            return response()->json([
                'success' => false,
                'message' => "Karyawan '{$employee->code}' nonaktif.",
            ], 409);
        }

        if ($employee->limitTercapai()) {
            return response()->json([
                'success' => false,
                'message' => "Batas {$employee->daily_job_limit} job per hari untuk '{$employee->code}' sudah tercapai.",
                'jobs_today' => $employee->jobsToday(),
            ], 429);
        }

        $atribut = [
            'employee_id' => $employee->id,
            'project_id' => Project::byCode($data['project_code'] ?? null)?->id,
            'source' => $data['source'],
            'input' => $data['input'] ?? null,
            'status' => $data['status'] ?? AiJob::STATUS_QUEUED,
            'n8n_execution_id' => $data['n8n_execution_id'] ?? null,
        ];

        // Anti-dobel (D-046). Dua lapis, karena `firstOrCreate` TIDAK atomik:
        // lapis pertama menghemat satu insert di kasus normal (retry Telegram
        // yang datang beberapa detik kemudian), lapis kedua -- unique index di
        // MySQL -- yang benar-benar menjamin saat dua webhook kembar datang
        // pada detik yang sama.
        if (! empty($data['dedupe_key'])) {
            try {
                $job = AiJob::firstOrCreate(
                    ['dedupe_key' => $data['dedupe_key']],
                    $atribut
                );
            } catch (UniqueConstraintViolationException $e) {
                // Kalah lomba. Barisnya pasti sudah ada sekarang.
                $job = AiJob::where('dedupe_key', $data['dedupe_key'])->firstOrFail();

                return response()->json([
                    'success' => true,
                    'duplikat' => true,
                    'message' => 'Job dengan dedupe_key itu sudah ada (ditolak unique index).',
                    'job' => $this->bentuk($job),
                ]);
            }

            if (! $job->wasRecentlyCreated) {
                return response()->json([
                    'success' => true,
                    'duplikat' => true,
                    'message' => 'Job dengan dedupe_key itu sudah ada.',
                    'job' => $this->bentuk($job),
                ]);
            }
        } else {
            $job = AiJob::create($atribut);
        }

        return response()->json([
            'success' => true,
            'duplikat' => false,
            'job' => $this->bentuk($job),
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $job = AiJob::find($id);

        if (! $job) {
            return response()->json([
                'success' => false,
                'message' => "Job {$id} tidak ditemukan.",
            ], 404);
        }

        $data = $request->validate([
            'status' => ['nullable', 'string', Rule::in(AiJob::SEMUA_STATUS)],
            'output' => ['nullable', 'array'],
            'model_used' => ['nullable', 'string', 'max:255'],
            'tokens_in' => ['nullable', 'integer', 'min:0'],
            'tokens_out' => ['nullable', 'integer', 'min:0'],
            'n8n_execution_id' => ['nullable', 'string', 'max:64'],
            'error' => ['nullable', 'string'],
            'started_at' => ['nullable', 'string'],
            'finished_at' => ['nullable', 'string'],
        ]);

        $perubahan = collect($data)
            ->except(['started_at', 'finished_at'])
            ->filter(fn ($v) => $v !== null)
            ->all();

        foreach (['started_at', 'finished_at'] as $kolom) {
            if (! empty($data[$kolom])) {
                $perubahan[$kolom] = WaktuKantorAi::untukDatabase(
                    WaktuKantorAi::parse($data[$kolom])
                );
            }
        }

        // Stempel waktu diisi sendiri kalau n8n tidak mengirimnya, supaya
        // antrian job di UI selalu punya durasi yang bisa ditampilkan.
        if (($data['status'] ?? null) === AiJob::STATUS_RUNNING
            && ! isset($perubahan['started_at'])
            && $job->started_at === null) {
            $perubahan['started_at'] = WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang());
        }

        if (in_array($data['status'] ?? null, AiJob::STATUS_SELESAI, true)
            && ! isset($perubahan['finished_at'])) {
            $perubahan['finished_at'] = WaktuKantorAi::untukDatabase(WaktuKantorAi::sekarang());
        }

        if ($perubahan === []) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada field yang bisa diperbarui.',
            ], 422);
        }

        $job->update($perubahan);

        return response()->json([
            'success' => true,
            'job' => $this->bentuk($job->fresh()),
        ]);
    }

    /**
     * Job `queued` yang macet, untuk cron 5 menit. Dipakai saat n8n baru hidup
     * lagi setelah mati: antrian di MySQL tetap utuh dan diproses menyusul.
     */
    public function macet(Request $request)
    {
        $menit = (int) $request->query('menit', 5);
        $batas = min((int) $request->query('limit', 20), 100);

        $jobs = AiJob::macet(max($menit, 0))
            ->with('employee:id,code')
            ->orderBy('created_at')
            ->limit($batas)
            ->get()
            ->map(fn (AiJob $j) => $this->bentuk($j));

        return response()->json([
            'success' => true,
            'jumlah' => $jobs->count(),
            'jobs' => $jobs,
        ]);
    }

    /**
     * Konteks satu job, siap dipakai memanggil `/llm` (FASE 2).
     *
     * Dipanggil workflow `kantor-ai-job` setelah dispatcher menyerahkan satu
     * job. Yang dikembalikan sudah termasuk bagian dinamis prompt lengkap
     * dengan ingatan — n8n tidak menyusun prompt sendiri, karena ingatan
     * hidup di MySQL dan n8n tidak menyimpan state (aturan keras #1).
     */
    public function konteks(Request $request, int $id, Dispatcher $dispatcher)
    {
        // Kunci per job, DI ATAS X-N8N-Key. Alasannya bukan paranoia: webhook
        // n8n terbuka ke publik, dan workflow job memanggil endpoint ini
        // dengan kunci n8n miliknya sendiri. Tanpa pagar ini, siapa pun yang
        // menebak sebuah job_id bisa menyuruh job berjalan lewat webhook, dan
        // tiap job yang jalan memakai uang.
        $kunci = (string) $request->query('kunci', '');

        if (! $dispatcher->kunciJobSah($id, $kunci)) {
            return response()->json(['success' => false, 'message' => 'Kunci job tidak sah.'], 403);
        }

        $job = AiJob::with('employee')->find($id);

        if (! $job) {
            return response()->json(['success' => false, 'message' => 'Job tidak ditemukan.'], 404);
        }

        if (! $job->employee) {
            return response()->json(['success' => false, 'message' => 'Job tanpa karyawan.'], 409);
        }

        if (! $job->employee->is_active) {
            return response()->json([
                'success' => false,
                'message' => "Karyawan '{$job->employee->code}' nonaktif.",
            ], 409);
        }

        return response()->json(['success' => true] + $dispatcher->konteks($job));
    }

    /**
     * Serah terima: satu karyawan membuat job untuk karyawan lain (FASE 2).
     *
     * Lewat `ai_jobs`, bukan lewat pesan antar bot: satu sumber data (aturan
     * keras #1), dan serah terima yang gagal harus tetap terlihat di BayTasks.
     */
    public function serahTerima(Request $request, Dispatcher $dispatcher)
    {
        $data = $request->validate([
            'dari' => ['required', 'string', 'max:50'],
            'untuk' => ['required', 'string', 'max:50'],
            'pesan' => ['required', 'string', 'max:4000'],
            'parent_job_id' => ['nullable', 'integer', 'exists:ai_jobs,id'],
            'scheduled_at' => ['nullable', 'string', 'max:40'],
        ]);

        $dari = AiEmployee::where('code', strtolower($data['dari']))->first();

        if (! $dari) {
            return response()->json([
                'success' => false,
                'message' => "Karyawan pengirim '{$data['dari']}' tidak ditemukan.",
            ], 404);
        }

        $jadwal = ! empty($data['scheduled_at'])
            ? WaktuKantorAi::parse($data['scheduled_at'])
            : null;

        $hasil = $dispatcher->serahTerima(
            $dari,
            $data['untuk'],
            $data['pesan'],
            isset($data['parent_job_id']) ? AiJob::find($data['parent_job_id']) : null,
            $jadwal,
        );

        if (! $hasil['ok']) {
            return response()->json(['success' => false, 'message' => $hasil['alasan']], 422);
        }

        return response()->json([
            'success' => true,
            'job' => $this->bentuk($hasil['job']->load('employee:id,code')),
        ], 201);
    }

    /** Waktu keluar ISO-8601 +07:00, bukan epoch ms seperti endpoint web lama. */
    private function bentuk(AiJob $job): array
    {
        return [
            'id' => $job->id,
            'employee_id' => $job->employee_id,
            'employee_code' => $job->employee?->code,
            'project_id' => $job->project_id,
            'source' => $job->source,
            'status' => $job->status,
            'input' => $job->input,
            'output' => $job->output,
            'model_used' => $job->model_used,
            'tokens_in' => $job->tokens_in,
            'tokens_out' => $job->tokens_out,
            'n8n_execution_id' => $job->n8n_execution_id,
            'dedupe_key' => $job->dedupe_key,
            'error' => $job->error,
            'started_at' => WaktuKantorAi::iso($job->started_at),
            'finished_at' => WaktuKantorAi::iso($job->finished_at),
            'created_at' => WaktuKantorAi::iso($job->created_at),
        ];
    }
}
