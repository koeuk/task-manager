<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class KpiController extends Controller
{
    /**
     * Team performance (KPI)
     *
     * Per-assignee delivery metrics over a date window, across every project the
     * caller can see (optionally narrowed to one). Completion metrics count tasks
     * whose `completed_at` falls in the window; workload metrics (`open`,
     * `in_progress`, `overdue`) are the current state.
     *
     * @group Dashboard
     *
     * @queryParam from string Start of the window (Y-m-d). Defaults to 29 days before `to`. Example: 2026-11-01
     * @queryParam to string End of the window (Y-m-d). Defaults to today. Example: 2026-11-30
     * @queryParam project_id integer Limit to one visible project. Example: 9
     *
     * @response 200 {"range": {"from": "2026-11-01", "to": "2026-11-30"}, "team": {"members": 4, "completed": 31, "on_time": 22, "late": 6, "on_time_rate": 79, "avg_cycle_days": 3.4, "hours_completed": 112.5, "open": 40, "overdue": 9, "unassigned_open": 5}, "members": [{"user": {"id": 2, "name": "Lorena", "email": "lorena@example.com", "avatar": null}, "completed": 9, "on_time": 7, "late": 1, "on_time_rate": 88, "avg_cycle_days": 2.1, "hours_completed": 30.5, "open": 6, "in_progress": 2, "overdue": 1, "assigned_in_range": 8}]}
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'project_id' => 'nullable|integer',
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->startOfDay() : now()->startOfDay();
        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : $to->copy()->subDays(29);
        if ($from->gt($to)) {
            abort(422, 'The start date must be on or before the end date.');
        }
        if ($from->diffInDays($to) > 365) {
            abort(422, 'The date range may span at most 366 days.');
        }
        $windowEnd = $to->copy()->endOfDay();
        $today = now()->startOfDay();

        $projectIds = Project::visibleTo($request->user())->pluck('id');
        if (isset($validated['project_id'])) {
            // Invisible project: 404, same as every other project-scoped endpoint.
            abort_unless($projectIds->contains((int) $validated['project_id']), 404);
            $projectIds = collect([(int) $validated['project_id']]);
        }

        // Only the rows that can contribute to a metric: open work (current
        // workload) plus anything created or completed inside the window.
        $tasks = Task::whereIn('project_id', $projectIds)
            ->where(function ($q) use ($from, $windowEnd) {
                $q->where('status', '!=', 'completed')
                    ->orWhereBetween('completed_at', [$from, $windowEnd])
                    ->orWhereBetween('created_at', [$from, $windowEnd]);
            })
            ->get(['id', 'assigned_to', 'status', 'due_date', 'completed_at', 'created_at', 'estimated_hours']);

        $inWindow = fn (?Carbon $at) => $at && $at->between($from, $windowEnd);

        $members = $tasks->whereNotNull('assigned_to')->groupBy('assigned_to')
            ->map(fn ($rows) => $this->metrics($rows, $inWindow, $today));

        $users = User::whereIn('id', $members->keys())->get(['id', 'name', 'email', 'avatar'])->keyBy('id');

        $rows = $members
            ->map(fn ($m, $userId) => ['user' => $users->get($userId)] + $m)
            ->filter(fn ($row) => $row['user'] !== null)
            ->sortByDesc('completed')
            ->values();

        $team = $this->metrics($tasks, $inWindow, $today);

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'team' => [
                'members' => $rows->count(),
                'completed' => $team['completed'],
                'on_time' => $team['on_time'],
                'late' => $team['late'],
                'on_time_rate' => $team['on_time_rate'],
                'avg_cycle_days' => $team['avg_cycle_days'],
                'hours_completed' => $team['hours_completed'],
                'open' => $team['open'],
                'overdue' => $team['overdue'],
                'unassigned_open' => $tasks->whereNull('assigned_to')->where('status', '!=', 'completed')->count(),
            ],
            'members' => $rows,
        ]);
    }

    /**
     * Delivery and workload metrics for a set of tasks.
     *
     * "On time" means completed on or before the due date's calendar day; tasks
     * without a due date count as completed but are left out of the on-time rate.
     */
    private function metrics($rows, callable $inWindow, Carbon $today): array
    {
        $done = $rows->filter(fn ($t) => $inWindow($t->completed_at));
        $withDue = $done->filter(fn ($t) => $t->due_date !== null);
        $onTime = $withDue->filter(fn ($t) => $t->completed_at->toDateString() <= $t->due_date->toDateString())->count();
        $open = $rows->where('status', '!=', 'completed');

        $cycleDays = $done->map(fn ($t) => abs($t->created_at->diffInHours($t->completed_at)) / 24);

        return [
            'completed' => $done->count(),
            'on_time' => $onTime,
            'late' => $withDue->count() - $onTime,
            'on_time_rate' => $withDue->count() ? (int) round($onTime / $withDue->count() * 100) : null,
            'avg_cycle_days' => $cycleDays->count() ? round($cycleDays->avg(), 1) : null,
            'hours_completed' => round((float) $done->sum('estimated_hours'), 1),
            'open' => $open->count(),
            'in_progress' => $rows->where('status', 'in_progress')->count(),
            'overdue' => $open->filter(fn ($t) => $t->due_date && $t->due_date->lt($today))->count(),
            'assigned_in_range' => $rows->filter(fn ($t) => $inWindow($t->created_at))->count(),
        ];
    }
}
