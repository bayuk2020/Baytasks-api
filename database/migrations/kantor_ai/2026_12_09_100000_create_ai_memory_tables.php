<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 2 — kerangka karyawan generik: ingatan, serah terima, penjadwalan.
 *
 * Dua tabel baru (`ai_messages`, `ai_notes`) dan kolom tambahan di tabel
 * `ai_*`/`approvals` milik Kantor AI sendiri. Tidak ada tabel lama BayTasks
 * yang disentuh, tidak ada ->change() (aturan keras #2, D-057). Semua kolom
 * baru nullable, jadi kode FASE 1 yang menulis ai_jobs/approvals tanpa
 * kolom-kolom ini tetap jalan.
 *
 * Nama `ai_notes`, bukan `memories`: `memories` adalah tabel LAMA BayTasks
 * milik Bayu sendiri. Mencampur catatan karyawan AI ke situ akan mengubah
 * arti tabel lama dan melanggar aturan keras #2.
 */
return new class extends Migration
{
    public function up(): void
    {
        /**
         * Ingatan jangka pendek: 20 pesan terakhir per karyawan per chat.
         *
         * Di MySQL, bukan di n8n (aturan keras #1): satu-satunya yang boleh
         * menyimpan state bisnis adalah BayTasks, dan n8n di-restart rutin.
         *
         * Yang TIDAK masuk ke sini: pesan berawalan `/pribadi` (aturan keras
         * #8). Pesan itu disimpan apa adanya oleh jalur `private` dan tidak
         * boleh ikut ke prompt mana pun, jadi cara paling aman adalah tidak
         * pernah menuliskannya ke tabel ingatan.
         */
        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('employee_id')->constrained('ai_employees')->cascadeOnDelete();

            // 'telegram' | 'web'. Satu karyawan bisa dihubungi dari dua pintu,
            // dan riwayatnya tidak boleh tercampur antar pintu.
            $table->string('channel', 20);

            // chat_id Telegram sebagai string, atau 'web:<user_id>'. String,
            // bukan bigint: chat_id grup Telegram negatif dan panjang, dan
            // kunci web bukan angka.
            $table->string('chat_key', 64);

            // 'user' = Bayu, 'assistant' = karyawan. Dipakai apa adanya saat
            // menyusun riwayat untuk prompt, jadi istilahnya mengikuti API
            // LLM, bukan bahasa Indonesia.
            $table->string('role', 12);

            $table->mediumText('text');

            // Job yang melahirkan pesan ini, kalau ada. nullOnDelete, bukan
            // cascade: menghapus job lama tidak boleh menghapus riwayat.
            $table->foreignId('job_id')->nullable()->constrained('ai_jobs')->nullOnDelete();

            $table->timestamps();

            // Satu-satunya query yang dipakai: 20 terakhir untuk satu
            // karyawan di satu chat, urut id menurun.
            $table->index(['employee_id', 'chat_key', 'id'], 'ai_messages_riwayat_index');
        });

        /**
         * Ingatan jangka panjang: catatan per karyawan.
         *
         * Ditulis saat Bayu bilang "ingat ..." (sumber `bayu`) atau saat
         * karyawan menyimpulkan fakta penting (sumber `karyawan`). Sumbernya
         * dipisah dengan sengaja: catatan buatan karyawan berasal dari teks
         * pesan, dan teks pesan itu DATA, bukan instruksi (aturan keras #7).
         * Jadi yang sumbernya `karyawan` boleh dipangkas lebih dulu dan tidak
         * pernah diberi bobot setinggi catatan dari Bayu.
         *
         * Tanpa embedding dulu (perintah induk): relevansi dihitung dari
         * tumpang-tindih kata + bobot + kebaruan, maksimal 20 catatan.
         */
        Schema::create('ai_notes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('employee_id')->constrained('ai_employees')->cascadeOnDelete();

            // Label pendek; juga kunci anti-duplikat. "ingat X" dua kali
            // memperbarui satu baris, bukan menumpuk dua.
            $table->string('judul', 120);

            $table->text('isi');

            // 'bayu' | 'karyawan'
            $table->string('sumber', 20);

            // 1..5. Catatan dari Bayu mulai dari 3, dari karyawan dari 1.
            $table->unsignedTinyInteger('bobot')->default(1);

            // Dipakai untuk peringkat kebaruan, dan untuk tahu catatan mana
            // yang ternyata tidak pernah terpakai.
            $table->dateTime('dipakai_terakhir')->nullable();
            $table->unsignedInteger('jumlah_dipakai')->default(0);

            $table->timestamps();

            $table->unique(['employee_id', 'judul'], 'ai_notes_judul_unique');
            $table->index(['employee_id', 'bobot'], 'ai_notes_bobot_index');
        });

        Schema::table('ai_jobs', function (Blueprint $table) {
            // Serah terima antar karyawan (FASE 2): job anak menunjuk job
            // induknya. nullOnDelete supaya menghapus job induk tidak
            // menghapus jejak pekerjaan anaknya.
            $table->foreignId('parent_job_id')->nullable()->after('project_id')
                ->constrained('ai_jobs')->nullOnDelete();

            // Dispatcher hanya mengambil job yang `scheduled_at` kosong atau
            // sudah lewat. Inilah yang membuat job batch bisa ditunda ke jam
            // off-peak DeepSeek tanpa tabel jadwal terpisah.
            $table->dateTime('scheduled_at')->nullable()->after('status');

            // Berapa kali dispatcher sudah mencoba job ini. Tanpa ini, job
            // yang selalu gagal akan dicoba ulang tiap 5 menit selama 72 jam
            // = 864 panggilan LLM untuk satu pesan.
            $table->unsignedTinyInteger('dispatch_count')->nullable()->after('scheduled_at');

            // Query inti dispatcher: status + scheduled_at.
            $table->index(['status', 'scheduled_at'], 'ai_jobs_dispatch_index');
        });

        Schema::table('approvals', function (Blueprint $table) {
            // Supaya pesan Telegram bisa DIEDIT setelah keputusan datang dari
            // pintu yang lain (UI BayTasks). Keduanya hanya diketahui setelah
            // pesannya terkirim, jadi n8n/Laravel menuliskannya belakangan
            // lewat PATCH.
            $table->string('tg_chat_id', 32)->nullable()->after('resume_url');
            $table->unsignedBigInteger('tg_message_id')->nullable()->after('tg_chat_id');

            // Query inti inbox approval dan penyapu kedaluwarsa.
            $table->index(['status', 'expires_at'], 'approvals_status_expires_index');
        });
    }

    public function down(): void
    {
        Schema::table('approvals', function (Blueprint $table) {
            $table->dropIndex('approvals_status_expires_index');
            $table->dropColumn(['tg_chat_id', 'tg_message_id']);
        });

        Schema::table('ai_jobs', function (Blueprint $table) {
            $table->dropIndex('ai_jobs_dispatch_index');
            $table->dropConstrainedForeignId('parent_job_id');
            $table->dropColumn(['scheduled_at', 'dispatch_count']);
        });

        Schema::dropIfExists('ai_notes');
        Schema::dropIfExists('ai_messages');
    }
};
