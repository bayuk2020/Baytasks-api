<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('owner', 32)->index();
            $t->char('token_hash', 64)->unique();
            $t->json('scope');
            $t->dateTime('last_used_at')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::table('tasks', function (Blueprint $t) {
            $t->string('assignee', 32)->nullable()->index();
        });
        Schema::create('muse_task_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->string('author', 32);
            $t->text('body');
            $t->dateTime('created_at');
        });
        Schema::create('muse_task_audits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->index();
            $t->unsignedBigInteger('token_id');
            $t->string('actor', 32);
            $t->string('action', 32);
            $t->json('changes');
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('muse_task_audits');
        Schema::dropIfExists('muse_task_comments');
        Schema::table('tasks', fn (Blueprint $t) => $t->dropColumn('assignee'));
        Schema::dropIfExists('api_tokens');
    }
};
