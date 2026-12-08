<?php

/*
|--------------------------------------------------------------------------
| Kantor AI — otak bersama
|--------------------------------------------------------------------------
|
| Satu tempat untuk hal-hal yang dipakai POST /api/n8n/llm: daftar provider,
| tarif, budget harian, dan schema keluaran per karyawan.
|
| Kenapa di config, bukan env() langsung dari kode seperti AiService: supaya
| nilainya bisa diubah tanpa menyentuh kode, dan supaya ada SATU daftar tarif.
| Catatan penting: `php artisan config:cache` TIDAK BOLEH dijalankan di repo
| ini (kode AI lama memakai env() di luar config/), jadi env() di berkas ini
| memang selalu dibaca ulang tiap request. Itu disengaja, bukan kelalaian.
|
*/

return [

    /*
    |----------------------------------------------------------------------
    | Provider
    |----------------------------------------------------------------------
    |
    | `api` memberi tahu LlmService cara menyusun badan permintaan:
    |   gemini  — generateContent, schema penuh lewat responseSchema
    |   openai  — chat/completions, response_format hanya json_object
    |
    | Nama model DIPERIKSA dari endpoint /models masing-masing provider pada
    | 2026-12-08, bukan dari ingatan. deepseek-flash dan deepseek-v4-pro
    | adalah dua model yang benar-benar ada di akun ini.
    |
    */
    'provider' => [
        'deepseek' => [
            'nama' => 'DeepSeek',
            'api' => 'openai',
            'url' => 'https://api.deepseek.com/chat/completions',
            'env_key' => ['DEEPSEEK_API_KEYS', 'DEEPSEEK_API_KEY'],
            'saldo_url' => 'https://api.deepseek.com/user/balance',
            // Thinking DeepSeek NYALA kalau parameternya dihilangkan
            // (dokumentasi resmi). Jadi parameter ini wajib dikirim, dan
            // nilainya datang dari ai_employees.model_settings.
            'dukung_thinking' => true,
            'thinking_mati' => 'disabled',
            'thinking_nyala' => 'enabled',
            'berbayar' => true,
        ],
        'zai' => [
            'nama' => 'Z.ai GLM',
            'api' => 'openai',
            'url' => 'https://api.z.ai/api/paas/v4/chat/completions',
            'env_key' => ['ZAI_API_KEYS', 'ZAI_API_KEY'],
            'dukung_thinking' => true,
            // BELUM TERBUKTI BENAR (D-066). `glm-5.3-flash` menolak keempat
            // bentuk yang dicoba — `disabled`, `enabled`, `low`, dan
            // `reasoning_effort` — semuanya HTTP 400. Dan begitu field
            // `thinking` dihilangkan sama sekali, jawabannya 429 "Insufficient
            // balance or no resource package": akun Z.ai ini tidak punya paket,
            // jadi tidak ada satu pun panggilan GLM yang pernah mencapai
            // modelnya. Nilai di bawah tebakan dari pesan error; GLM juga
            // sudah dikeluarkan dari rantai Sekretaris sampai paketnya terisi.
            'thinking_mati' => 'low',
            'thinking_nyala' => 'high',
            'berbayar' => false,
        ],
        'gemini' => [
            'nama' => 'Gemini',
            'api' => 'gemini',
            'url' => 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent',
            'env_key' => ['GEMINI_API_KEYS', 'GEMINI_API_KEY'],
            'dukung_thinking' => false,
            'berbayar' => false,
        ],
        'groq' => [
            'nama' => 'Groq',
            'api' => 'openai',
            'url' => 'https://api.groq.com/openai/v1/chat/completions',
            'env_key' => ['GROQ_API_KEYS', 'GROQ_API_KEY'],
            'dukung_thinking' => false,
            'berbayar' => false,
        ],
        'openrouter' => [
            'nama' => 'OpenRouter',
            'api' => 'openai',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'env_key' => ['OPENROUTER_API_KEYS', 'OPENROUTER_API_KEY'],
            'dukung_thinking' => false,
            'berbayar' => false,
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | Provider mana untuk nama model apa
    |----------------------------------------------------------------------
    |
    | Awalan nama model, dicocokkan dari yang terpanjang. Dengan ini
    | ai_employees cukup menyimpan nama model, bukan nama provider.
    |
    */
    'awalan_model' => [
        'deepseek' => 'deepseek',
        'glm' => 'zai',
        'gemini' => 'gemini',
        'openai/' => 'groq',
        'llama' => 'groq',
        'nvidia/' => 'openrouter',
    ],

    /*
    |----------------------------------------------------------------------
    | Tarif, dolar per 1 JUTA token, TARIF OFF-PEAK
    |----------------------------------------------------------------------
    |
    | Dari halaman resmi https://api-docs.deepseek.com/quick_start/pricing,
    | dibaca 2026-12-08. Tarif peak = 2x off-peak.
    |
    | Model yang tidak ada di daftar ini dihitung $0 — bukan karena gratis
    | selamanya, tapi karena tidak ada uang keluar dari akun ini untuk model
    | itu hari ini. Begitu satu model jadi berbayar, tarifnya WAJIB masuk ke
    | sini, kalau tidak biaya hariannya terhitung nol dan budget tidak pernah
    | tersentuh.
    |
    */
    'tarif' => [
        'deepseek-flash' => ['hit' => 0.003, 'miss' => 0.15, 'out' => 0.60],
        'deepseek-v4-pro' => ['hit' => 0.022, 'miss' => 0.66, 'out' => 1.98],
    ],

    /*
    | Jam peak DeepSeek dalam UTC: Senin–Jumat 01.00–04.00 dan 06.00–10.00,
    | yaitu 08.00–11.00 dan 13.00–17.00 WIB.
    */
    'jam_peak_utc' => [[1, 4], [6, 10]],

    /*
    |----------------------------------------------------------------------
    | Budget harian
    |----------------------------------------------------------------------
    */
    'budget' => [
        'harian_usd' => (float) env('DAILY_LLM_BUDGET_USD', 0.15),

        // Di bawah ambang ini, saldo DeepSeek dianggap kritis dan Bayu
        // diberi tahu sekali sehari.
        'saldo_minimal_usd' => (float) env('DEEPSEEK_SALDO_MINIMAL_USD', 1.0),
    ],

    /*
    |----------------------------------------------------------------------
    | Batas waktu bawaan, detik
    |----------------------------------------------------------------------
    |
    | Dipakai kalau ai_employees.model_settings tidak menyebutkannya.
    | `total` 45 detik untuk karyawan real-time: itu di bawah ambang retry
    | webhook Telegram, dan retry berarti job dobel.
    |
    */
    'batas' => [
        'total' => 45,
        'panggilan' => 20,
        'koneksi' => 10,
    ],

    /*
    |----------------------------------------------------------------------
    | Telegram untuk notifikasi Kantor AI
    |----------------------------------------------------------------------
    |
    | KANTOR_AI_TELEGRAM_TOKEN sengaja dipisah dari TELEGRAM_BOT_TOKEN: Fase 1
    | hanya boleh memakai bot TEST (aturan keras #5). Kalau belum diisi,
    | notifikasi jatuh ke token produksi — itu TIDAK menyentuh webhook bot
    | produksi (cuma mengirim pesan keluar), tapi pesannya akan muncul di chat
    | produksi.
    |
    */
    'telegram' => [
        'token' => env('KANTOR_AI_TELEGRAM_TOKEN') ?: env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('N8N_TELEGRAM_CHAT_ID'),
    ],

    /*
    |----------------------------------------------------------------------
    | Schema keluaran per karyawan
    |----------------------------------------------------------------------
    |
    | Pindah ke sini dari node "Siapkan prompt" di n8n. Alasannya bukan
    | kerapian: `response_format` DeepSeek TIDAK menerima schema, jadi enum
    | `type` tidak bisa dipaksakan provider, dan satu-satunya tempat yang
    | bisa memaksanya adalah PHP. Begitu validasinya di PHP, schema-nya juga
    | harus di PHP — kalau tidak, ada dua daftar nilai sah yang bisa berbeda.
    |
    */
    'schema' => [
        'sekretaris' => [
            'tipe_sah' => ['tugas', 'reminder', 'ide', 'wa', 'ngobrol', 'ambigu'],
            'project_sah' => ['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'P7', 'P8', 'P9', 'UNIMUS', 'BISNIS', 'PRIBADI'],
            'max_balasan' => 500,
            'balasan_bawaan' => 'Siap. Kirim saja tugasnya, remindernya, atau idenya.',
            'ambang_yakin' => 0.7,

            /*
            | Pemicu "mungkin_wa": mengulang panggilan sekali kalau pesannya
            | memuat kata yang biasanya berarti mengirim pesan ke orang lain
            | tapi model memilih tugas/reminder.
            |
            | MATI karena diukur, bukan karena tidak dipercaya. Pada 30 sampel
            | eval lewat endpoint ini, skornya PERSIS SAMA dengan dan tanpa
            | pemicu itu (LOLOS PENUH 83,3%, kontak 5/5) -- yang membetulkan
            | kelas `wa` adalah aturan BATAS "wa" di prompt v4, bukan panggilan
            | kedua. Yang tersisa dari pemicu itu hanya ongkosnya: latency
            | rata-rata 2147 ms vs 1655 ms, dan token masuk 6284 miss vs 4876.
            |
            | Dibiarkan ada, bukan dihapus: kalau suatu saat Sekretaris pindah
            | ke model yang tidak sekuat ini pada kelas `wa`, pemicunya bisa
            | dinyalakan tanpa menulis kode lagi.
            */
            'ulang_mungkin_wa' => false,
        ],
    ],

];
