<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\MuseController;
use App\Http\Controllers\Api\MuseModuleController;

Route::prefix('v1')->name('muse.')->controller(MuseController::class)->group(function () {
    Route::get('office', 'office')->name('office');
    Route::get('owner/office', 'office')->name('owner.office');
    Route::get('owner/tasks/{id}', 'show')->whereNumber('id')->name('owner.show');
    Route::post('owner/tasks/{id}/decision', 'decision')->whereNumber('id')->name('owner.decision');
    Route::post('tasks/{id}/verify', 'verify')->whereNumber('id')->name('verify');
    Route::post('tasks/{id}/decision', 'decision')->whereNumber('id')->name('decision');
    Route::get('boards', 'boards')->name('boards');
    Route::get('tasks', 'index')->name('index');
    Route::get('tasks/{id}', 'show')->whereNumber('id')->name('show');
    Route::post('tasks', 'store')->name('store');
    Route::patch('tasks/{id}', 'update')->whereNumber('id')->name('update');
    Route::post('tasks/{id}/comments', 'comment')->whereNumber('id')->name('comment');
    Route::post('boards', 'storeBoard')->name('boards.store');
    Route::patch('boards/{id}', 'updateBoard')->whereNumber('id')->name('boards.update');
    Route::delete('boards/{id}', 'destroyBoard')->whereNumber('id')->name('boards.destroy');
});

Route::prefix('v1')->name('muse.modules.')->controller(MuseModuleController::class)->group(function () {
    Route::get('modules', 'catalog')->name('catalog');
    Route::any('modules/{path}', 'dispatch')->where('path', '.*')->name('dispatch');
});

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
use App\Http\Controllers\Api\KantorAi\BankIdeController;
use App\Http\Controllers\Api\KantorAi\KatalogController as KantorAiKatalogController;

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

// Katalog dan Bank Ide tetap dipakai halaman masing-masing.
Route::prefix('kantor-ai')->group(function () {
    // FASE 4 (lanjutan): katalog brand + produk (D-072). Fakta produk adalah
    // satu-satunya sumber klaim yang sah, jadi harus bisa diisi dari layar ΓÇö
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
