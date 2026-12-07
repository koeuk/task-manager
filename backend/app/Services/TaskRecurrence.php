<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Task;
use Illuminate\Support\Carbon;

class TaskRecurrence
{
    // Call while holding the project's write lock and inside the task transaction.
    public static function generate(Task $task): void
    {
        if ($task->status !== 'completed' || ! $task->recurrence || $task->recurrence_generated_at) {
            return;
        }
        $advance = fn ($date) => match ($task->recurrence) {
            'daily' => Carbon::parse($date)->addDay(),
            'weekly' => Carbon::parse($date)->addWeek(),
            'monthly' => Carbon::parse($date)->addMonthNoOverflow(),
        };
        $next = $task->replicate(['completed_at', 'recurrence_generated_at', 'recurrence_parent_id']);
        $next->status = 'todo';
        $next->recurrence_parent_id = $task->id;
        $next->start_date = $task->start_date ? $advance($task->start_date) : null;
        $next->due_date = $advance($task->due_date ?? now());
        $next->position = (Task::where('project_id', $task->project_id)->max('position') ?? 0) + 1;
        $next->save();
        foreach ($task->checklistItems as $item) {
            $next->checklistItems()->create(['title' => $item->title, 'completed' => false]);
        }
        $task->forceFill(['recurrence_generated_at' => now()])->save();
        ActivityLog::record('task_created', "Created next occurrence of '{$task->title}'", $next, ['previous_task_id' => $task->id], $task->project_id, $next->id);
        CollaborationNotifications::task($next, 'assignment', 'Recurring task ready', $next->title);
    }
}
