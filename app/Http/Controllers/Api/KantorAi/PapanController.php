<?php

namespace App\Http\Controllers\Api\KantorAi;

use App\Http\Controllers\Controller;
use App\Models\AiEmployee;
use App\Models\AiJob;
use App\Services\KantorAi\Alat;
use App\Support\WaktuKantorAi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Angka untuk halaman "Kantor AI" di BayTasks: kartu karyawan, antrian job,
 * dan biaya hari ini.
 *
 * Satu halaman pantau, bukan satu halaman per karyawan: jumlah karyawan akan
 * bertambah sampai FASE 5, dan Bayu butuh melihat semuanya sekaligus untuk
 * tahu siapa yang macet.
 *
 * "Hari ini" selalu Asia/Jakarta, bukan UTC — kalau tidak, biaya sebelum jam
 * 07.00 WIB akan terlihat masuk ke hari sebelumnya di layar Bayu.
 */
class PapanController extends Controller
{
    /** Berapa job terakhir yang dikirim ke antrian layar. */
    private const BATAS_JOB = 40;

    /**
     * Kartu karyawan: siapa, alatnya apa, berapa job hari ini, berapa
     * biayanya, dan kapan terakhir bekerja.
     */
    public function karyawan()
    {
        // Definisi "hari ini" yang SAMA dengan AiEmployee::jobsToday() dan
        // dengan pengaman daily_job_limit. Kalau halaman ini memakai batas
        // hari sendiri, angka di kartu akan berbeda dari angka yang memblokir
        // job, dan Bayu tidak akan tahu mana yang benar.
        $tanggal = now('Asia/Jakarta')->toDateString();

        // Satu query agregat untuk semua karyawan, bukan satu per kartu:
        // jumlah karyawan terus bertambah dan halaman ini dibuka berulang.
        $hariIni = AiJob::query()
            ->selectRaw('employee_id,
                COUNT(*) AS jumlah,
                COALESCE(SUM(cost_usd), 0) AS biaya,
                COALESCE(SUM(tokens_cache_hit), 0) AS cache_hit,
                COALESCE(SUM(tokens_in), 0) AS tokens_in,
                SUM(status = ?) AS gagal')
            ->addBinding(AiJob::STATUS_FAILED, 'select')
            ->whereDate('created_at', $tanggal)
            ->groupBy('employee_id')
            ->get()
            ->keyBy('employee_id');

        $terakhir = AiJob::query()
            ->selectRaw('employee_id, MAX(created_at) AS kapan')
            ->groupBy('employee_id')
            ->pluck('kapan', 'employee_id');

        $karyawan = AiEmployee::orderByDesc('is_active')->orderBy('id')->get()
            ->map(function (AiEmployee $k) use ($hariIni, $terakhir) {
                $h = $hariIni->get($k->id);
                $jumlah = (int) ($h->jumlah ?? 0);
                $masuk = (int) ($h->tokens_in ?? 0);
                $hit = (int) ($h->cache_hit ?? 0);

                return [
                    'code' => $k->code,
                    'name' => $k->name,
                    'role' => $k->role,
                    'is_active' => (bool) $k->is_active,
                    'model' => $k->model_primary,
                    // Rantai lengkap kalau ada; model_primary hanya bisa
                    // menampung satu, sementara rantainya nyatanya empat.
                    'rantai' => (array) (($k->model_settings ?? [])['rantai'] ?? array_values(array_filter([
                        $k->model_primary, $k->model_fallback,
                    ]))),
                    'thinking' => (bool) (($k->model_settings ?? [])['thinking'] ?? false),
                    'alat' => array_map(fn (string $a) => [
                        'kode' => $a,
                        'label' => Alat::KETERANGAN[$a] ?? $a,
                    ], Alat::milik($k)),
                    'job_hari_ini' => $jumlah,
                    'job_gagal_hari_ini' => (int) ($h->gagal ?? 0),
                    'limit_harian' => (int) $k->daily_job_limit,
                    'limit_tercapai' => $jumlah >= (int) $k->daily_job_limit,
                    'biaya_hari_ini' => round((float) ($h->biaya ?? 0), 6),
                    // Persen token masukan yang kena cache. Ini angka yang
                    // menentukan biaya, jadi ia di kartu, bukan di laporan.
                    'cache_persen' => $masuk > 0 ? (int) round($hit / $masuk * 100) : null,
                    'terakhir_bekerja' => ($terakhir[$k->id] ?? null)
                        ? WaktuKantorAi::iso($terakhir[$k->id])
                        : null,
                ];
            });

        return response()->json([
            'success' => true,
            'karyawan' => $karyawan,
            'ringkasan' => $this->ringkasanHariIni($tanggal),
        ]);
    }

    /**
     * Antrian job, terbaru dulu, dengan saringan `?status=terbuka`.
     *
     * Saringannya bukan hiasan: job yang macet justru job LAMA, jadi 40 baris
     * terbaru bisa semuanya `done` sementara ringkasan berkata "job terbuka
     * 3". Tanpa saringan, angka itu tidak bisa ditelusuri ke barisnya.
     */
    public function jobs(Request $request)
    {
        $status = (string) $request->query('status', '');

        $q = AiJob::with('employee:id,code,name')->orderByDesc('id');

        if ($status === 'terbuka') {
            $q->whereIn('status', AiJob::STATUS_TERBUKA);
        } elseif ($status !== '') {
            $q->where('status', $status);
        }

        $jobs = $q->limit(self::BATAS_JOB)->get()->map(function (AiJob $j) {
            $input = (array) ($j->input ?? []);
            $terbuka = in_array($j->status, AiJob::STATUS_TERBUKA, true);

            return [
                'id' => $j->id,
                'parent_job_id' => $j->parent_job_id,
                'karyawan' => $j->employee ? [
                    'code' => $j->employee->code,
                    'name' => $j->employee->name,
                ] : null,
                'status' => $j->status,
                'terbuka' => $terbuka,
                'source' => $j->source,
                // Tiga kunci, karena tiga generasi: `pesan` (FASE 2),
                // `teks` (gateway FASE 1), `isi_pengguna` (eval). Tanpa
                // cadangan ini baris lama tampil "—" dan antrian terlihat
                // seperti job tanpa pesan, padahal pesannya ada.
                //
                // Pesan `/pribadi` disimpan sebagai '(pribadi)' sejak pintu
                // masuk, jadi tidak ada yang perlu disaring lagi di sini.
                'pesan' => mb_substr((string) (
                    $input['pesan'] ?? $input['teks'] ?? $input['isi_pengguna'] ?? ''
                ), 0, 160),
                'ringkas' => $this->ringkasOutput($j),
                'model' => $j->model_used,
                'provider' => $j->provider_used,
                'biaya' => $j->cost_usd === null ? null : round((float) $j->cost_usd, 6),
                'tarif' => $j->tarif,
                'durasi_ms' => $j->durasi_ms,
                'percobaan' => $j->percobaan,
                'dispatch_count' => $j->dispatch_count,
                'error' => $j->error,
                'scheduled_at' => $j->scheduled_at ? WaktuKantorAi::iso($j->scheduled_at) : null,
                'created_at' => WaktuKantorAi::iso($j->created_at),
            ];
        });

        return response()->json(['success' => true, 'jobs' => $jobs]);
    }

    /**
     * Total hari ini: job, biaya, sisa anggaran. Anggarannya dibaca dari
     * config, bukan dihitung ulang di frontend — satu sumber angka.
     */
    private function ringkasanHariIni(string $tanggal): array
    {
        $baris = AiJob::query()
            ->selectRaw('COUNT(*) AS jumlah,
                COALESCE(SUM(cost_usd), 0) AS biaya,
                SUM(status = ?) AS gagal')
            ->addBinding(AiJob::STATUS_FAILED, 'select')
            ->whereDate('created_at', $tanggal)
            ->first();

        $biaya = round((float) ($baris->biaya ?? 0), 6);
        $anggaran = (float) config('kantor_ai.budget.harian_usd', 0.15);

        return [
            'job_hari_ini' => (int) ($baris->jumlah ?? 0),
            'job_gagal_hari_ini' => (int) ($baris->gagal ?? 0),
            'biaya_hari_ini' => $biaya,
            'anggaran_harian' => $anggaran,
            'anggaran_persen' => $anggaran > 0 ? (int) round($biaya / $anggaran * 100) : null,
            'job_terbuka' => AiJob::whereIn('status', AiJob::STATUS_TERBUKA)->count(),
            'approval_pending' => DB::table('approvals')->where('status', 'pending')->count(),
        ];
    }

    /**
     * Satu baris tentang apa yang sebenarnya dihasilkan job itu. Tanpa ini
     * antrian hanya memperlihatkan status, dan "done" tidak memberi tahu
     * apakah yang tersimpan tugas, ide, atau permintaan WA.
     */
    private function ringkasOutput(AiJob $job): string
    {
        $out = (array) ($job->output ?? []);

        foreach (['tugas' => 'Tugas', 'reminder' => 'Reminder', 'ide' => 'Ide'] as $k => $label) {
            if (isset($out[$k])) {
                $judul = (string) ($out[$k]['task']['title'] ?? $out[$k]['idea']['category'] ?? '');

                return trim($label.($judul !== '' ? ': '.$judul : ''));
            }
        }

        if (isset($out['wa'])) {
            return 'WA ke '.(string) ($out['wa']['kontak'] ?? '?');
        }

        if (isset($out['ngobrol'])) {
            return 'Ngobrol';
        }

        if (isset($out['ambigu'])) {
            return 'Bertanya balik';
        }

        if (isset($out['tipe_ditolak'])) {
            return 'Ditolak: alat tidak dimiliki';
        }

        if (isset($out['pribadi'])) {
            return 'Catatan pribadi';
        }

        // Job FASE 1 menyimpan bentuk `output` yang lain. Tanpa cadangan ini
        // baris-baris lama tampil kosong di layar, seolah tidak menghasilkan
        // apa-apa.
        $tipeLlm = (string) ($out['llm']['hasil']['type'] ?? '');

        return $tipeLlm === '' ? '' : ucfirst($tipeLlm);
    }
}
