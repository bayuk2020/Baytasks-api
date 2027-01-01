<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Support\MuseModuleAccess;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MuseModuleController extends Controller
{
    public function catalog(Request $request)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('modules:read');

        return response()->json([
            'owner' => $actor->owner,
            'permissions' => ApiToken::permissions($actor->owner),
            'modules' => MuseModuleAccess::catalog($actor->owner),
            'core' => [
                ['module' => 'office', 'path' => '/api/v1/office', 'read' => true, 'write' => false],
                ['module' => 'boards', 'path' => '/api/v1/boards', 'read' => true,
                    'write' => in_array($actor->owner, ['han', 'yurneth', 'edith'], true)],
                ['module' => 'tasks', 'path' => '/api/v1/tasks', 'read' => true, 'write' => true],
                ['module' => 'comments', 'path' => '/api/v1/tasks/{id}/comments', 'read' => true, 'write' => true],
            ],
        ]);
    }

    public function dispatch(Request $request, string $path, Kernel $kernel)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('modules:read');
        $path = trim($path, '/');
        abort_unless(MuseModuleAccess::allows($actor->owner, $path, $request->method()), 403);
        $this->guardTaskChild($actor, $path, $request);

        $server = $request->server->all();
        unset($server['HTTP_AUTHORIZATION'], $server['PHP_AUTH_USER'], $server['PHP_AUTH_PW']);
        $server['HTTP_ACCEPT'] = 'application/json';
        $server['REQUEST_URI'] = '/api/'.$path.($request->getQueryString() ? '?'.$request->getQueryString() : '');
        $inner = Request::create(
            '/api/'.$path,
            $request->method(),
            $request->query->all(),
            $request->cookies->all(),
            $request->allFiles(),
            $server,
            $request->getContent()
        );
        $inner->headers->remove('Authorization');
        $inner->headers->set('Accept', 'application/json');
        if ($request->isJson()) {
            $inner->headers->set('Content-Type', 'application/json');
            $inner->json()->replace($request->json()->all());
        }

        $response = $kernel->handle($inner);
        if (! in_array($request->method(), ['GET', 'HEAD'], true) && Schema::hasTable('muse_module_audits')) {
            DB::table('muse_module_audits')->insert([
                'actor' => $actor->owner,
                'token_id' => $actor->id,
                'method' => $request->method(),
                'path' => $path,
                'status' => $response->getStatusCode(),
                'payload_keys' => json_encode(array_keys($request->except(['file', 'cover', 'pdf'])), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }

        return $response;
    }

    private function guardTaskChild(ApiToken $actor, string $path, Request $request): void
    {
        if (in_array($actor->owner, ['han', 'yurneth', 'edith'], true)) {
            return;
        }
        $taskId = null;
        if (str_starts_with($path, 'subtasks') || str_starts_with($path, 'attachments')) {
            $taskId = $request->input('task_id');
            if (! $taskId && preg_match('#^(?:subtasks|attachments)/(\d+)#', $path, $match)) {
                $table = str_starts_with($path, 'subtasks') ? 'subtasks' : 'attachments';
                if (Schema::hasTable($table)) {
                    $taskId = DB::table($table)->where('id', $match[1])->value('task_id');
                }
            }
            abort_unless($taskId, 422);
        }
        if (! $taskId) {
            return;
        }
        $visible = app(MuseController::class)->visibleTaskIds($actor);
        abort_unless(in_array((int) $taskId, $visible, true), 404);
    }
}
