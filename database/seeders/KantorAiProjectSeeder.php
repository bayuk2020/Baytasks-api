<?php

namespace Database\Seeders;

use App\Models\Project;
use Illuminate\Database\Seeder;

/**
 * Label project Kantor AI: P1-P9 ditambah UNIMUS, BISNIS, PRIBADI (D-013).
 * Definisi tiap kode ada di `eval/README.md` repo office-agent.
 *
 * Tabel `projects` SUDAH ADA dan sudah berisi satu baris ("Personal", id 1)
 * yang dipakai ketiga board Bayu. Seeder ini hanya MENAMBAH baris dan tidak
 * pernah menyentuh baris itu.
 *
 * Kodenya ditaruh di kolom `name` apa adanya karena tabel ini tidak punya
 * kolom `code`, dan menambahnya berarti ALTER yang dilarang D-026. Pencocokan
 * dari n8n jadi persis, tanpa parsing awalan -- lihat Project::byCode() dan D-030.
 *
 * Jalankan:
 *   php artisan db:seed --class=KantorAiProjectSeeder
 */
class KantorAiProjectSeeder extends Seeder
{
    /**
     * kode => [emoji, keterangan (hanya untuk pembaca berkas ini)]
     */
    private const PROJECTS = [
        'P1'      => ['robot',    'Kantor AI, BayTasks, branding sosmed'],
        'P2'      => ['briefcase', 'Web portfolio pribadi'],
        'P3'      => ['card',     'Payment Toko Cikal / Kabyra Store'],
        'P4'      => ['school',   'Website UNIMUS kelas atas (inisiatif pribadi)'],
        'P5'      => ['clapper',  'Remotion dan CapCut'],
        'P6'      => ['art',      'UI/UX dan klien luar negeri'],
        'P7'      => ['package',  'SaaS (kas RT-RW, inventaris, dan lainnya)'],
        'P8'      => ['graduate', 'Pendampingan skripsi'],
        'P9'      => ['link',     'Affiliate dan riset produk'],
        'UNIMUS'  => ['office',   'Tugas kantor yang ditugaskan'],
        'BISNIS'  => ['shirt',    'Usaha jersey/sablon'],
        'PRIBADI' => ['house',    'Urusan pribadi di luar project'],
    ];

    /**
     * Emoji ditulis sebagai codepoint, bukan karakter mentah, supaya berkas ini
     * tetap ASCII dan tidak rusak kalau editor atau terminal salah menebak
     * encoding -- masalah yang sudah kena di scripts/backup.ps1.
     */
    private const EMOJI = [
        'robot'     => "\u{1F916}",
        'briefcase' => "\u{1F4BC}",
        'card'      => "\u{1F4B3}",
        'school'    => "\u{1F3EB}",
        'clapper'   => "\u{1F3AC}",
        'art'       => "\u{1F3A8}",
        'package'   => "\u{1F4E6}",
        'graduate'  => "\u{1F393}",
        'link'      => "\u{1F517}",
        'office'    => "\u{1F3E2}",
        'shirt'     => "\u{1F455}",
        'house'     => "\u{1F3E0}",
    ];

    public function run(): void
    {
        $dibuat = 0;
        $dilewati = 0;

        foreach (self::PROJECTS as $code => [$emojiKey, $keterangan]) {
            // `projects.user_id` NOT NULL dengan FK ke users.id. Aplikasi ini
            // satu pengguna dan sudah memakai 1 sebagai default di beberapa
            // tempat (TaskController@store, RecurringTaskService).
            $project = Project::firstOrCreate(
                ['name' => $code],
                ['user_id' => 1, 'emoji' => self::EMOJI[$emojiKey]]
            );

            if ($project->wasRecentlyCreated) {
                $dibuat++;
                $this->command->info("  + {$code}  {$keterangan}");
            } else {
                $dilewati++;
                $this->command->line("  = {$code}  sudah ada (id {$project->id})");
            }
        }

        $this->command->info("Project: {$dibuat} dibuat, {$dilewati} dilewati.");
    }
}
