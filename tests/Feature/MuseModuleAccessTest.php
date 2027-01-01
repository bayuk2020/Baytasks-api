<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MuseModuleAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'muse_test', 'database.connections.muse_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ], 'cache.default' => 'array']);
        DB::statement('CREATE TABLE projects (id integer primary key, user_id integer, name text)');
        DB::statement('CREATE TABLE boards (id integer primary key, project_id integer, name text, emoji text, position integer, created_at text, updated_at text)');
        DB::statement('CREATE TABLE tasks (id integer primary key, board_id integer, user_id integer,
            title text, description text, column_key text, priority text, recurring text, position integer,
            due_at text, completed_at text, reminded integer, tags text, created_at text, updated_at text)');
        DB::statement('CREATE TABLE finance_accounts (id text primary key, user_id integer, name text, type text,
            balance numeric, opening_balance numeric, icon text, color text, notes text, is_active integer,
            created_at text, updated_at text, deleted_at text)');
        (require database_path('migrations/2026_12_31_000001_add_muse_access.php'))->up();
        (require database_path('migrations/2026_12_31_000002_add_muse_workflow.php'))->up();
        (require database_path('migrations/2027_01_01_000001_expand_muse_module_access.php'))->up();
        DB::statement("INSERT INTO projects VALUES (1,7,'UNIMUS'),(2,7,'P4')");
        DB::statement("INSERT INTO boards (id,project_id,name,position) VALUES (1,1,'A',1),(2,2,'B',2)");
        DB::statement("INSERT INTO tasks (id,board_id,title,column_key,assignee,tags) VALUES
            (1,1,'One','todo','clover',null),(2,2,'Two','todo',null,'[\"KABYRA\"]')");
    }

    private function issue(string $owner): void
    {
        $this->assertSame(0, Artisan::call('muse:token', ['action' => 'create', 'owner' => $owner]));
        $this->withToken(trim(Artisan::output()));
    }

    public function test_catalog_office_comment_and_jobdesk_modules(): void
    {
        $this->issue('han');
        $this->getJson('/api/v1/modules')->assertOk()->assertJsonPath('owner', 'han');
        $this->getJson('/api/v1/office')->assertOk()->assertJsonCount(2, 'tasks');
        $this->postJson('/api/v1/tasks/1/comments', ['body' => 'Chief note'])->assertCreated();
        $this->patchJson('/api/v1/tasks/1', ['title' => 'One edited', 'priority' => 'high'])->assertOk()
            ->assertJsonPath('title', 'One edited');
        $this->getJson('/api/v1/modules/finance/accounts')->assertOk();

        $this->issue('clover');
        $this->getJson('/api/v1/office')->assertOk();
        $this->getJson('/api/v1/modules/test')->assertOk()->assertJsonPath('success', true);
        $this->getJson('/api/v1/modules/finance/accounts')->assertForbidden();
        $this->postJson('/api/v1/tasks/1/comments', ['body' => 'PIC note'])->assertCreated();

        $this->issue('rihwa');
        $this->postJson('/api/v1/modules/finance/accounts', [
            'name' => 'Test account', 'type' => 'cash', 'balance' => 1000,
        ])->assertOk();
        $this->assertDatabaseHas('finance_accounts', ['name' => 'Test account']);
        $this->assertDatabaseHas('muse_module_audits', ['actor' => 'rihwa', 'path' => 'finance/accounts']);

        $this->issue('edith');
        $this->getJson('/api/v1/office')->assertOk()->assertJsonCount(2, 'tasks');
        $this->getJson('/api/v1/modules/finance/accounts')->assertOk();
        $this->postJson('/api/v1/tasks', [
            'board_id' => 1, 'title' => 'UNIMUS task', 'context' => 'UNIMUS', 'assignee' => 'edith',
        ])->assertCreated()->assertJsonPath('assignee', 'edith');
    }
}
