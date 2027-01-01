<?php

use App\Models\ApiToken;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('muse_module_audits')) {
            Schema::create('muse_module_audits', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('token_id')->index();
                $t->string('actor', 32)->index();
                $t->string('method', 10);
                $t->string('path', 255);
                $t->unsignedSmallInteger('status');
                $t->json('payload_keys');
                $t->dateTime('created_at');
            });
        }
        foreach (ApiToken::OWNERS as $owner) {
            DB::table('api_tokens')->where('owner', $owner)->update([
                'scope' => json_encode(ApiToken::permissions($owner), JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('muse_module_audits');
    }
};
