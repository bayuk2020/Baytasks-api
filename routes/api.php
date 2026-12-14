<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\SubtaskController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AppSettingController;
use App\Http\Controllers\Api\BookBookmarkController;
use App\Http\Controllers\Api\BookFileController;
use App\Http\Controllers\Api\TelegramSettingController;
use App\Http\Controllers\Api\BoardController;
use App\Http\Controllers\Api\HabitController;
use App\Http\Controllers\Api\JournalController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\BookNoteController;
use App\Http\Controllers\Api\Finance\AccountController;
use App\Http\Controllers\Api\Finance\TransactionController;
use App\Http\Controllers\Api\Finance\IncomeSourceController;
use App\Http\Controllers\Api\Finance\BudgetController;
use App\Http\Controllers\Api\Finance\DebtController;
use App\Http\Controllers\Api\Finance\TradeController;
use App\Http\Controllers\Api\Finance\ContactController;
use App\Http\Controllers\Api\Finance\AnalyticsController;
use App\Http\Controllers\Api\Finance\FinanceCategoryController;
use App\Http\Controllers\Api\TelegramWebhookController;
use App\Http\Controllers\Api\GoalController;
use App\Http\Controllers\Api\MilestoneController;
use App\Http\Controllers\Api\QuarterlyPlanController;
use App\Http\Controllers\Api\StoryController;
use App\Http\Controllers\Api\MemoryController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\MindMapController;
use App\Http\Controllers\Api\AiWebController;
use App\Http\Controllers\Api\PomodoroController;
use App\Http\Controllers\Api\AnalyticsOverviewController;
use App\Http\Controllers\Api\AnalyticsAdviceController;
// Kantor AI. Di-alias karena nama kelasnya bertabrakan dengan controller lama
// di namespace Api\ (mis. Api\TaskController).
use App\Http\Controllers\Api\N8n\CaptureController as N8nCaptureController;
use App\Http\Controllers\Api\N8n\EmployeeController as N8nEmployeeController;
use App\Http\Controllers\Api\N8n\JobController as N8nJobController;
use App\Http\Controllers\Api\N8n\LlmController as N8nLlmController;
use App\Http\Controllers\Api\N8n\GerbangController;
use App\Http\Controllers\Api\KantorAi\ApprovalController as KantorAiApprovalController;
use App\Http\Controllers\Api\KantorAi\BankIdeController;
use App\Http\Controllers\Api\KantorAi\KatalogController as KantorAiKatalogController;
use App\Http\Controllers\Api\KantorAi\PapanController as KantorAiPapanController;
use App\Http\Controllers\Api\KantorAi\TujuanController as KantorAiTujuanController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| BayTasks API
|
*/

// =========================
// TEST ROUTE
// =========================

Route::get('/test', function () {
    return response()->json([
        'success' => true,
        'message' => 'BayTasks API connected',
    ]);
});

// =========================
// TASK CRUD
// =========================

Route::get('/tasks', [TaskController::class, 'index']);
Route::get('/tasks/{id}', [TaskController::class, 'show']);
Route::post('/tasks', [TaskController::class, 'store']);
Route::patch('/tasks/{id}', [TaskController::class, 'update']);
Route::delete('/tasks/{id}', [TaskController::class, 'destroy']);

// =========================
// SUBTASKS
// =========================

Route::post('/subtasks', [SubtaskController::class, 'store']);
Route::patch('/subtasks/{id}', [SubtaskController::class, 'update']);
Route::delete('/subtasks/{id}', [App\Http\Controllers\Api\TaskController::class, 'deleteSubtask']);

// =========================
// ATTACHMENTS
// =========================

Route::post('/attachments', [AttachmentController::class, 'store']);
Route::delete('/attachments/{id}', [AttachmentController::class, 'destroy']);

// =========================
// TELEGRAM SETTINGS
// =========================

Route::get('/telegram-settings', [TelegramSettingController::class, 'show']);
Route::post('/telegram-settings', [TelegramSettingController::class, 'save']);
Route::post('/tasks/reorder', [TaskController::class, 'reorder']);

// =========================
// APP SETTINGS (halaman Setting)
// =========================
// Catatan: halaman Setting TIDAK memakai /telegram-settings POST lagi, karena
// endpoint itu mengirim pesan "Koneksi BayTasks Berhasil!" ke Telegram setiap
// kali dipanggil -- dan halaman Setting menyimpan otomatis. Rutenya dibiarkan
// ada supaya pemanggil lama tidak rusak.

