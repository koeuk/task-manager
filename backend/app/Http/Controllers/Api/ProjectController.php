<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @group Projects
 *
 * Create and manage projects. Each project holds task lists and tasks.
 *
 * @authenticated
 */
class ProjectController extends Controller
{
    /**
     * List projects
     *
     * Returns a paginated list of projects (with their task lists and tasks).
     *
     * @queryParam status string Filter by status: planning, active, on_hold, completed, archived. Example: active
     * @queryParam search string Filter by project name. Example: website
     * @queryParam per_page integer Results per page (default 15). Example: 15
     * @queryParam page integer Page number. Example: 1
     */
    public function index(Request $request)
    {
        $query = Project::visibleTo($request->user())->with(['taskLists', 'tasks']);

        // Filter by status if provided
        if ($request->has('status')) {
            $query->whereRaw(Project::STATUS_SQL.' = ?', [$request->status]);
        }

        // Search by name
        if ($request->has('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        $projects = $query->paginate($request->per_page ?? 15);

        return response()->json($projects);
    }

    /**
     * Create a project
     *
     * @bodyParam name string required The project name. Example: Website Redesign
     * @bodyParam description string A longer description. Example: Full redesign of the marketing site.
     * @bodyParam color string A hex color (max 7 chars). Example: #2196f3
     * @bodyParam icon string An icon name. Example: folder
     * @bodyParam start_date date Start date (Y-m-d). Example: 2026-07-01
     * @bodyParam due_date date Due date (Y-m-d), on/after start_date. Example: 2026-08-01
     * @bodyParam status string Use automatic to follow tasks, or select on_hold or archived. Example: automatic
     *
     * @response 201 {"message": "Project created successfully", "project": {"id": 1, "name": "Website Redesign", "status": "planning"}}
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'color' => 'nullable|string|max:7',
            'icon' => 'nullable|string|max:50',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'nullable|in:automatic,planning,active,on_hold,completed,archived',
        ]);

        $validated['status'] = in_array($validated['status'] ?? null, ['on_hold', 'archived'], true)
            ? $validated['status'] : 'planning';
        $validated['owner_id'] = $request->user()->id;

        $project = Project::create($validated);

        ActivityLog::record(
            'project_created',
            "Created project '{$project->name}'",
            $project,
            ['status' => $project->status, 'color' => $project->color],
            $project->id
        );

        return response()->json([
            'message' => 'Project created successfully',
            'project' => $project->load(['taskLists', 'tasks']),
        ], 201);
    }

    /**
     * Get a project
     *
     * Returns the project with its task lists, tasks, assignees, creators, and comments.
     *
     * @urlParam id integer required The project ID. Example: 1
     *
     * @response 404 {"message": "No query results for model [App\\Models\\Project] 1"}
     */
    public function show(Request $request, string $id)
    {
        $project = Project::with([
            'owner',
            'members',
            'taskLists.tasks.assignee',
            'taskLists.tasks.creator',
            'tasks.assignee',
            'tasks.creator',
            'tasks.comments.user',
        ])->findOrFail($id);

        if (! $project->isVisibleTo($request->user())) {
            abort(404);
        }

        return response()->json($project);
    }

    /**
     * Update a project
     *
     * @urlParam id integer required The project ID. Example: 1
     *
     * @bodyParam name string The project name. Example: Website Redesign v2
     * @bodyParam description string A longer description. Example: Updated scope.
     * @bodyParam color string A hex color (max 7 chars). Example: #10b981
     * @bodyParam icon string An icon name. Example: rocket
     * @bodyParam start_date date Start date (Y-m-d). Example: 2026-07-01
     * @bodyParam due_date date Due date (Y-m-d), on/after start_date. Example: 2026-09-01
     * @bodyParam status string Use automatic to follow tasks, or select on_hold or archived. Example: on_hold
     *
     * @response 200 {"message": "Project updated successfully", "project": {"id": 1, "name": "Website Redesign v2"}}
     */
    public function update(Request $request, string $id)
    {
        $project = Project::findOrFail($id);

        $this->authorizeWrite($project, $request);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'color' => 'nullable|string|max:7',
            'icon' => 'nullable|string|max:50',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'nullable|in:automatic,planning,active,on_hold,completed,archived',
        ]);

        if (array_key_exists('status', $validated) && ! in_array($validated['status'], ['on_hold', 'archived'], true)) {
            $validated['status'] = 'planning';
        }

        $original = array_intersect_key($project->getOriginal(), $validated);
        $project->update($validated);

        $changes = $project->getChanges();
        unset($changes['updated_at']);
        if (isset($changes['status'])) {
            $changes['status'] = $project->status;
        }

        $diff = [];
        foreach ($changes as $key => $newValue) {
            $diff[$key] = [
                'from' => $original[$key] ?? null,
                'to' => $newValue,
            ];
        }

        $desc = "Updated project '{$project->name}'";
        if (isset($changes['status'])) {
            $desc = "Changed status of project '{$project->name}' to ".ucfirst(str_replace('_', ' ', $project->status));
        }

        $properties = [
            'changes' => $changes,
            'diff' => $diff,
        ];
        if (isset($diff['status'])) {
            $properties['from_status'] = $diff['status']['from'];
            $properties['to_status'] = $diff['status']['to'];
        }

        ActivityLog::record('project_updated', $desc, $project, $properties, $project->id);

        return response()->json([
            'message' => 'Project updated successfully',
            'project' => $project->load(['taskLists', 'tasks']),
        ]);
    }

