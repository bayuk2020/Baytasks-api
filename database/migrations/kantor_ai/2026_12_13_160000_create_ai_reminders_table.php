<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reminder agen (D-073 BAGIAN 3).
 *
 * TABEL BARU, bukan perubahan `reminders` lama. Dua alasan:
 *
 * 1. Aturan keras #2: tabel lama tidak boleh di-ALTER lewat migrasi.
 * 2. `reminders` lama ternyata tidak dipakai siapa pun untuk mengirim --
 *    `SendTaskReminders` membaca `tasks.due_at` + `tasks.reminded`, bukan
 *    tabel itu. Terukur 13 Des 2026: 5 baris di sana, semuanya `sent = 0`,
 *    yang paling tua jatuh tempo 8 Desember. Menumpang di tabel yang tidak
 *    pernah dibaca berarti mengulang kesalahan yang sama.
 *
 * Yang disimpan di sini hanya hal yang memang milik reminder agen: berapa
 * kali sudah diingatkan, kalimat terakhirnya (supaya ulangannya berbeda),
 * bot mana yang mengirim (D-073: reminder dikirim bot yang membuatnya), dan
 * kapan giliran berikutnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_reminders', function (Blueprint $table) {
            $table->id();

            // Tanpa foreign key ke `tasks`: menambah constraint berarti
            // menyentuh tabel lama, dan itu dilarang. Indeks sudah cukup.
            $table->unsignedBigInteger('task_id')->index();

            // Kode karyawan/bot yang membuatnya, mis. `sekretaris`. Reminder
            // dikirim lewat bot yang sama supaya Bayu tahu siapa yang bicara.
            $table->string('bot', 32)->default('sekretaris');
            $table->string('chat_id', 32)->nullable();

            $table->dateTime('kirim_ke')->index();
            $table->unsignedTinyInteger('sudah_diingatkan')->default(0);
            $table->unsignedBigInteger('message_id_terakhir')->nullable();
            $table->text('kalimat_terakhir')->nullable();

            // menunggu  = belum dikonfirmasi, masih akan diingatkan
            // selesai   = Bayu menekan "Sudah"
            // batal     = Bayu menekan "Batal"
            // menyerah  = 4 kali diingatkan tanpa jawaban; masuk rekap pagi
            $table->string('status', 16)->default('menunggu')->index();

            $table->dateTime('dijawab_pada')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_reminders');
    }
};
