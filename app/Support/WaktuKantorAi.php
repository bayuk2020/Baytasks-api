<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonTimeZone;
use InvalidArgumentException;

/**
 * Terjemahan waktu antara n8n dan BayTasks untuk route /api/n8n/*.
 *
 * Dua bentuk berdampingan di sini, dan itu disengaja:
 *   - MASUK/KELUAR lewat API n8n: ISO-8601 dengan offset +07:00.
 *   - DI DATABASE: `datetime` MySQL tanpa zona, mengikuti seluruh tabel lama.
 *
 * Catatan: endpoint lama BayTasks mengirim waktu ke frontend sebagai epoch
 * milliseconds (`strtotime($x) * 1000`). Route n8n TIDAK mengikuti pola itu --
 * n8n dan hasil eval memakai ISO-8601. Jadi jangan menyalin pola epoch ke sini,
 * dan jangan menyalin ISO ke endpoint web yang lama.
 */
class WaktuKantorAi
{
    public const ZONA = 'Asia/Jakarta';

    /** MON..SUN ke nomor hari ISO (Senin = 1). */
    private const HARI = [
        'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4,
        'FRI' => 5, 'SAT' => 6, 'SUN' => 7,
    ];

    /**
     * Baca `due_at` dari n8n. Tiga bentuk diterima, mengikuti eval/README.md:
     *   "2026-12-08"           -> tanggal saja, jamnya jadi 00:00 WIB
     *   "2026-12-08T09:00"     -> tanpa offset, DIANGGAP WIB
     *   "2026-12-08T09:00+07:00" -> dengan offset, dihormati lalu dikonversi ke WIB
     *
     * Kosong atau null -> null (tidak ada tenggat).
     */
    public static function parse(?string $input): ?Carbon
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        $input = trim($input);

        try {
            // Bentuk tanpa zona dibaca LANGSUNG sebagai WIB. Tanpa ini Carbon
            // memakai zona aplikasi (config('app.timezone'), biasanya UTC) dan
            // "besok jam 9" akan tersimpan tujuh jam melenceng.
            $punyaZona = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $input);

            $waktu = $punyaZona
                ? Carbon::parse($input)->setTimezone(self::ZONA)
                : Carbon::parse($input, self::ZONA);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException("Format waktu tidak dikenali: {$input}");
        }

        return $waktu;
    }

    /**
     * Bentuk untuk DISIMPAN ke kolom `datetime` MySQL: "Y-m-d H:i:s" dalam WIB,
     * tanpa penanda zona -- sama dengan cara seluruh tabel lama menyimpannya.
     */
    public static function untukDatabase(?Carbon $waktu): ?string
    {
        return $waktu?->copy()->setTimezone(self::ZONA)->format('Y-m-d H:i:s');
    }

    /**
     * Bentuk untuk DIKIRIM ke n8n: ISO-8601 dengan offset +07:00.
     * Menerima Carbon, string dari database, atau null.
     */
    public static function iso(Carbon|string|null $waktu): ?string
    {
        if ($waktu === null || $waktu === '') {
            return null;
        }

        $carbon = $waktu instanceof Carbon
            ? $waktu->copy()
            // String dari database tidak punya zona, dan isinya WIB.
            : Carbon::parse($waktu, self::ZONA);

        return $carbon->setTimezone(self::ZONA)->toIso8601String();
    }

    /** Sekarang, dalam WIB. */
    public static function sekarang(): Carbon
    {
        return Carbon::now(self::ZONA);
    }

    /**
     * Pecah `recurrence` ala eval/README.md jadi bentuk yang dimengerti kolom
     * `tasks.recurring` yang sudah ada.
     *
     * RecurringTaskService hanya mengenal 'daily', 'weekly', 'monthly' secara
     * persis, dan regenerasinya memakai addDay/addWeek/addMonth -- jadi hari
     * dalam seminggu tidak perlu (dan tidak bisa) disimpan di kolom itu.
     * Caranya: `weekly:MON` jadi recurring='weekly' dengan `due_at` pertama
     * digeser ke hari Senin, lalu addWeek() membawa harinya sendiri. Lihat D-028.
     *
     * @return array{0: string, 1: int|null} [nilai untuk tasks.recurring, nomor hari ISO]
     */
    public static function recurrence(?string $recurrence): array
    {
        if ($recurrence === null || trim($recurrence) === '') {
            return ['none', null];
        }

        $raw = strtoupper(trim($recurrence));

        if ($raw === 'DAILY') {
            return ['daily', null];
        }

        if ($raw === 'MONTHLY') {
            return ['monthly', null];
        }

        if ($raw === 'WEEKLY') {
            return ['weekly', null];
        }

        if (preg_match('/^WEEKLY:([A-Z]{3})$/', $raw, $m) && isset(self::HARI[$m[1]])) {
            return ['weekly', self::HARI[$m[1]]];
        }

        // Bentuk yang belum didukung (mis. "yearly", "weekly:MON,THU") tidak
        // dipaksakan jadi 'none' diam-diam -- pemanggil harus tahu.
        throw new InvalidArgumentException("recurrence belum didukung: {$recurrence}");
    }

    /**
     * Geser `$due` ke hari yang diminta recurrence mingguan, tanpa mengubah
     * jamnya. Kalau sudah di hari yang benar, dibiarkan.
     */
    public static function geserKeHari(Carbon $due, ?int $isoDow): Carbon
    {
        if ($isoDow === null || $due->isoWeekday() === $isoDow) {
            return $due;
        }

        $hasil = $due->copy();

        // Maju, tidak pernah mundur: reminder yang digeser ke masa lalu tidak
        // akan pernah terkirim oleh SendTaskReminders.
        while ($hasil->isoWeekday() !== $isoDow) {
            $hasil->addDay();
        }

        return $hasil;
    }
}