    /**
     * Delete a project
     *
     * Deletes the project and cascades to its tasks.
     *
     * @urlParam id integer required The project ID. Example: 1
     *
     * @response 200 {"message": "Project deleted successfully"}
     */
    public function destroy(Request $request, string $id)
    {
        $project = Project::findOrFail($id);

        // Deleting cascades to every task and comment in the project, so it is
        // held to a higher bar than editing: editors can change a project but
        // only its owner (or an admin) can destroy it.
        $user = $request->user();

        if (! $project->isVisibleTo($user)) {
            abort(404);
        }

        if (! $user->isAdmin() && $project->owner_id !== $user->id) {
            abort(403, 'Only the project owner can delete this project.');
        }

        ActivityLog::record(
            'project_deleted',
            "Deleted project '{$project->name}'",
            null,
            ['project_id' => $project->id, 'name' => $project->name],
            $project->id
        );

        DB::transaction(fn () => $project->delete());

        return response()->json([
            'message' => 'Project deleted successfully',
        ]);
    }

    /**
     * Reject writes from users who can see a project but may not change it.
     *
     * A user who cannot see the project at all gets a 404 rather than a 403, so
     * this endpoint cannot be used to probe which project IDs exist.
     */
    private function authorizeWrite(Project $project, Request $request): void
    {
        $user = $request->user();

        if (! $project->isVisibleTo($user)) {
            abort(404);
        }

        if (! $project->isWritableBy($user, 'edit_project')) {
            abort(403, 'You do not have permission to modify this project.');
        }
    }

