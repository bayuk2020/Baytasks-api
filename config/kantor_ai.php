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
    | CEO (FASE 3)
    |----------------------------------------------------------------------
    |
    | `maks_putaran` adalah pagar dari perintah induk: satu tujuan paling
    | banyak lima kali dipikirkan. Nilainya disalin ke `ai_goals.maks_putaran`
    | waktu tujuan dibuat, jadi tujuan yang sudah jalan tidak ikut berubah
    | kalau angka di sini diubah -- pagar sebuah tujuan tetap seperti waktu ia
    | dimulai.
    |
    | `jeda_putaran_menit` mencegah CEO memanggil dirinya sendiri terus-menerus
    | untuk membaca "langkahnya masih jalan". Thinking `deepseek-v4-pro` itu
    | bagian termahal di kantor ini; menunggu setengah jam tidak merugikan
    | pekerjaan yang baru dikirim semenit lalu.
    |
    | `laporan_jam` dan `laporan_menit` adalah jam laporan harian dalam WIB.
    */
    /*
    |----------------------------------------------------------------------
    | Render gambar (FASE 4)
    |----------------------------------------------------------------------
    |
    | PLAN menyebut Playwright. Playwright tidak terpasang dan sandbox
    | memblokir pemasangan software, sementara Chrome dan Edge dua-duanya
    | sudah ada di Windows ini dan `--screenshot` bawaannya menghasilkan PNG
    | yang benar. Jadi yang dipakai itu (D-070).
    |
    | `browser` kosong = cari sendiri: Chrome dulu, Edge cadangan. Isi hanya
    | kalau browsernya di tempat yang tidak biasa.
    */
    'render' => [
        'browser' => env('KANTOR_AI_BROWSER', ''),
        'batas_detik' => (int) env('KANTOR_AI_RENDER_BATAS', 60),
    ],

    'ceo' => [
        'maks_putaran' => (int) env('KANTOR_AI_CEO_MAKS_PUTARAN', 5),
        'jeda_putaran_menit' => (int) env('KANTOR_AI_CEO_JEDA_MENIT', 30),
        'laporan_jam' => 7,
        'laporan_menit' => 0,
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
    | Satu bot Telegram per karyawan (FASE 2)
    |----------------------------------------------------------------------
    |
    | Kunci = `code` di `ai_employees`, huruf kecil. Nama env mengikuti
    | perintah induk: TG_BOT_<KODE>_TOKEN dan TG_BOT_<KODE>_SECRET.
    |
    | Kenapa daftarnya di sini dan bukan dibaca dinamis dengan
    | env('TG_BOT_'.$kode.'_TOKEN'): env() di luar config/ adalah alasan
    | `config:cache` dilarang di repo ini. Satu baris per karyawan baru itu
    | harga yang murah untuk tidak menambah utang yang sama.
    |
    | Kenapa secret-nya diperiksa LARAVEL, bukan n8n: aturan keras #3 (secret
    | hanya di satu tempat) dan #1 (n8n tidak menyimpan state). Akibatnya n8n
    | memulai satu eksekusi untuk webhook yang belum terverifikasi; itu
    | disengaja dan batasnya jelas — node pertama memanggil endpoint ini,
    | endpoint menolak, dan tidak ada apa pun yang tertulis.
    |
    | Sekretaris jatuh ke env FASE 1 kalau TG_BOT_SEKRETARIS_* belum diisi,
    | supaya memindahkan Sekretaris ke gerbang generik tidak butuh satu pun
    | baris .env baru. Keduanya menunjuk bot TEST (aturan keras #5).
    |
    | Rantainya BERHENTI di sini: kalau kedua env itu kosong, karyawan tidak
    | mengirim apa pun dan menulisnya di log. Ia TIDAK jatuh lagi ke
    | `kantor_ai.telegram.token`, yang cadangannya adalah TELEGRAM_BOT_TOKEN
    | alias bot produksi. Itu sempat terjadi 2026-12-09: balasan dan tombol
    | approval Sekretaris keluar dari @baytasks_bot, dan tombol dari bot
    | produksi mengirim callback ke webhook produksi yang tidak pernah dilihat
    | Kantor AI -- pintu approval Telegram kelihatan hidup padahal mati.
    | Lihat TelegramKantorAi::token().
    |
    */
    'bot' => [
        'sekretaris' => [
            'token' => env('TG_BOT_SEKRETARIS_TOKEN') ?: env('KANTOR_AI_TELEGRAM_TOKEN'),
            'secret' => env('TG_BOT_SEKRETARIS_SECRET') ?: env('TELEGRAM_WEBHOOK_SECRET'),
        ],

        // CEO, Designer, dan Publisher TIDAK punya cadangan. Sekretaris
        // punya karena barisnya lahir sebelum bot per karyawan ada; ketiga
        // ini lahir sesudahnya, jadi tidak ada warisan yang perlu dijaga.
        // Satu token bersama berarti tombol approval Publisher mengirim
        // callback ke webhook bot Sekretaris, dan verifikasi secret-nya
        // lolos untuk karyawan yang salah.
        'ceo' => [
            'token' => env('TG_BOT_CEO_TOKEN'),
            'secret' => env('TG_BOT_CEO_SECRET'),
        ],

        'designer' => [
            'token' => env('TG_BOT_DESIGNER_TOKEN'),
            'secret' => env('TG_BOT_DESIGNER_SECRET'),
        ],

        'publisher' => [
            'token' => env('TG_BOT_PUBLISHER_TOKEN'),
            'secret' => env('TG_BOT_PUBLISHER_SECRET'),
        ],

        /*
         * @baytasks_bot — bot PRODUKSI, terdaftar di sini hanya supaya
         * reminder agen bisa dikirim lewat bot yang membuatnya (D-073).
         *
         * `secret` sengaja KOSONG, dan itu bukan kelalaian: bot ini tidak
         * masuk lewat gerbang Kantor AI sama sekali. Webhook-nya tetap
         * menunjuk ke `/api/telegram/webhook` milik AI lama dan TIDAK
         * disentuh (D-027). Secret kosong berarti setiap percobaan masuk
         * lewat gerbang dengan kode ini gagal tertutup.
         */
        'baytasks' => [
            'token' => env('TELEGRAM_BOT_TOKEN'),
            'secret' => '',
        ],
    ],

    /*
    |----------------------------------------------------------------------
    | Siapa yang boleh bicara dengan karyawan
    |----------------------------------------------------------------------
    |
    | Satu chat_id saja: Bayu. Bukan kerapian — bot Telegram bisa ditemukan
    | siapa pun yang tahu namanya, dan setiap pesan yang lolos ke LLM
    | memakai uang dari budget harian yang sama.
    |
    | Kosong = tidak ada pembatasan. Itu hanya untuk uji; di mesin ini
    | N8N_TELEGRAM_CHAT_ID sudah terisi.
    |
    */
    'chat_diizinkan' => env('N8N_TELEGRAM_CHAT_ID'),

    /*
    |----------------------------------------------------------------------
    | Ke mana dispatcher menyerahkan job (FASE 2)
    |----------------------------------------------------------------------
    |
    | Webhook workflow `kantor-ai-job` di n8n. Kosong = dispatcher tidak
    | menjalankan apa pun dan job tetap `queued` sampai kedaluwarsa 72 jam.
    | Itu disengaja: job yang ditandai gagal karena dispatcher belum
    | dikonfigurasi tidak akan selamat waktu konfigurasinya diisi.
    |
    | 127.0.0.1, bukan domain publik: Laravel dan n8n satu mesin, jadi tidak
    | ada alasan panggilan ini keluar lewat Cloudflare.
    |
    */
    'n8n' => [
        'webhook_job' => env('KANTOR_AI_N8N_WEBHOOK_JOB', 'http://127.0.0.1:5678/webhook/kantor-ai/job'),

        /*
        |------------------------------------------------------------------
        | Penjaga workflow (D-072)
        |------------------------------------------------------------------
        |
        | Workflow yang WAJIB aktif, dan cara memeriksanya. Ada karena
        | kegagalan yang sudah terjadi DUA KALI: `n8n import:workflow`
        | menonaktifkan (D-067), dan gerbang yang nonaktif membuat Telegram
        | menerima 404 — semua pesan masuk hilang tanpa satu pun tanda di
        | BayTasks. Sekali 40 menit, sekali lebih lama.
        |
        | `cara`:
        |   - `post`  : benar-benar memanggil webhooknya dan menuntut 200.
        |               Hanya untuk gerbang: POST dengan secret kosong
        |               ditolak Laravel di langkah pertama, jadi tidak ada
        |               job, tidak ada token, tidak ada pesan.
        |   - `daftar`: GET, lalu BACA pesan 404-nya. n8n membedakan dua hal
        |               dengan kalimat yang berbeda:
        |                 aktif   -> "not registered for GET requests"
        |                 mati    -> "The requested webhook ... is not registered"
        |               Dipakai untuk workflow job: POST ke situ akan
        |               MENJALANKAN sesuatu, dan penjaga tidak boleh
        |               membelanjakan uang untuk memeriksa dirinya sendiri.
        |
        | `cli` dipakai mengaktifkan ulang. Perintah n8n memakai nama shim
        | `n8n` yang sempat rusak di mesin ini, jadi yang dipakai jalur
        | node + bin langsung.
        */
        'jaga' => [
            'aktif' => (bool) env('KANTOR_AI_JAGA_N8N', true),
            'cli' => env('KANTOR_AI_N8N_CLI', 'C:/Users/bayuk/AppData/Roaming/npm/node_modules/n8n/bin/n8n'),
            'node' => env('KANTOR_AI_NODE', 'node'),

            /*
            | API n8n, untuk memeriksa FLAG `active` yang tersimpan — bukan
            | hanya webhooknya.
            |
            | Perlu karena terukur 2026-12-11: `update:workflow --active=false`
            | membuat flag tersimpannya mati, TAPI n8n yang sedang berjalan
            | masih melayani webhooknya. Jadi workflow bisa "mati di catatan,
            | hidup di jaringan" — dan baru benar-benar hilang pada restart
            | berikutnya. Probe webhook saja menemukannya terlambat (sesudah
            | restart, dalam 5 menit); API ini menemukannya sekarang.
            |
            | Kosong = pemeriksaan ini dilewati, dan penjaga tetap berguna.
            | Kuncinya dibuat di UI n8n (Settings > n8n API), jadi C1.
            */
            'api_base' => env('KANTOR_AI_N8N_API_BASE', 'http://127.0.0.1:5678/api/v1'),
            // Dua nama diterima dengan sengaja: `docs/LANGKAH-MANUAL.md`
            // menyuruh Bayu memakai `N8N_API_KEY`, dan kuncinya sudah
            // terpasang dengan nama itu. Menyuruhnya menyunting `.env` ulang
            // hanya untuk kerapian penamaan bukan pertukaran yang adil.
            'api_key' => env('KANTOR_AI_N8N_API_KEY') ?: env('N8N_API_KEY'),
            'workflow' => [
                [
                    'id' => env('KANTOR_AI_WF_GERBANG', 'F618leSW7aPdmcRF'),
                    'nama' => 'kantor-ai-gateway',
                    'url' => env('KANTOR_AI_WF_GERBANG_URL', 'http://127.0.0.1:5678/webhook/tg'),
                    'cara' => 'post',
                ],
                [
                    'id' => env('KANTOR_AI_WF_JOB', 'ovnSXvZZXZvHPhfU'),
                    'nama' => 'kantor-ai-job',
                    'url' => env('KANTOR_AI_N8N_WEBHOOK_JOB', 'http://127.0.0.1:5678/webhook/kantor-ai/job'),
                    'cara' => 'daftar',
                ],
            ],
        ],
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
    /*
    |--------------------------------------------------------------------------
    | Papan tujuan (D-073 BAGIAN 2)
    |--------------------------------------------------------------------------
    |
    | Tugas kerja ke papan Kerjaan, tugas pribadi ke papan Personal. Id-nya
    | di config, bukan ditulis langsung di kode: papan bisa diganti namanya
    | atau dibuat ulang, dan tugas yang nyasar ke papan yang salah tidak
    | pernah terlihat lagi.
    |
    */
    'board' => [
        'kerjaan' => (int) env('KANTOR_AI_BOARD_KERJAAN', 2),
        'pribadi' => (int) env('KANTOR_AI_BOARD_PRIBADI', 4),
    ],

    /*
    |--------------------------------------------------------------------------
    | Keuangan (D-073 BAGIAN 2)
    |--------------------------------------------------------------------------
    |
    | Nama kategori di BayTasks berbahasa Inggris, pesan Bayu berbahasa
    | Indonesia. Yang dibutuhkan peta kata, bukan panggilan model kedua.
    | Kategori yang disebut di sini WAJIB benar-benar ada di
    | `finance_categories`; yang tidak ada akan ditolak eksekutor AI lama --
    | penolakan yang jujur, bukan transaksi dengan kategori karangan.
    |
    */
    'keuangan' => [
        'kata_kategori' => [
            'bensin' => 'Transport',
            'parkir' => 'Transport',
            'ojek' => 'Transport',
            'grab' => 'Transport',
            'tol' => 'Transport',
            'makan' => 'Food',
            'nasi' => 'Food',
            'warung' => 'Food',
            'sarapan' => 'Food',
            'kopi' => 'Consumption',
            'rokok' => 'Consumption',
            'jajan' => 'Consumption',
            'snack' => 'Consumption',
            'pulsa' => 'Bills',
            'listrik' => 'Bills',
            'token' => 'Bills',
            'internet' => 'Bills',
            'wifi' => 'Bills',
            'obat' => 'Health',
            'dokter' => 'Health',
            'langganan' => 'Subscriptions',
            'baju' => 'Shopping',
            'belanja' => 'Shopping',
        ],
    ],

    'schema' => [
        'sekretaris' => [
            'tipe_sah' => ['tugas', 'reminder', 'ide', 'wa', 'keuangan', 'ngobrol', 'ambigu'],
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
