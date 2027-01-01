<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class MuseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'muse_test', 'database.connections.muse_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ], 'cache.default' => 'array']);
        DB::statement('CREATE TABLE projects (id integer primary key, user_id integer, name text)');
        DB::statement('CREATE TABLE boards (id integer primary key, project_id integer, name text)');
        DB::statement('CREATE TABLE tasks (id integer primary key, board_id integer, user_id integer,
            title text, description text, column_key text, priority text, recurring text, position integer,
            due_at text, completed_at text, reminded integer, tags text, created_at text, updated_at text)');
        (require database_path('migrations/2026_12_31_000001_add_muse_access.php'))->up();
        (require database_path('migrations/2026_12_31_000002_add_muse_workflow.php'))->up();
        DB::statement("INSERT INTO projects VALUES (1,7,'UNIMUS'),(2,7,'P4')");
        DB::statement("INSERT INTO boards VALUES (1,1,'A'),(2,2,'B'),(3,2,'UNIMUS')");
        DB::statement("INSERT INTO tasks (id,board_id,title,column_key,assignee,tags) VALUES
            (1,1,'One','todo','clover',null),(2,2,'Two','todo',null,'[\"UNIMUS\"]'),
            (3,2,'UNIMUS','todo',null,'[\"UNIMUS-other\"]'),(4,3,'Four','todo',null,null)");
    }

    private function issue(string $owner): string
    {
        if ($owner === 'bayu') {
            $this->flushHeaders();
            $this->withHeaders(['Cf-Access-Authenticated-User-Email' => 'bayuk2020@gmail.com']);

            return '';
        }
        $this->assertSame(0, Artisan::call('muse:token', ['action' => 'create', 'owner' => $owner]));
        $secret = trim(Artisan::output());
        $this->withToken($secret);

        return $secret;
    }

    public function test_owner_gate_and_real_verification(): void
    {
        $url = '/api/v1/tasks/1';
        $this->issue('clover');
        $this->getJson('/api/v1/office')->assertOk();
        $this->patchJson($url, ['status' => 'awaiting_approval'])->assertUnprocessable();
        $request = $this->patchJson($url, ['status' => 'awaiting_approval', 'result' => 'OK',
            'evidence' => 'https://example.org/proof'])->assertOk()->json('work.request_id');
        $this->patchJson($url, ['status' => 'review'])->assertConflict();
        $this->patchJson($url, ['result' => 'swap'])->assertConflict();
        $this->patchJson('/api/tasks/1', ['column_key' => 'done'])->assertForbidden();
        $this->flushHeaders();
        $this->patchJson('/api/tasks/1', ['column_key' => 'done'])->assertConflict();
        $decision = ['decision' => 'approve', 'request_id' => $request];
        $this->issue('han');
        $this->postJson("$url/decision", $decision)->assertForbidden();
        $this->postJson("$url/verify")->assertConflict();
        $this->patchJson($url, ['assignee' => 'han'])->assertConflict();
        $this->issue('bayu');
        $this->getJson('/api/v1/owner/office')->assertOk()->assertJsonCount(8, 'team')
            ->assertJsonPath('dispatch', 'integration_required')->assertJsonPath('team.7.last_used_at', null);
        $this->postJson('/api/v1/owner/tasks/1/decision', $decision)->assertOk()->assertJsonPath('status', 'review');
        $this->postJson('/api/v1/owner/tasks/1/decision', $decision)->assertConflict();
        $this->issue('clover');
        $this->patchJson($url, ['result' => 'second'])->assertOk();
        $this->issue('rinne');
        $this->postJson("$url/verify")->assertConflict();
        $this->issue('clover');
        $decision['request_id'] = $this->patchJson($url, ['status' => 'awaiting_approval'])->assertOk()->json('work.request_id');
        $this->issue('bayu');
        $this->postJson('/api/v1/owner/tasks/1/decision', $decision)->assertOk();
        $this->issue('rinne');
        $this->postJson("$url/verify")->assertOk()->assertJsonPath('status', 'done');
        $this->assertDatabaseHas('muse_task_audits', ['actor' => 'rinne', 'action' => 'verify']);
    }

    public function test_private_and_ambiguous_markers(): void
    {
        DB::table('tasks')->where('id', 2)->update(['tags' => '["PRIBADI","UNIMUS"]']);
        $this->issue('edith');
        $this->getJson('/api/v1/tasks/2')->assertOk();
        $this->issue('rihwa');
        $this->getJson('/api/v1/tasks/2')->assertNotFound();
        $this->getJson('/api/v1/tasks/4')->assertNotFound();
        $this->issue('bayu');
        $this->getJson('/api/v1/owner/tasks/2')->assertJsonPath('context', 'Konflik');
        $this->flushHeaders();
        $this->getJson('/api/v1/owner/office')->assertUnauthorized();
    }

    public function test_end_to_end_muse_trial_without_dispatch(): void
    {
        $this->issue('han');
        $url = '/api/v1/tasks';
        $task = $this->postJson($url, [
            'board_id' => 2, 'title' => 'Trial', 'context' => 'KABYRA', 'assignee' => 'clover',
            'criteria' => 'Review the link', 'priority' => 'high', 'deadline' => now()->subHour()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('context', 'KABYRA')->json('id');
        $this->issue('clover');
        $this->patchJson("$url/$task", ['status' => 'review'])->assertOk();
        $this->patchJson("$url/$task", ['evidence' => 'http://example.org'])->assertUnprocessable();
        $this->issue('han');
        $this->postJson("$url/$task/verify")->assertConflict();
        $this->issue('bayu');
        $this->getJson('/api/v1/owner/office')->assertJsonPath('tasks.0.overdue', true)
            ->assertJsonPath('tasks.0.assignee', 'clover')->assertJsonPath('tasks.0.board', 'B');
        $this->issue('clover');
        $this->patchJson("$url/$task", ['result' => 'Submitted', 'evidence' => 'https://example.org/report'])->assertOk();
        $this->issue('han');
        $this->postJson("$url/$task/verify")->assertOk();
        $this->issue('bayu');
        $this->getJson('/api/v1/owner/office')->assertJsonPath('tasks.0.finished_this_week', true)
            ->assertJsonPath('tasks.0.overdue', false);
        $this->getJson("/api/v1/owner/tasks/$task")->assertJsonCount(4, 'audit');
    }

    public function test_auth_and_revocation(): void
    {
        $url = '/api/v1/tasks';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken('bad')->getJson($url)->assertUnauthorized();
        $secret = $this->issue('han');
        $this->assertSame(hash('sha256', $secret), ApiToken::first()->token_hash);
        $this->getJson($url)->assertOk();
        $this->assertNotNull(ApiToken::first()->last_used_at);
        Artisan::call('muse:token', ['action' => 'revoke', 'owner' => 'han']);
        $this->getJson($url)->assertUnauthorized();
        $this->issue('clover');
        $this->travel(31)->days();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_pic_and_assignment_and_audit(): void
    {
        $url = '/api/v1/tasks';
        $this->issue('han');
        $this->postJson($url, ['board_id' => 2, 'title' => 'New', 'assignee' => 'rinne',
            'deadline' => now()->subDay()->toIso8601String()])->assertCreated();
        $this->assertDatabaseHas('tasks', ['id' => 5, 'user_id' => 7]);
        $this->getJson($url.'?board=2&assignee=rinne&status=todo&overdue=true')->assertJsonPath('total', 1);
        $this->patchJson("$url/1", ['assignee' => 'han', 'status' => 'done'])->assertConflict();
        $this->patchJson("$url/1", ['assignee' => 'rinne'])->assertOk();
        $this->issue('clover');
        ApiToken::where('owner', 'clover')->update(['scope' => json_encode(['tasks:create', 'tasks:assign', 'tasks:write'])]);
        $this->postJson($url, ['title' => 'No', 'board_id' => 1])->assertForbidden();
        $this->patchJson("$url/1", ['assignee' => 'clover'])->assertForbidden();
        $this->patchJson("$url/1", ['status' => 'done'])->assertForbidden();
        $this->issue('rinne');
        $this->patchJson("$url/1", ['status' => 'done', 'deadline' => null])->assertStatus(409);
        $this->patchJson("$url/1", ['status' => 'blocked', 'deadline' => null])->assertOk();
        $this->assertDatabaseCount('muse_task_audits', 3);
        $this->assertDatabaseHas('muse_task_audits', ['task_id' => 1, 'actor' => 'rinne']);
    }

    public function test_edith_has_full_secretary_access(): void
    {
        $this->issue('edith');
        $url = '/api/v1/tasks';
        $this->getJson($url)->assertJsonPath('total', 4);
        $this->getJson('/api/v1/boards')->assertJsonCount(3);
        foreach ([1, 2, 3, 4] as $id) {
            $this->postJson("$url/$id/comments", ['body' => 'OK'])->assertCreated();
            $this->getJson("$url/$id")->assertJsonPath('comments.0.author', 'edith');
        }
        $this->assertDatabaseCount('muse_task_audits', 4);
    }

    public function test_token_limits_and_legacy_routes(): void
    {
        $this->postJson('/api/telegram/webhook', [])->assertOk()->assertJsonPath('status', 'success');
        DB::statement('ALTER TABLE boards ADD position integer DEFAULT 0');
        $this->getJson('/api/boards')->assertOk()->assertJsonCount(3);
        $this->issue('rihwa');
        $this->getJson('/api/kantor-ai/jobs')->assertNotFound();
        $this->getJson('/api/n8n/employees')->assertNotFound();
        $this->postJson('/api/n8n/jobs')->assertNotFound();
        foreach (['tasks', 'boards', 'finance/accounts', 'kantor-ai/ide'] as $path) {
            $this->getJson('/api/'.$path)->assertForbidden();
        }
        $this->postJson('/api/telegram/webhook', [])->assertForbidden();
        $this->getJson('/api/v1/boards')->assertOk();
        for ($i = 1; $i < 60; $i++) {
            RateLimiter::hit('muse:1');
        }
        $this->getJson('/api/v1/boards')->assertStatus(429);
        $this->issue('rihwa');
        $this->getJson('/api/v1/boards')->assertOk();
    }

    public function test_failed_audit_rolls_back_the_task(): void
    {
        $this->issue('clover');
        DB::statement("CREATE TRIGGER reject_audit BEFORE INSERT ON muse_task_audits
            BEGIN SELECT RAISE(ABORT, 'audit unavailable'); END");
        $this->patchJson('/api/v1/tasks/1', ['status' => 'review'])->assertStatus(500);
        $this->assertDatabaseHas('tasks', ['id' => 1, 'column_key' => 'todo']);
    }

    public function test_scope_ceiling_and_stored_restrictions(): void
    {
        foreach (ApiToken::OWNERS as $owner) {
            $permissions = ApiToken::permissions($owner);
            $this->assertSame(in_array($owner, ['han', 'yurneth', 'edith', 'rihwa']), in_array('finance:read', $permissions));
            $this->assertSame(in_array($owner, ['han', 'yurneth', 'edith']), in_array('admin', $permissions));
        }
        $this->issue('han');
        ApiToken::where('owner', 'han')->update(['scope' => '[]']);
        $this->getJson('/api/v1/tasks')->assertForbidden();
        $this->postJson('/api/v1/tasks', ['board_id' => 1, 'title' => 'No'])->assertForbidden();
    }
}