    /**
     * User dashboard
     *
     * Aggregated stats for the authenticated user: project/task counts, recent
     * projects, upcoming tasks, and recent tasks.
     *
     * @group Dashboard
     *
     * `from` / `to` (Y-m-d, optional) set the reporting window, defaulting to
     * the last 14 days. Status, priority and project figures cover tasks created
     * in the window; the trend counts creations and completions per day in it.
     * `overdue`, `due_this_week` and `completed_last_7_days` are relative to today.
     *
     * `insights` covers every task in the projects the user can see (the same
     * scope as the task lists on the dashboard), unlike the `*_tasks` counts,
     * which only cover tasks the user created or is assigned to.
     *
     * @queryParam from string Start of the activity window (Y-m-d). Example: 2026-11-01
     * @queryParam to string End of the activity window (Y-m-d). Example: 2026-11-30
     *
     * @response 200 {"insights": {"totals": {"total": 29, "open": 17, "completed": 12, "overdue": 9, "due_this_week": 3, "unassigned_open": 2, "completed_last_7_days": 4}, "by_status": {"todo": 5, "in_progress": 7, "review": 5, "completed": 12}, "open_by_priority": {"low": 3, "medium": 6, "high": 5, "critical": 3}, "trend": [{"date": "2026-11-17", "created": 2, "completed": 1}], "projects": [{"id": 9, "name": "Search Revamp Rollout", "color": "#14b8a6", "status": "planning", "total": 29, "completed": 12}]}, "total_projects": 3, "active_projects": 2, "completed_projects": 1, "total_tasks": 12, "pending_tasks": 4, "in_progress_tasks": 3, "completed_tasks": 5, "overdue_tasks": 1, "recent_projects": [], "upcoming_tasks": [], "recent_tasks": []}
     */
    public function dashboard(Request $request)
    {
        // Optional reporting window for the activity insights. Defaults to the
        // last 14 days; capped at a year so the per-day trend stays bounded.
        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);
        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->startOfDay() : now()->startOfDay();
        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : $to->copy()->subDays(13);
        if ($from->gt($to)) {
            abort(422, 'The start date must be on or before the end date.');
        }
        if ($from->diffInDays($to) > 365) {
            abort(422, 'The date range may span at most 366 days.');
        }

        $user = $request->user();
        $userId = $user->id;

        // "My projects" now means the projects this user owns or belongs to.
        $projectIds = Project::visibleTo($user)->pluck('id');

        // Today's date computed in PHP against the app timezone rather than with
        // CURDATE(), which would resolve in the database server's local timezone
        // and mark tasks overdue up to a day early.
        $today = now()->toDateString();

