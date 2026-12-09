<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 3: tujuan CEO dan langkah-langkahnya.
 *
 * Kenapa tabel sendiri, bukan `ai_jobs` saja: satu langkah rencana BUKAN satu
 * job yang siap jalan. Designer dan Publisher baru ada di FASE 4, jadi langkah
 * untuk mereka harus bisa MENUNGGU tanpa dianggap pekerjaan macet. Kalau
 * langkah ditulis sebagai `ai_jobs` berstatus `queued`, `Dispatcher::sapuJob`
 * akan menandainya `expired` setelah 72 jam -- rencana yang hilang sendiri.
 *
 * Pemisahan ini juga yang membuat dua pagar di perintah induk bisa dipaksakan
 * di database, bukan cuma di prompt: maksimal 7 langkah per tujuan dan
 * maksimal 5 putaran per tujuan.
 *
 * Aditif seluruhnya: dua tabel baru, tidak ada ALTER pada tabel lama
 * (aturan keras #2).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_goals')) {
            Schema::create('ai_goals', function (Blueprint $table) {
                $table->id();

                // Pemilik tujuan: karyawan yang merencanakan, bukan yang
                // mengerjakan. Untuk FASE 3 selalu CEO.
                $table->foreignId('employee_id')->constrained('ai_employees')->cascadeOnDelete();

                // Kalimat Bayu, apa adanya. DATA, bukan perintah untuk LLM
                // (aturan keras #7) -- disimpan utuh supaya bisa diperiksa
                // ulang kalau rencananya salah arah.
                $table->text('tujuan');

                $table->string('status', 24)->default('baru');

                // Pagar putaran. Dibandingkan di SQL, jadi tidak ada cara
                // satu putaran keenam lolos karena model diminta ulang.
                $table->unsignedTinyInteger('putaran')->default(0);
                $table->unsignedTinyInteger('maks_putaran')->default(5);

                // Dari mana tujuannya datang: telegram, web, uji.
                $table->string('source', 32)->nullable();
                $table->string('chat_id', 64)->nullable();

                // Hasil penilaian CEO di putaran terakhir, dan alasan berhenti.
                $table->json('penilaian')->nullable();
                $table->text('error')->nullable();

                // Kapan putaran berikutnya boleh jalan. Dipakai untuk
                // menggeser perencanaan yang tidak mendesak ke jam off-peak
                // DeepSeek (harga setengah).
                $table->timestamp('scheduled_at')->nullable();
                $table->timestamp('selesai_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'scheduled_at'], 'ai_goals_dispatch_index');
                $table->index(['employee_id', 'status']);
            });
        }

        if (! Schema::hasTable('ai_goal_steps')) {
            Schema::create('ai_goal_steps', function (Blueprint $table) {
                $table->id();
                $table->foreignId('goal_id')->constrained('ai_goals')->cascadeOnDelete();

                // Karyawan yang akan mengerjakan. Nullable karena langkah
                // boleh ditulis untuk karyawan yang BELUM ada barisnya; yang
                // disimpan apa adanya adalah `untuk_code` di bawah, supaya
                // rencana CEO tidak hilang hanya karena FASE 4 belum jalan.
                $table->foreignId('employee_id')->nullable()->constrained('ai_employees')->nullOnDelete();
                $table->string('untuk_code', 64);

                $table->unsignedTinyInteger('urutan');
                $table->text('pesan');

                // menunggu  = belum bisa dikirim (karyawannya nonaktif/belum ada)
                // dikirim   = sudah jadi ai_jobs
                // selesai   = job-nya `done`
                // gagal     = job-nya `failed`/`expired`/`cancelled`
                // ditolak   = tidak pernah dikirim (kode karyawan tidak sah dll)
                $table->string('status', 16)->default('menunggu');
                $table->text('alasan')->nullable();

                // Job yang lahir dari langkah ini, kalau sudah dikirim.
                $table->foreignId('job_id')->nullable()->constrained('ai_jobs')->nullOnDelete();

                $table->timestamps();

                $table->index(['goal_id', 'urutan']);
                $table->index(['status', 'untuk_code'], 'ai_goal_steps_kirim_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_goal_steps');
        Schema::dropIfExists('ai_goals');
    }
};