// =========================
// BOOK BOOKMARKS (modul Library)
// =========================
// `toggle` sengaja memakai POST ke satu alamat: menandai dan melepas penanda
// adalah tindakan yang sama dari sudut pandang user (sekali klik di pita
// penanda), jadi sisi web tidak perlu tahu lebih dulu status halamannya.

// Berkas PDF disajikan lewat rute API supaya header CORS ikut terpasang --
// pdf.js mengambilnya dengan fetch, bukan lewat <iframe>. Lihat
// BookFileController untuk alasan lengkapnya.
Route::get('/books/{book}/file', [BookFileController::class, 'show']);

Route::get('/books/{book}/bookmarks', [BookBookmarkController::class, 'index']);
Route::post('/books/{book}/bookmarks/toggle', [BookBookmarkController::class, 'toggle']);
Route::patch('/book-bookmarks/{id}', [BookBookmarkController::class, 'update']);
Route::delete('/book-bookmarks/{id}', [BookBookmarkController::class, 'destroy']);

Route::get('/app-settings', [AppSettingController::class, 'index']);
Route::patch('/app-settings', [AppSettingController::class, 'update']);
Route::post('/app-settings/sleep', [AppSettingController::class, 'sleep']);
Route::post('/app-settings/send/{jenis}', [AppSettingController::class, 'sendNow']);
Route::post('/app-settings/test-reminder', [AppSettingController::class, 'testReminder']);
Route::get('/app-settings/koneksi', [AppSettingController::class, 'koneksi']);

// =========================
// BOARDS
// =========================

Route::get('/boards', [BoardController::class, 'index']);
Route::post('/boards', [BoardController::class, 'store']);
Route::patch('/boards/{id}', [BoardController::class, 'update']);
Route::delete('/boards/{id}', [BoardController::class, 'destroy']);
Route::post('/boards/reorder', [BoardController::class, 'reorder']);

// =========================
// HABITS
// =========================

Route::get('/habits', [HabitController::class, 'index']);
Route::post('/habits', [HabitController::class, 'store']);
Route::patch('/habits/{id}', [HabitController::class, 'update']);
Route::post('/habits/{id}/toggle', [HabitController::class, 'toggle']);
Route::delete('/habits/{id}', [HabitController::class, 'destroy']);
Route::post('/habits/{id}/archive', [HabitController::class, 'archive']);

// =========================
// JOURNAL
// =========================
Route::apiResource('journals', JournalController::class);

// =========================
// BOOKS & BOOK NOTES / LIBRARY / READING VAULT
// =========================
Route::get('/books', [BookController::class, 'index']);
Route::post('/books', [BookController::class, 'store']);
Route::put('/books/{book}', [BookController::class, 'update']);
Route::delete('/books/{book}', [BookController::class, 'destroy']);
Route::post('/books/{book}/progress', [BookController::class, 'updateProgress']);
Route::post('/books/upload-cover', [BookController::class, 'uploadCover']);
Route::post('/books/upload-pdf', [BookController::class, 'uploadPdf']);
Route::post('/book-notes', [BookNoteController::class, 'store']);
Route::put('/book-notes/{bookNote}', [BookNoteController::class, 'update']);
Route::delete('/book-notes/{bookNote}', [BookNoteController::class, 'destroy']);

// =========================
// STORY (Personal Facebook Feed)
// =========================

Route::get('/stories', [StoryController::class, 'index']);
Route::post('/stories', [StoryController::class, 'store']);
Route::delete('/stories/{story}', [StoryController::class, 'destroy']);

// =========================
// MEMORIES (Log aktivitas dari bot Telegram / AI)
// =========================

Route::get('/memories', [MemoryController::class, 'index']);

// =========================
// MIND MAP (pohon topik & task, opsional tertaut ke task papan)
// =========================

Route::get('/mind-maps', [MindMapController::class, 'index']);
Route::post('/mind-maps', [MindMapController::class, 'store']);
Route::get('/mind-maps/{mindMap}', [MindMapController::class, 'show']);
Route::patch('/mind-maps/{mindMap}', [MindMapController::class, 'update']);
Route::delete('/mind-maps/{mindMap}', [MindMapController::class, 'destroy']);

Route::post('/mind-map-nodes', [MindMapController::class, 'storeNode']);
Route::patch('/mind-map-nodes/{node}', [MindMapController::class, 'updateNode']);
Route::patch('/mind-map-nodes/{node}/move', [MindMapController::class, 'moveNode']);
Route::delete('/mind-map-nodes/{node}', [MindMapController::class, 'destroyNode']);
Route::post('/mind-map-nodes/{node}/link', [MindMapController::class, 'linkNode']);
Route::delete('/mind-map-nodes/{node}/link', [MindMapController::class, 'unlinkNode']);