        // Get project statistics
        $projectStats = DB::query()->fromSub(Project::whereIn('id', $projectIds)->selectRaw(Project::STATUS_SQL.' AS status'), 'project_statuses')
            ->selectRaw("
                COUNT(*) as total_projects,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_projects,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_projects
            ")
            ->first();

        // Get task statistics
        $taskStats = Task::where('created_by', $userId)
            ->orWhere('assigned_to', $userId)
            ->selectRaw("
                COUNT(*) as total_tasks,
                SUM(CASE WHEN status = 'todo' THEN 1 ELSE 0 END) as pending_tasks,
                SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress_tasks,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_tasks,
                SUM(CASE WHEN due_date < ? AND status != 'completed' THEN 1 ELSE 0 END) as overdue_tasks
            ", [$today])
            ->first();

        // Get recent projects (same visibility scope as the stats above)
        $recentProjects = Project::whereIn('id', $projectIds)
            ->orderBy('updated_at', 'desc')
            ->limit(5)
            ->select(['id', 'name', 'status', 'updated_at'])->withEffectiveStatus()->get();

        // Get upcoming tasks
        $upcomingTasks = Task::where(function ($q) use ($userId) {
            $q->where('assigned_to', $userId)
                ->orWhere('created_by', $userId);
        })
            ->where('status', '!=', 'completed')
            ->whereNotNull('due_date')
            ->orderBy('due_date', 'asc')
            ->limit(5)
            ->get(['id', 'title', 'priority', 'due_date', 'status']);

        // Get recent tasks
        $recentTasks = Task::where(function ($q) use ($userId) {
            $q->where('assigned_to', $userId)
                ->orWhere('created_by', $userId);
        })
            ->orderBy('updated_at', 'desc')
            ->limit(5)
            ->get(['id', 'title', 'status', 'updated_at']);

        return response()->json([
            'insights' => $this->dashboardInsights($projectIds, $from, $to),
            'total_projects' => $projectStats->total_projects ?? 0,
            'active_projects' => $projectStats->active_projects ?? 0,
            'completed_projects' => $projectStats->completed_projects ?? 0,
            'total_tasks' => $taskStats->total_tasks ?? 0,
            'pending_tasks' => $taskStats->pending_tasks ?? 0,
            'in_progress_tasks' => $taskStats->in_progress_tasks ?? 0,
            'completed_tasks' => $taskStats->completed_tasks ?? 0,
            'overdue_tasks' => $taskStats->overdue_tasks ?? 0,
            'recent_projects' => $recentProjects,
            'upcoming_tasks' => $upcomingTasks,
            'recent_tasks' => $recentTasks,
        ]);
    }

    /**
     * Chart data for the user dashboard, scoped to the given (visible) projects.
     */
    private function dashboardInsights($projectIds, Carbon $from, Carbon $to): array
    {
        $today = now()->startOfDay();
        $windowEnd = $to->copy()->endOfDay();
        $tasks = fn () => Task::whereIn('project_id', $projectIds);

        // Status, priority and project cards cover tasks *created* inside the
        // window, shown with their current status.
        $inRange = fn () => $tasks()->whereBetween('created_at', [$from, $windowEnd]);
        $openInRange = fn () => $inRange()->where('status', '!=', 'completed');

        $byStatus = array_fill_keys(['todo', 'in_progress', 'review', 'completed'], 0);
        foreach ($inRange()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status') as $status => $count) {
            $byStatus[$status] = (int) $count;
        }

        $openByPriority = array_fill_keys(['low', 'medium', 'high', 'critical'], 0);
        foreach ($openInRange()->selectRaw('priority, COUNT(*) as c')->groupBy('priority')->pluck('c', 'priority') as $priority => $count) {
            $openByPriority[$priority] = (int) $count;
        }

        // Created vs completed per day across the window (both ends inclusive),
        // with empty days filled in so the chart has a continuous axis.
        $created = $inRange()
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')->groupBy('d')->pluck('c', 'd');
        $completed = $tasks()->whereBetween('completed_at', [$from, $windowEnd])
            ->selectRaw('DATE(completed_at) as d, COUNT(*) as c')->groupBy('d')->pluck('c', 'd');
        $trend = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $key = $d->toDateString();
            $trend[] = ['date' => $key, 'created' => (int) ($created[$key] ?? 0), 'completed' => (int) ($completed[$key] ?? 0)];
        }

        $todayStr = $today->toDateString();
        $weekEnd = $today->copy()->addDays(6)->toDateString();
        $open = fn () => $tasks()->where('status', '!=', 'completed');

        $createdInWindow = fn ($q) => $q->whereBetween('created_at', [$from, $windowEnd]);
        $projects = Project::whereIn('id', $projectIds)
            ->withCount([
                'tasks as total' => $createdInWindow,
                'tasks as completed' => fn ($q) => $createdInWindow($q)->where('status', 'completed'),
            ])
            ->having('total', '>', 0)
            ->orderByDesc('total')
            ->limit(6)
            ->withEffectiveStatus()->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'color' => $p->color,
                'status' => $p->status,
                'total' => (int) $p->total,
                'completed' => (int) $p->completed,
            ]);

        return [
            'totals' => [
                // In-window (tasks created between from and to)
                'total' => array_sum($byStatus),
                'open' => array_sum($byStatus) - $byStatus['completed'],
                'completed' => $byStatus['completed'],
                'unassigned_open' => $openInRange()->whereNull('assigned_to')->count(),
                'created_in_range' => array_sum(array_column($trend, 'created')),
                'completed_in_range' => array_sum(array_column($trend, 'completed')),
                // Relative to today, independent of the window
                'overdue' => $open()->where('due_date', '<', $todayStr)->count(),
                'due_this_week' => $open()->whereBetween('due_date', [$todayStr, $weekEnd])->count(),
                'completed_last_7_days' => $tasks()->where('completed_at', '>=', $today->copy()->subDays(6))->count(),
            ],
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'by_status' => $byStatus,
            'open_by_priority' => $openByPriority,
            'trend' => $trend,
            'projects' => $projects,
        ];
    }
}
