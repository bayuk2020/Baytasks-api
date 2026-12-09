<?php

namespace App\Http\Controllers\Api\N8n;

use App\Http\Controllers\Controller;
use App\Models\AiEmployee;

/**
 * Profil Karyawan AI untuk dibaca n8n saat workflow jalan (D-004): prompt,
 * model, tool yang diizinkan, dan batas job harian.
 */
class EmployeeController extends Controller
{
    public function show(string $code)
    {
        $employee = AiEmployee::where('code', $code)->first();

        if (! $employee) {
            return response()->json([
                'success' => false,
                'message' => "Karyawan '{$code}' tidak ditemukan.",
            ], 404);
        }

        // Karyawan nonaktif TETAP dikembalikan (bukan 404) supaya n8n bisa
        // membedakan "tidak ada" dari "sengaja dimatikan", dan workflow bisa
        // berhenti dengan pesan yang benar.
        $jobsToday = $employee->jobsToday();

        return response()->json([
            'success' => true,
            'employee' => [
                'id' => $employee->id,
                'code' => $employee->code,
                'name' => $employee->name,
                'role' => $employee->role,
                'system_prompt' => $employee->system_prompt,
                'model_primary' => $employee->model_primary,
                'model_fallback' => $employee->model_fallback,
                'tools' => $employee->tools ?? [],
                'requires_approval' => $employee->requires_approval,
                'is_active' => $employee->is_active,
                'daily_job_limit' => $employee->daily_job_limit,
                'jobs_today' => $jobsToday,
                // Dibaca langsung oleh node IF di n8n, supaya logika batas
                // kuota tidak perlu ditulis ulang di setiap workflow.
                'limit_tercapai' => $jobsToday >= $employee->daily_job_limit,
            ],
        ]);
    }

    /** Daftar ringkas, untuk kartu karyawan dan pemilihan di dispatcher. */
    public function index()
    {
        $employees = AiEmployee::orderBy('id')->get()->map(fn (AiEmployee $e) => [
            'code' => $e->code,
            'name' => $e->name,
            'role' => $e->role,
            'is_active' => $e->is_active,
            'jobs_today' => $e->jobsToday(),
            'daily_job_limit' => $e->daily_job_limit,
        ]);

        return response()->json([
            'success' => true,
            'employees' => $employees,
        ]);
    }
}
