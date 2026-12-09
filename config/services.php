<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Kantor AI (n8n)
    |--------------------------------------------------------------------------
    |
    | Dipakai HANYA oleh route /api/n8n/* lewat middleware VerifyN8nKey.
    | Route lama tidak disentuh sama sekali (D-025).
    |
    | Ditaruh di sini, bukan dibaca env() langsung dari kode seperti yang
    | dilakukan AiService dan TelegramService, supaya tidak putus kalau suatu
    | hari `php artisan config:cache` dijalankan.
    |
    */

    'n8n' => [
        // N8N_KEY di .env. Tanpa ini, middleware menolak SEMUA permintaan
        // (gagal tertutup) -- lihat VerifyN8nKey.
        'key' => env('N8N_KEY'),

        // Board tujuan task dan reminder yang dibuat Sekretaris. `tasks` tidak
        // punya project_id (relasinya lewat boards.project_id), dan membuat
        // board baru per project akan mengacak Kanban yang sudah dipakai --
        // jadi kode project ikut sebagai tag, lihat D-030.
        'board_id' => env('N8N_BOARD_ID', 1),

        // Lead time reminder default. '10m' memicu DUA alarm di
        // SendTaskReminders: T-10 menit dan tepat waktu. '0m' hanya tepat waktu.
        'reminder_lead' => env('N8N_REMINDER_LEAD', '10m'),
    ],

];
