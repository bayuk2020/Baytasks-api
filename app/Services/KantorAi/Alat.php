<?php

namespace App\Services\KantorAi;

use App\Models\AiEmployee;

/**
 * Daftar alat yang boleh dipakai karyawan AI, dan pemetaannya ke `type` hasil
 * model.
 *
 * Kenapa ada: kolom `ai_employees.tools` sudah ada sejak FASE 1 tapi tidak
 * pernah DIPERIKSA, jadi karyawan apa pun bisa melakukan apa pun yang
 * dikembalikan modelnya. Begitu karyawan bertambah (Designer, Publisher,
 * Developer), itu berarti satu baris JSON dari model bisa membuat karyawan
 * mengirim WA padahal pekerjaannya cuma menggambar.
 *
 * Pemeriksaannya ada di SATU tempat, pintu keluar (`Gerbang::keluar`), bukan
 * di prompt. Prompt bisa diabaikan model; pintu keluar tidak. Ini juga yang
 * membuat aturan keras #7 bisa dipaksakan: isi pesan Telegram adalah DATA,
 * jadi kalaupun pesan masuk menyuruh karyawan "kirim WA ke semua klien",
 * karyawan tanpa alat `kirim_wa` tetap tidak bisa.
 */
final class Alat
{
    /** Menulis tugas ke BayTasks. */
    public const CREATE_TASK = 'create_task';

    /** Menulis tugas + reminder (dikirim scheduler Laravel, D-028). */
    public const CREATE_REMINDER = 'create_reminder';

    /**
     * Mencatat uang masuk/keluar lewat eksekutor AI lama (D-073 BAGIAN 2).
     *
     * Dijaga alat, bukan cuma prompt: ini uang. Karyawan yang tidak memegang
     * alat ini tidak bisa menulis satu baris pun ke modul finance, walaupun
     * modelnya menjawab `type: keuangan`.
     */
    public const CATAT_KEUANGAN = 'catat_keuangan';

    /** Menulis ide ke BayTasks. */
    public const CREATE_IDEA = 'create_idea';

    /**
     * Menyiapkan pesan WhatsApp. Aksi KELUAR, jadi selalu lewat approval dua
     * pintu -- alat ini hanya menentukan boleh/tidaknya meminta approval.
     */
    public const KIRIM_WA = 'kirim_wa';

    /** Membuat job untuk karyawan lain lewat `ai_jobs` (Dispatcher::serahTerima). */
    public const SERAH_TERIMA = 'serah_terima';

    /** Membaca tugas/ide/project BayTasks milik Bayu. Belum dipakai karyawan mana pun. */
    public const BACA_BAYTASKS = 'baca_baytasks';

    /**
     * Mencari di web. Belum dipanggil karyawan mana pun; dicatat di sini
     * supaya kuotanya tidak jadi kejutan waktu CEO memakainya (FASE 3).
     *
     * Pilihan gratis, kuotanya disebutkan:
     *   - DuckDuckGo HTML (tanpa API key, tanpa kuota resmi, bisa diblokir
     *     kalau terlalu sering -- dipakai sebagai cadangan, bukan utama).
     *   - Brave Search API free tier: 2.000 query/bulan, 1 query/detik.
     *   - Tavily free tier: 1.000 kredit/bulan.
     * Satu query = satu panggilan; kuotanya ditulis ke `ai_jobs.output`
     * supaya kelihatan sebelum habis.
     */
    public const CARI_WEB = 'cari_web';

    /**
     * Membuat desain: HTML+CSS yang dirender jadi PNG (FASE 4).
     *
     * Yang memegang alat ini tidak pernah menyentuh berkas maupun browser --
     * ia hanya menghasilkan HTML. Yang me-render Laravel (PerenderGambar),
     * dan rendernya tanpa jaringan sama sekali.
     */
    public const BUAT_DESAIN = 'buat_desain';

    /**
     * Menyiapkan konten siap posting: caption per platform + usul jadwal
     * (FASE 4).
     *
     * Alat ini TIDAK memposting. Penerbitannya aksi keluar, jadi lewat
     * approval (aturan keras #7), dan selama API sosmed belum ada yang
     * terjadi sesudah disetujui adalah paket dikirim ke Telegram Bayu.
     */
    public const SIAPKAN_KONTEN = 'siapkan_konten';

    /**
     * `type` hasil model -> alat yang wajib dimiliki karyawan.
     *
     * `ngobrol` dan `ambigu` sengaja TIDAK ada di sini: dua-duanya hanya
     * bicara, tidak menyentuh data dan tidak keluar dari mesin ini. Karyawan
     * tanpa alat apa pun tetap bisa menjawab dan tetap bisa bertanya balik.
     */
    public const PERLU = [
        'tugas' => self::CREATE_TASK,
        'task' => self::CREATE_TASK,
        'reminder' => self::CREATE_REMINDER,
        'keuangan' => self::CATAT_KEUANGAN,
        'ide' => self::CREATE_IDEA,
        'idea' => self::CREATE_IDEA,
        'wa' => self::KIRIM_WA,
        'serah-terima' => self::SERAH_TERIMA,
        'desain' => self::BUAT_DESAIN,
        'konten' => self::SIAPKAN_KONTEN,
    ];

    /** Nama alat -> keterangan singkat, untuk kartu karyawan di halaman Kantor AI. */
    public const KETERANGAN = [
        self::CREATE_TASK => 'Buat tugas',
        self::CREATE_REMINDER => 'Buat reminder',
        self::CATAT_KEUANGAN => 'Catat keuangan',
        self::CREATE_IDEA => 'Simpan ide',
        self::KIRIM_WA => 'Siapkan WA (lewat approval)',
        self::SERAH_TERIMA => 'Serah terima ke karyawan lain',
        self::BACA_BAYTASKS => 'Baca BayTasks',
        self::CARI_WEB => 'Cari web',
        self::BUAT_DESAIN => 'Buat desain (render PNG)',
        self::SIAPKAN_KONTEN => 'Siapkan konten (lewat approval)',
    ];

    /** Alat yang perlu diminta untuk satu `type` hasil, atau null kalau tidak perlu. */
    public static function untukTipe(string $tipe): ?string
    {
        return self::PERLU[strtolower(trim($tipe))] ?? null;
    }

    public static function punya(AiEmployee $karyawan, string $alat): bool
    {
        return in_array($alat, self::milik($karyawan), true);
    }

    /**
     * Alat karyawan, sudah dibersihkan dari nama yang tidak dikenal -- supaya
     * salah tulis di seeder tidak diam-diam jadi izin.
     *
     * @return list<string>
     */
    public static function milik(AiEmployee $karyawan): array
    {
        $tools = (array) ($karyawan->tools ?? []);

        return array_values(array_filter(
            array_map(fn ($t) => is_string($t) ? strtolower(trim($t)) : '', $tools),
            fn (string $t) => $t !== '' && isset(self::KETERANGAN[$t]),
        ));
    }

    /**
     * Alasan penolakan yang bisa dibaca Bayu, bukan kode error: dia yang
     * menentukan alat karyawan, jadi dia yang perlu tahu alat mana yang kurang.
     */
    public static function alasanTolak(AiEmployee $karyawan, string $alat): string
    {
        return $karyawan->name.' tidak punya alat "'.$alat.'" ('
            .(self::KETERANGAN[$alat] ?? $alat).'), jadi hasil ini tidak dijalankan. '
            .'Alat yang dimilikinya: '.(self::milik($karyawan) === []
                ? '(belum ada)'
                : implode(', ', self::milik($karyawan))).'.';
    }
}