// =========================
// ACTIVITY LOG (timeline Task/Subtask lintas board -- seksi Calendar)
// =========================

Route::get('/activity-log', [ActivityLogController::class, 'index']);

// =========================
// POMODORO (rekaman tiap segmen sesi fokus / istirahat)
// =========================

Route::get('/pomodoro/sessions', [PomodoroController::class, 'index']);
Route::post('/pomodoro/sessions', [PomodoroController::class, 'store']);
Route::get('/pomodoro/today', [PomodoroController::class, 'today']);
Route::get('/pomodoro/stats', [PomodoroController::class, 'stats']);

// Sesi "terbuka" -- dipakai bersama oleh web, bot Telegram, dan chat AI
// supaya sesi yang dimulai di satu tempat bisa dilihat/dihentikan di tempat lain.
Route::get('/pomodoro/active', [PomodoroController::class, 'active']);
Route::post('/pomodoro/start', [PomodoroController::class, 'start']);
Route::post('/pomodoro/stop', [PomodoroController::class, 'stop']);

// =========================
// ANALYTICS (rekap lintas modul + saran AI)
// =========================

Route::get('/analytics/overview', AnalyticsOverviewController::class);
Route::post('/analytics/advice', AnalyticsAdviceController::class);

// =========================
// AI WEB CHAT (widget FloatingAiChat -- pipeline SAMA PERSIS dengan bot Telegram)
// =========================

Route::post('/ai/chat', [AiWebController::class, 'chat']);

// =========================
// AUTH USER
// =========================

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// =========================
// FINANCE
// =========================

Route::prefix('finance')->group(function () {
    // 2. DAFTARKAN ROUTE ANALITIK BARU DI SINI
    // Hasil jalurnya otomatis menjadi: /api/finance/analytics-data
    Route::get('analytics-data', AnalyticsController::class);

    Route::get('categories', [FinanceCategoryController::class, 'index']);

    Route::get('contacts/analytics', [ContactController::class, 'analytics']);
    Route::get('contacts/{contact}/transactions', [ContactController::class, 'transactions']);

    Route::apiResource('contacts', ContactController::class);
    Route::apiResource('accounts', AccountController::class);
    Route::apiResource('transactions', TransactionController::class);
    Route::apiResource('income-sources', IncomeSourceController::class)->except(['show']);
    Route::apiResource('budgets', BudgetController::class);
    Route::apiResource('debts', DebtController::class);
    
    Route::post('debts/{debt}/payments', [DebtController::class, 'payment']);
    Route::apiResource('trades', TradeController::class);
});


// =========================
// GOALS SYSTEM API
// =========================
Route::apiResource('goals', GoalController::class);
// Didaftarkan SEBELUM apiResource. Kalau ditaruh sesudah, `milestones/reorder`
// akan lebih dulu cocok dengan pola `milestones/{milestone}` milik apiResource
// dan Laravel mengira "reorder" adalah sebuah id.
Route::post('milestones/reorder', [MilestoneController::class, 'reorder']);
Route::apiResource('milestones', MilestoneController::class)->only(['store', 'update', 'destroy']);
Route::apiResource('quarterly-plans', QuarterlyPlanController::class)->only(['store', 'update']);

Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle']);

// =========================
// KANTOR AI -- dipanggil n8n
// =========================
// SATU-SATUNYA grup route di berkas ini yang punya penjaga: header X-N8N-Key,
// dicek middleware VerifyN8nKey ke config('services.n8n.key'). Route di atas
// SENGAJA tidak disentuh (D-025) -- menambah auth ke sana berisiko mematikan
// frontend dan bot yang sudah jalan.
//
// Bedanya dengan route lain di berkas ini: waktu masuk dan keluar ISO-8601
// +07:00, bukan epoch milliseconds. n8n dan hasil eval memakai ISO.

