<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Bug;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use App\Services\CollaborationNotifications;
use App\Services\TaskRecurrence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @group Tasks
 *
 * Create and manage tasks within projects and task lists.
 *
 * @authenticated
 */
class TaskController extends Controller
{
    /**
     * List tasks
     *
     * Returns a paginated list of tasks (with project, list, creator, assignee, comments_count).
     *
     * @queryParam project_id integer Filter by project. Example: 1
     * @queryParam task_list_id integer Filter by task list. Example: 2
     * @queryParam status string Filter by status: todo, in_progress, review, completed. Example: in_progress
     * @queryParam priority string Filter by priority: low, medium, high, critical. Example: high
     * @queryParam assigned_to integer Filter by assignee user ID. Example: 3
     * @queryParam search string Search title/description. Example: homepage
     * @queryParam sort string Sort column: title, status, priority, due_date, created_at. Defaults to list position. Example: due_date
     * @queryParam direction string asc or desc (default asc). Example: asc
     * @queryParam per_page integer Results per page (default 15, max 500). Example: 15
     */
    public function index(Request $request)
    {
        // Comments are only needed on the detail view (show); the list just
        // carries a count.
        $query = Task::visibleTo($request->user())
            ->with(['project', 'taskList', 'creator', 'assignee'])
            ->withCount('comments');

        // Filter by project
        if ($request->has('project_id')) {
            $query->where('project_id', $request->project_id);
        }

        // Filter by task list
        if ($request->has('task_list_id')) {
            $query->where('task_list_id', $request->task_list_id);
        }

        if ($request->filled('column_name')) {
            $name = $request->validate(['column_name' => 'string|max:255'])['column_name'];
            $query->whereHas('taskList', fn ($list) => $list->whereRaw('LOWER(TRIM(name)) = LOWER(?)', [trim($name)]));
        }

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Filter by priority
        if ($request->has('priority')) {
            $query->where('priority', $request->priority);
        }

        // Filter by assigned user
        if ($request->has('assigned_to')) {
            $query->where('assigned_to', $request->assigned_to);
        }

        // Search
        if ($request->has('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('title', 'like', '%'.$request->search.'%')
                    ->orWhere('description', 'like', '%'.$request->search.'%');
            });
        }

        // Sorting. Without `sort`, fall back to `position` — the drag order the
        // user app's per-list views rely on. `position` is only meaningful within
        // one list, so cross-project views (admin) should pass an explicit sort.
        $validated = $request->validate([
            'sort' => 'nullable|in:title,status,priority,due_date,created_at',
            'direction' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:500',
        ]);

        $sort = $validated['sort'] ?? null;
        $direction = $validated['direction'] ?? 'asc';

        if ($sort === 'priority') {
            // Severity order, not alphabetical.
            $query->orderByRaw(
                "CASE priority WHEN 'low' THEN 1 WHEN 'medium' THEN 2 WHEN 'high' THEN 3 WHEN 'critical' THEN 4 END {$direction}"
            );
        } elseif ($sort === 'status') {
            // Workflow order, not alphabetical.
            $query->orderByRaw(
                "CASE status WHEN 'todo' THEN 1 WHEN 'in_progress' THEN 2 WHEN 'review' THEN 3 WHEN 'completed' THEN 4 END {$direction}"
            );
        } elseif ($sort === 'due_date') {
            // Tasks without a due date always go last, whichever direction.
            $query->orderByRaw('due_date IS NULL')->orderBy('due_date', $direction);
        } elseif ($sort) {
            $query->orderBy($sort, $direction);
        } else {
            $query->orderBy('position');
        }

        // Stable tie-breaker so paging never repeats or skips rows.
        $query->orderBy('id');

        $tasks = $query->paginate($validated['per_page'] ?? 15);

