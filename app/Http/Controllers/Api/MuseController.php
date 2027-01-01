<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\Board;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MuseController extends Controller
{
    private const STATUS = 'in:backlog,todo,in_progress,review,blocked,awaiting_approval,done';

    private function marked(string $context)
    {
        $mysql = DB::getDriverName() === 'mysql';
        $projects = Board::whereHas('project', fn ($q) => $q->whereRaw(
            $mysql ? 'BINARY name = ?' : 'name = ?', [$context]
        ));

        return Task::where(fn ($q) => $q->whereIn('board_id', $projects->select('id'))
            ->orWhere(fn ($tags) => $tags->whereRaw('lower(json_type(tags)) = ?', ['array'])
                ->whereJsonContains('tags', $context)));
    }

    private function unimusTasks()
    {
        return $this->marked('UNIMUS')
            ->whereNotIn('id', $this->marked('PRIBADI')->select('id'))
            ->whereNotIn('id', $this->marked('KABYRA')->select('id'));
    }

    private function tasks(ApiToken $actor)
    {
        if (in_array($actor->owner, ['bayu', 'han', 'yurneth', 'edith'], true)) {
            return Task::query();
        }

        return Task::where(fn ($q) => $q->where('assignee', $actor->owner)
            ->orWhere(fn ($public) => $public
                ->whereNotIn('id', $this->marked('PRIBADI')->select('id'))
                ->where(fn ($known) => $known->whereIn('id', $this->marked('KABYRA')->select('id'))
                    ->orWhereIn('id', $this->marked('UNIMUS')->select('id')))));
    }

    public function visibleTaskIds(ApiToken $actor): array
    {
        return $this->tasks($actor)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function present(Task $task): array
    {
        return [
            'id' => $task->id, 'board_id' => $task->board_id,
            'title' => $task->title, 'description' => $task->description,
            'status' => $task->muse_status ?? $task->column_key, 'assignee' => $task->assignee,
            'priority' => $task->priority,
            'work' => $task->muse_work ?? (object) [],
            'context' => $this->context($task),
            'deadline' => $task->due_at?->toIso8601String(),
        ];
    }

    private function context(Task $task): string
    {
        $tags = is_array($task->tags) && array_is_list($task->tags) ? $task->tags : [];
        $markers = array_filter(['UNIMUS', 'KABYRA', 'PRIBADI'], fn ($name) => $task->board?->project?->name === $name || in_array($name, $tags, true));

        return count($markers) === 1 ? reset($markers) : (count($markers) ? 'Konflik' : 'Belum ditandai');
    }

    public function office(Request $request)
    {
        $request->attributes->get('muse')->demand('dashboard');
        $used = ApiToken::whereIn('owner', ApiToken::OWNERS)->groupBy('owner')
            ->selectRaw('owner, MAX(last_used_at) as last_seen')->pluck('last_seen', 'owner');
        $team = collect(ApiToken::OWNERS)->map(fn ($owner) => [
            'id' => $owner, 'last_used_at' => isset($used[$owner]) ? Carbon::parse($used[$owner])->toIso8601String() : null,
        ]);
        $now = now();
        $week = $now->copy()->timezone('Asia/Jakarta')->startOfWeek(Carbon::MONDAY);
        $tasks = $this->tasks($request->attributes->get('muse'))->with('board.project')->orderByDesc('id')->get()->map(function (Task $task) use ($now, $week) {
            $done = $task->column_key === 'done';

            return [
                'id' => $task->id, 'title' => $task->title, 'board' => $task->board?->name,
                'context' => $this->context($task), 'priority' => $task->priority,
                'status' => $task->muse_status ?? $task->column_key, 'assignee' => $task->assignee,
                'deadline' => $task->due_at?->toIso8601String(),
                'overdue' => ! $done && $task->due_at && $task->due_at->lt($now),
                'finished_this_week' => $done && $task->completed_at && $task->completed_at->between($week, $now),
                'managed' => $task->muse_status !== null,
            ];
        });

        return response()->json(['team' => $team, 'tasks' => $tasks, 'dispatch' => 'integration_required']);
    }

    public function decision(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('approval');
        $data = $request->validate(['decision' => 'required|string|in:approve,reject', 'request_id' => 'required|uuid']);

        return DB::transaction(function () use ($actor, $id, $data) {
            $task = Task::lockForUpdate()->findOrFail($id);
            $work = $task->muse_work;
            abort_unless($task->muse_status === 'awaiting_approval' && $work['request_id'] === $data['request_id'], 409);
            $before = $this->present($task);
            unset($work['request_id']);
            $work['decision'] = $data['decision'];
            $task->muse_work = $work;
            $task->column_key = $task->muse_status = $data['decision'] === 'approve' ? 'review' : 'in_progress';
            $task->saveQuietly();
            $after = $this->present($task);
            $this->audit($actor, $task, 'decision', compact('before', 'after'));

            return response()->json($after);
        });
    }

    public function verify(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('tasks:verify');

        return DB::transaction(function () use ($actor, $id) {
            $task = $this->tasks($actor)->lockForUpdate()->findOrFail($id);
            $work = $task->muse_work ?? [];
            abort_unless($task->muse_status === 'review' && $task->assignee && $task->assignee !== $actor->owner
                && ! empty($work['result']) && ! empty($work['evidence'])
                && ($work['decision'] ?? 'approve') === 'approve', 409);
            $before = $this->present($task);
            $task->muse_work = $work + ['verified_by' => $actor->owner];
            $task->column_key = $task->muse_status = 'done';
            $task->completed_at = now();
            $task->saveQuietly();
            $after = $this->present($task);
            $this->audit($actor, $task, 'verify', compact('before', 'after'));

            return response()->json($after);
        });
    }

    public function boards(Request $request)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('tasks:read');
        $boards = Board::query();
        if (! in_array($actor->owner, ['bayu', 'han', 'yurneth', 'edith'], true)) {
            $boards->whereIn('id', $this->tasks($actor)->select('board_id'));
        }

        return response()->json($boards->orderBy('id')->get(['id', 'name', 'project_id']));
    }

    public function index(Request $request)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('tasks:read');
        $filters = $request->validate([
            'board' => 'integer|min:1', 'status' => self::STATUS,
            'assignee' => ['string', Rule::in(ApiToken::OWNERS)],
            'overdue' => 'in:true,false,1,0', 'page' => 'integer|min:1',
        ]);
        $query = $this->tasks($actor)->with('board.project');
        if (isset($filters['status'])) {
            $query->whereRaw('COALESCE(muse_status, column_key) = ?', [$filters['status']]);
        }
        foreach (['board' => 'board_id', 'assignee' => 'assignee'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }
        if (isset($filters['overdue'])) {
            $now = now();
            if ($request->boolean('overdue')) {
                $query->where('column_key', '!=', 'done')->where('due_at', '<', $now);
            } else {
                $query->where(fn ($q) => $q->whereNull('due_at')->orWhere('due_at', '>=', $now)
                    ->orWhere('column_key', 'done'));
            }
        }

        return response()->json($query->orderBy('id')->paginate(50)->through(fn ($t) => $this->present($t)));
    }

    public function show(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('tasks:read');
        $task = $this->tasks($actor)->findOrFail($id);

        return response()->json($this->present($task) + [
            'audit' => in_array($actor->owner, ['bayu', 'han'], true) ? DB::table('muse_task_audits')->where('task_id', $id)
                ->orderByDesc('id')->get(['actor', 'created_at', 'action', 'changes']) : [],
            'comments' => DB::table('muse_task_comments')->where('task_id', $id)->orderBy('id')->get(),
        ]);
    }

    private function fields(Request $request, ApiToken $actor, bool $creating): array
    {
        $rules = [
            'status' => ['string', self::STATUS],
            'assignee' => ['nullable', 'string', Rule::in(ApiToken::OWNERS)],
            'deadline' => ['nullable', 'string', 'date'],
        ];
        if ($creating) {
            $rules += ['board_id' => 'required|integer|min:1', 'title' => 'required|string|max:255',
                'context' => 'string|in:UNIMUS,KABYRA,PRIBADI',
                'criteria' => 'string|max:5000', 'priority' => 'string|in:low,med,high,urgent',
                'description' => 'nullable|string|max:10000'];
        } else {
            $rules += ['result' => 'string|min:1|max:10000', 'evidence' => 'string|starts_with:https://|url:https|max:2000',
                'board_id' => 'integer|min:1', 'title' => 'string|max:255',
                'context' => 'string|in:UNIMUS,KABYRA,PRIBADI',
                'criteria' => 'string|max:5000', 'priority' => 'string|in:low,med,high,urgent',
                'description' => 'nullable|string|max:10000'];
        }
        abort_if(! $request->all() || array_diff(array_keys($request->all()), array_keys($rules)), 422);
        if ($request->exists('assignee')) {
            $actor->demand('tasks:assign');
        }

        return $request->validate($rules);
    }

    private function applyFields(Task $task, array $data): void
    {
        $work = $task->muse_work ?? [];
        $status = $data['status'] ?? $task->muse_status ?? $task->column_key;
        if (($work['decision'] ?? null) === 'approve' && array_diff_key($data, ['deadline' => true])) {
            $work['decision'] = 'resubmit';
        }
        abort_if($status === 'done', 409, 'Penyelesaian membutuhkan verifikasi.');
        if (array_key_exists('assignee', $data) && $data['assignee'] !== $task->assignee) {
            unset($work['result'], $work['evidence'], $work['verified_by']);
        }
        $work = array_replace($work, array_intersect_key($data, array_flip(['criteria', 'result', 'evidence'])));
        if ($status === 'awaiting_approval') {
            abort_unless($task->exists && ! array_key_exists('assignee', $data) && ! empty($work['result']) && ! empty($work['evidence']), 422);
            $work['request_id'] = (string) \Illuminate\Support\Str::uuid();
            unset($work['decision']);
        }
        foreach (['board_id', 'title', 'description', 'priority'] as $field) {
            if (array_key_exists($field, $data)) {
                $task->{$field} = $data[$field];
            }
        }
        if (isset($data['context'])) {
            $tags = array_values(array_diff(is_array($task->tags) ? $task->tags : [], ['UNIMUS', 'KABYRA', 'PRIBADI']));
            $tags[] = $data['context'];
            $task->tags = $tags;
        }
        $task->muse_work = $work;
        $task->muse_status = $status;
        if (array_key_exists('assignee', $data)) {
            $task->assignee = $data['assignee'];
        }
        if (isset($data['status'])) {
            $task->column_key = match ($status) {
                'blocked' => 'in_progress', 'awaiting_approval' => 'review', default => $status,
            };
            $task->completed_at = null;
        }
        if (array_key_exists('deadline', $data)) {
            $task->due_at = $data['deadline']
                ? Carbon::parse($data['deadline'])->setTimezone(config('app.timezone')) : null;
            if ($task->isDirty('due_at')) {
                $task->reminded = false;
            }
        }
        $task->saveQuietly();
        if (($data['assignee'] ?? null) === 'edith') {
            abort_unless($this->unimusTasks()->whereKey($task->id)->exists(), 422);
        }
    }

    private function audit(ApiToken $actor, Task $task, string $action, array $changes): void
    {
        DB::table('muse_task_audits')->insert([
            'actor' => $actor->owner, 'token_id' => $actor->id, 'task_id' => $task->id,
            'action' => $action, 'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function store(Request $request)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('tasks:create');
        $data = $this->fields($request, $actor, true);

        return DB::transaction(function () use ($actor, $data) {
            $board = Board::lockForUpdate()->findOrFail($data['board_id']);
            $task = new Task([
                'tags' => isset($data['context']) ? [$data['context']] : [],
                'priority' => $data['priority'] ?? 'med',
                'board_id' => $board->id, 'user_id' => $board->project()->firstOrFail()->user_id,
                'title' => $data['title'], 'description' => $data['description'] ?? null,
            ]);
            $this->applyFields($task, $data);
            abort_if(isset($data['context']) && $this->context($task) !== $data['context'], 422);
            $result = $this->present($task);
            $this->audit($actor, $task, 'create', $result);

            return response()->json($result, 201);
        });
    }

    public function update(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        $data = $this->fields($request, $actor, false);

        return DB::transaction(function () use ($actor, $data, $id) {
            $task = $this->tasks($actor)->lockForUpdate()->findOrFail($id);
            abort_if(in_array($task->muse_status, ['awaiting_approval', 'done'], true), 409);
            $manager = in_array($actor->owner, ['han', 'yurneth', 'edith'], true);
            $contentFields = array_intersect_key($data, array_flip(['board_id', 'title', 'description', 'priority', 'context', 'criteria']));
            if ($contentFields) {
                abort_unless($manager, 403);
            }
            if (array_diff_key($data, ['assignee' => true])) {
                $actor->demand('tasks:write');
                abort_unless($manager || $actor->owner === $task->assignee, 403);
                abort_if(array_key_exists('assignee', $data) && ! $manager, 422);
            }
            $before = $this->present($task);
            $this->applyFields($task, $data);
            $after = $this->present($task);
            $this->audit($actor, $task, 'update', compact('before', 'after'));

            return response()->json($after);
        });
    }

    public function storeBoard(Request $request)
    {
        $actor = $request->attributes->get('muse');
        abort_unless(in_array($actor->owner, ['han', 'yurneth', 'edith'], true), 403);
        $data = $request->validate(['project_id' => 'required|integer|min:1', 'name' => 'required|string|max:255']);
        $board = Board::create($data + ['position' => (int) Board::max('position') + 1]);

        return response()->json($board->only(['id', 'name', 'project_id']), 201);
    }

    public function updateBoard(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        abort_unless(in_array($actor->owner, ['han', 'yurneth', 'edith'], true), 403);
        $data = $request->validate(['name' => 'sometimes|string|max:255', 'position' => 'sometimes|integer|min:0']);
        abort_if(! $data, 422);
        $board = Board::findOrFail($id);
        $board->update($data);

        return response()->json($board->only(['id', 'name', 'project_id']));
    }

    public function destroyBoard(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        abort_unless(in_array($actor->owner, ['han', 'yurneth', 'edith'], true), 403);
        abort_if(Task::where('board_id', $id)->exists(), 409);
        Board::findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }

    public function comment(Request $request, int $id)
    {
        $actor = $request->attributes->get('muse');
        $actor->demand('tasks:comment');
        $body = $request->validate(['body' => 'required|string|max:5000'])['body'];

        return DB::transaction(function () use ($actor, $body, $id) {
            $task = $this->tasks($actor)->lockForUpdate()->findOrFail($id);
            $comment = ['task_id' => $id, 'author' => $actor->owner, 'body' => $body, 'created_at' => now()];
            $comment['id'] = DB::table('muse_task_comments')->insertGetId($comment);
            $this->audit($actor, $task, 'comment', $comment);

            return response()->json($comment, 201);
        });
    }
}
