<?php

use App\Models\Task;
use App\Models\User;
use App\Services\CollaborationNotifications;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daily in-app reminders. Dedupe per task, due date and calendar day.
Artisan::command('tasks:remind', function () {
    $count = 0;
    $today = now(config('collaboration.reminder_timezone'))->toDateString();
    Task::with('project')->where('status', '!=', 'completed')
        ->whereNotNull('due_date')->whereDate('due_date', '<=', Carbon::parse($today)->addDays(3)->toDateString())
        ->chunkById(200, function ($tasks) use (&$count, $today) {
            foreach ($tasks as $task) {
                $userId = $task->assigned_to ?? $task->created_by;
                $user = User::find($userId);
                if (! $user || ! $task->project?->isVisibleTo($user)) {
                    continue;
                }
                $overdue = $task->due_date->toDateString() < $today;
                CollaborationNotifications::send($userId, [
                    'kind' => 'deadline', 'title' => $overdue ? 'Task overdue' : 'Task due soon',
                    'body' => $task->title, 'project_id' => $task->project_id, 'task_id' => $task->id,
                    'dedupe_key' => 'deadline:'.$task->id.':'.$task->getRawOriginal('due_date').':'.$today,
                ]);
                $count++;
            }
        });
    $this->info("Processed {$count} task reminders.");
})->purpose('Send due-soon and overdue task notifications');

Schedule::command('tasks:remind')->dailyAt('08:00')->timezone(config('collaboration.reminder_timezone'))->withoutOverlapping();

Artisan::command('uploads:cleanup', function () {
    \App\Services\FileCleanup::retry();
    $this->info('Processed pending file deletions.');
})->purpose('Retry file deletion after a temporary storage failure');

Schedule::command('uploads:cleanup')->everyMinute()->withoutOverlapping();