        return response()->json($tasks);
    }

    /**
     * Create a task
     *
     * The authenticated user is recorded as the creator.
     *
     * @bodyParam project_id integer required The project ID. Example: 1
     * @bodyParam task_list_id integer The task list (column) ID. Example: 2
     * @bodyParam title string required The task title. Example: Design the homepage
     * @bodyParam description string A longer description. Example: Hero, nav, and footer.
     * @bodyParam priority string One of: low, medium, high, critical. Example: high
     * @bodyParam status string One of: todo, in_progress, review, completed. Example: todo
     * @bodyParam assigned_to integer User ID to assign. Example: 3
     * @bodyParam start_date date Start date/time. Example: 2026-07-10
     * @bodyParam due_date date Due date/time, on/after start_date. Example: 2026-07-20
     * @bodyParam estimated_hours number Estimated hours. Example: 4.5
     * @bodyParam position integer Ordering position within the list. Example: 0
     *
     * @response 201 {"message": "Task created successfully", "task": {"id": 1, "title": "Design the homepage", "status": "todo", "priority": "high"}}
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'task_list_id' => 'nullable|exists:task_lists,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'priority' => 'nullable|in:low,medium,high,critical',
            'status' => 'nullable|in:todo,in_progress,review,completed',
            'assigned_to' => 'nullable|exists:users,id',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'estimated_hours' => 'nullable|numeric|min:0',
            'recurrence' => 'nullable|in:daily,weekly,monthly',
            'position' => 'nullable|integer',
        ]);

        // exists:projects,id only proves the project exists, not that this user
        // may add to it — without this check anyone could plant tasks in any project.
        return DB::transaction(function () use ($validated, $request) {
            $project = $this->authorizeProject($validated['project_id'], $request, 'create_tasks');
            $this->validateRelations($project, $validated, $request->user());
            if (($validated['status'] ?? 'todo') === 'completed') {
                $validated['completed_at'] = now();
            }

            $validated['created_by'] = $request->user()->id;

            $task = Task::create($validated);

            ActivityLog::record(
                'task_created',
                "Created task '{$task->title}'",
                $task,
                ['priority' => $task->priority, 'status' => $task->status],
                $task->project_id,
                $task->id
            );

            CollaborationNotifications::task($task, 'assignment', 'Task assigned', $task->title, $request->user()->id);
            // The assignee already got "Task assigned", so don't tell them twice.
            CollaborationNotifications::team($task, 'task_created', 'New task',
                "{$request->user()->name} created \"{$task->title}\"".($task->due_date ? ', due '.$task->due_date->format('M j, Y') : ''),
                $task->assigned_to === $request->user()->id ? [] : [$task->assigned_to], $request->user()->id);
            TaskRecurrence::generate($task);

            return response()->json([
                'message' => 'Task created successfully',
                'task' => $task->load(['project.members', 'taskList', 'creator', 'assignee']),
            ], 201);
        });
    }

    /**
     * Get a task
     *
     * Returns the task with project, list, creator, assignee, and comments.
     *
     * @urlParam id integer required The task ID. Example: 1
     */
    public function show(Request $request, string $id)
    {
        $task = Task::with([
            'project',
            'taskList',
            'creator',
            'assignee',
            'comments.user',
            'project.members',
            'checklistItems',
            'attachments',
            'dependencies:id,title,status',
        ])->findOrFail($id);

        if (! $task->project || ! $task->project->isVisibleTo($request->user())) {
            abort(404);
        }

        return response()->json($task);
    }

    /**
     * Update a task
     *
     * Setting status to `completed` stamps completed_at automatically.
     *
     * @urlParam id integer required The task ID. Example: 1
     *
     * @bodyParam task_list_id integer Move to another list. Example: 3
     * @bodyParam title string The task title. Example: Design the homepage v2
     * @bodyParam description string A longer description. Example: Updated brief.
     * @bodyParam priority string One of: low, medium, high, critical. Example: critical
     * @bodyParam status string One of: todo, in_progress, review, completed. Example: completed
     * @bodyParam assigned_to integer User ID to assign. Example: 3
     * @bodyParam start_date date Start date/time. Example: 2026-07-10
     * @bodyParam due_date date Due date/time. Example: 2026-07-25
     * @bodyParam estimated_hours number Estimated hours. Example: 6
     * @bodyParam position integer Ordering position. Example: 1
     *
     * @response 200 {"message": "Task updated successfully", "task": {"id": 1, "status": "completed"}}
     */
    public function update(Request $request, string $id)
    {
        $task = Task::findOrFail($id);

        return DB::transaction(function () use ($request, $task) {
            $this->authorizeTask($task, $request);
            $task = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            $validated = $request->validate([
                'task_list_id' => 'nullable|exists:task_lists,id',
                'title' => 'sometimes|string|max:255',
                'description' => 'nullable|string',
                'priority' => 'nullable|in:low,medium,high,critical',
                'status' => 'nullable|in:todo,in_progress,review,completed',
                'assigned_to' => 'nullable|exists:users,id',
                'start_date' => 'nullable|date',
                // Mirrors the rule in store(); without it an update could set a due
                // date earlier than the task's own start date.
                'due_date' => 'nullable|date|after_or_equal:start_date',
                'estimated_hours' => 'nullable|numeric|min:0',
                'recurrence' => 'nullable|in:daily,weekly,monthly',
                'position' => 'nullable|integer',
            ]);

            if ((($validated['status'] ?? $task->status) !== $task->status || ! empty($validated['recurrence']))
                && Bug::where('task_id', $task->id)->exists()) {
                abort(409, 'Change bug status in QA & Testing. Bug tasks cannot recur.');
            }
            $this->validateRelations($task->project, $validated, $request->user());
            if (($validated['status'] ?? null) === 'completed' && $task->dependencies()->where('status', '!=', 'completed')->exists()) {
                throw ValidationException::withMessages(['status' => 'Complete the blocking tasks first.']);
            }

            // Auto-set completed_at when status changes to completed
            if (isset($validated['status']) && $validated['status'] === 'completed' && $task->status !== 'completed') {
                $validated['completed_at'] = now();
            } elseif (isset($validated['status']) && $validated['status'] !== 'completed') {
                $validated['completed_at'] = null;
            }

            $original = array_intersect_key($task->getOriginal(), $validated);
            $task->update($validated);

            $changes = $task->getChanges();
            unset($changes['updated_at']);

            $diff = [];
            foreach ($changes as $key => $newValue) {
                $diff[$key] = [
                    'from' => $original[$key] ?? null,
                    'to' => $newValue,
                ];
            }

            if (isset($diff['assigned_to'])) {
                $diff['assigned_to']['from_name'] = $diff['assigned_to']['from'] ? User::find($diff['assigned_to']['from'])?->name : null;
                $diff['assigned_to']['to_name'] = $diff['assigned_to']['to'] ? User::find($diff['assigned_to']['to'])?->name : null;
            }

            if (isset($diff['task_list_id'])) {
                $diff['task_list_id']['from_name'] = $diff['task_list_id']['from'] ? TaskList::find($diff['task_list_id']['from'])?->name : null;
                $diff['task_list_id']['to_name'] = $diff['task_list_id']['to'] ? TaskList::find($diff['task_list_id']['to'])?->name : null;
            }

            $action = 'task_updated';
            $desc = "Updated task '{$task->title}'";
            if (isset($changes['status'])) {
                if ($task->status === 'completed') {
                    $action = 'task_completed';
                    $desc = "Completed task '{$task->title}'";
                } else {
                    $desc = "Moved task '{$task->title}' to ".ucfirst(str_replace('_', ' ', $task->status));
                }
            } elseif (isset($changes['priority'])) {
                $desc = "Changed priority of '{$task->title}' to ".ucfirst($task->priority);
            }

            $properties = [
                'changes' => $changes,
                'diff' => $diff,
            ];
            if (isset($diff['status'])) {
                $properties['from_status'] = $diff['status']['from'];
                $properties['to_status'] = $diff['status']['to'];
            }
            if (isset($diff['priority'])) {
                $properties['from_priority'] = $diff['priority']['from'];
                $properties['to_priority'] = $diff['priority']['to'];
            }

            ActivityLog::record($action, $desc, $task, $properties, $task->project_id, $task->id);
            if (isset($changes['assigned_to'])) {
                CollaborationNotifications::task($task, 'assignment', 'Task assignment updated', $task->title, $request->user()->id);
            }
            if (isset($changes['status'])) {
                $label = fn (?string $status) => ['todo' => 'To Do', 'in_progress' => 'In Progress', 'review' => 'Review', 'completed' => 'Completed'][$status] ?? $status;
                CollaborationNotifications::team($task, 'status', $task->status === 'completed' ? 'Task completed' : 'Task status updated',
                    "{$request->user()->name} moved \"{$task->title}\" from {$label($original['status'] ?? null)} to {$label($task->status)}",
                    [], $request->user()->id);
            }
            if (array_key_exists('due_date', $changes)) {
                CollaborationNotifications::team($task, 'due_date', 'Task due date updated',
                    $task->due_date ? "\"{$task->title}\" is now due {$task->due_date->format('M j, Y')}" : "\"{$task->title}\" no longer has a due date",
                    [$request->user()->id]);
            }
            if (isset($changes['status']) && $task->status === 'completed') {
                TaskRecurrence::generate($task);
            }

            return response()->json([
                'message' => 'Task updated successfully',
                'task' => $task->load(['project.members', 'taskList', 'creator', 'assignee']),
            ]);
        });
    }

    /**
     * Delete a task
     *
     * @urlParam id integer required The task ID. Example: 1
     *
     * @response 200 {"message": "Task deleted successfully"}
     */
    public function destroy(Request $request, string $id)
    {
        $task = Task::findOrFail($id);

        $this->authorizeTask($task, $request, 'delete_tasks');

        ActivityLog::record(
            'task_deleted',
            "Deleted task '{$task->title}'",
            null,
            ['title' => $task->title],
            $task->project_id,
            $task->id
        );

        DB::transaction(fn () => $task->delete());

        return response()->json([
            'message' => 'Task deleted successfully',
        ]);
    }

    /**
     * Reject writes to a task in a project the user may not modify.
     *
     * Invisible projects yield a 404 rather than a 403 so task IDs cannot be probed.
     */
    private function authorizeTask(Task $task, Request $request, string $permission = 'edit_tasks'): void
    {
        $this->authorizeProject($task->project_id, $request, $permission);
    }

    /** Same check, for when only the project ID is known (create, reorder). */
    private function authorizeProject(?int $projectId, Request $request, string $permission = 'edit_tasks'): Project
    {
        $user = $request->user();
        $project = Project::whereKey($projectId)->lockForUpdate()->first();

        if (! $project || ! $project->isVisibleTo($user)) {
            abort(404);
        }

        if (! $project->isWritableBy($user, $permission)) {
            abort(403, 'You do not have permission to modify this project.');
        }

        return $project;
    }

    private function validateRelations(Project $project, array $data, User $actor): void
    {
        if (! empty($data['task_list_id']) && ! $project->taskLists()->whereKey($data['task_list_id'])->exists()) {
            throw ValidationException::withMessages(['task_list_id' => 'Choose a list in this project.']);
        }
        if (! empty($data['assigned_to'])
            && ! $project->assigneesFor($actor)->contains('id', (int) $data['assigned_to'])) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose a project member.']);
        }
    }

    /**
     * Reorder tasks
     *
     * Persists new positions (and optionally new task lists) for a set of tasks —
     * used by the board's drag-and-drop.
     *
     * @bodyParam tasks object[] required The tasks with new positions.
     * @bodyParam tasks[].id integer required The task ID. Example: 1
     * @bodyParam tasks[].position integer required The new position. Example: 0
     * @bodyParam tasks[].task_list_id integer The list the task now belongs to. Example: 2
     *
     * @response 200 {"message": "Tasks reordered successfully"}
     */
    public function reorder(Request $request)
    {
        $validated = $request->validate([
            'tasks' => 'required|array',
            'tasks.*.id' => 'required|exists:tasks,id',
            'tasks.*.position' => 'required|integer',
            'tasks.*.task_list_id' => 'nullable|exists:task_lists,id',
        ]);

        // Authorize every task up front. Doing this inside the write loop would
        // let a payload mixing owned and foreign tasks reorder the owned ones
        // before aborting.
        $tasks = Task::with('project')
            ->whereIn('id', collect($validated['tasks'])->pluck('id'))
            ->get()
            ->keyBy('id');

        $user = $request->user();

        foreach ($tasks as $task) {
            if (! $task->project || ! $task->project->isVisibleTo($user)) {
                abort(404);
            }

            if (! $task->project->isWritableBy($user)) {
                abort(403, 'You do not have permission to modify this project.');
            }
        }

        // A task may only move into a list belonging to its own project.
        foreach ($validated['tasks'] as $taskData) {
            if (! array_key_exists('task_list_id', $taskData) || $taskData['task_list_id'] === null) {
                continue;
            }

            $targetList = TaskList::find($taskData['task_list_id']);

            if (! $targetList || $targetList->project_id !== $tasks[$taskData['id']]->project_id) {
                abort(422, 'Cannot move a task into a list from another project.');
            }
        }

        DB::transaction(function () use ($validated) {
            foreach ($validated['tasks'] as $taskData) {
                $attributes = ['position' => $taskData['position']];

                // Only move the task between lists when the caller actually said so.
                // Treating an absent key as null would silently detach the task from
                // its column, which is not what "reorder within a list" should do.
                if (array_key_exists('task_list_id', $taskData)) {
                    $attributes['task_list_id'] = $taskData['task_list_id'];
                }

                Task::where('id', $taskData['id'])->update($attributes);
            }
        });

        return response()->json([
            'message' => 'Tasks reordered successfully',
        ]);
    }
}