Route::middleware('n8n.key')->prefix('n8n')->group(function () {
    // Profil karyawan, dibaca saat workflow jalan (D-004).
    Route::get('employees', [N8nEmployeeController::class, 'index']);
    Route::get('employees/{code}', [N8nEmployeeController::class, 'show']);

    // Antrian job. `macet` didaftarkan SEBELUM `{id}` -- kalau ditaruh sesudah,
    // Laravel akan mengira "macet" adalah sebuah id.
    Route::post('jobs', [N8nJobController::class, 'store']);
    Route::get('jobs/macet', [N8nJobController::class, 'macet']);
    // FASE 2. `serah-terima` juga didaftarkan sebelum `{id}`, alasan sama.
    Route::post('jobs/serah-terima', [N8nJobController::class, 'serahTerima']);
    Route::get('jobs/{id}/konteks', [N8nJobController::class, 'konteks']);
    Route::patch('jobs/{id}', [N8nJobController::class, 'update']);

    // Otak bersama (FASE 1): satu panggilan LLM untuk satu karyawan, dengan
    // rantai fallback, mode JSON, validasi di PHP, dan pencatatan biaya.
    Route::post('llm', N8nLlmController::class);

    // Keluaran Sekretaris, mendarat di tabel yang sudah ada.
    Route::post('tasks', [N8nCaptureController::class, 'task']);
    Route::post('reminders', [N8nCaptureController::class, 'reminder']);
    Route::post('ideas', [N8nCaptureController::class, 'idea']);
    Route::post('private', [N8nCaptureController::class, 'private']);

    // Gerbang Telegram generik (FASE 2): satu jalur untuk SEMUA karyawan,
    // dipanggil satu workflow n8n di path /webhook/tg/<kode>. Verifikasi
    // secret per karyawan ada di dalam `masuk`, bukan di n8n, supaya
    // menambah karyawan tidak butuh perubahan env service n8n (D-068).
    Route::post('tg/masuk', [GerbangController::class, 'masuk']);
    Route::post('tg/keluar', [GerbangController::class, 'keluar']);
});

// =========================
// KANTOR AI -- dipakai UI BayTasks
// =========================
// Pintu KEDUA approval, dan angka untuk halaman "Kantor AI". Tanpa auth,
// mengikuti pola route lain di berkas ini (lihat `finance/*`): aplikasi satu
// pengguna di localhost, dan menambah auth ke sebagian route saja akan
// mematikan frontend yang sudah jalan (D-025). Dicatat di docs/BACKLOG.md.

Route::prefix('kantor-ai')->group(function () {
    Route::get('karyawan', [KantorAiPapanController::class, 'karyawan']);
    Route::get('jobs', [KantorAiPapanController::class, 'jobs']);
    Route::get('approvals', [KantorAiApprovalController::class, 'index']);
    Route::get('approvals/{id}', [KantorAiApprovalController::class, 'show']);
    Route::post('approvals/{id}/putuskan', [KantorAiApprovalController::class, 'putuskan']);

    // FASE 3: tujuan CEO. Ada di HTTP karena bot CEO belum punya token (C1).
    Route::get('tujuan', [KantorAiTujuanController::class, 'index']);
    Route::post('tujuan', [KantorAiTujuanController::class, 'store']);
    Route::post('tujuan/{id}/putaran', [KantorAiTujuanController::class, 'putaran']);

    // FASE 4 (lanjutan): katalog brand + produk (D-072). Fakta produk adalah
    // satu-satunya sumber klaim yang sah, jadi harus bisa diisi dari layar —
    // daftar yang hanya bisa diisi lewat terminal akan tetap kosong.
    Route::get('katalog', [KantorAiKatalogController::class, 'index']);
    Route::post('katalog/brand', [KantorAiKatalogController::class, 'storeBrand']);
    Route::put('katalog/brand/{id}', [KantorAiKatalogController::class, 'updateBrand']);
    Route::post('katalog/produk', [KantorAiKatalogController::class, 'storeProduct']);
    Route::put('katalog/produk/{id}', [KantorAiKatalogController::class, 'updateProduct']);
    Route::post('katalog/produk/{id}/arsip', [KantorAiKatalogController::class, 'arsipProduct']);

    // FASE 7 / D-073 BAGIAN 4: Bank Ide. Tabel `ideas` sudah lama bisa diisi
    // -- lewat n8n, lewat Sekretaris -- tanpa satu pun layar untuk
    // membukanya. Ide yang masuk ke tempat yang tidak pernah dibuka sama
    // saja dengan ide yang dibuang.
    Route::get('ide', [BankIdeController::class, 'index']);
    Route::post('ide', [BankIdeController::class, 'store']);
    Route::put('ide/{id}', [BankIdeController::class, 'update']);
    Route::delete('ide/{id}', [BankIdeController::class, 'destroy']);
    Route::post('ide/{id}/jadikan-tugas', [BankIdeController::class, 'jadikanTugas']);
    Route::post('ide/{id}/lampiran', [BankIdeController::class, 'tambahLampiran']);
    Route::delete('ide/{id}/lampiran/{lampiranId}', [BankIdeController::class, 'hapusLampiran']);
});