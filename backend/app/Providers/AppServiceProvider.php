<?php

namespace App\Providers;

use App\Models\Bug;
use App\Models\TestAttachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Services\FileCleanup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Cascade deletes bypass Eloquent events on child rows. Capture private
        // file paths before the cascade, then remove files only after commit.
        Task::deleting(function ($task) {
            abort_if(Bug::where('task_id', $task->id)->exists(), 409, 'Resolve the linked bug in QA instead of deleting this task.');
            $this->deleteAttachmentFilesAfterCommit(TaskAttachment::where('task_id', $task->id));
        });
        Project::deleting(function ($project) {
            $this->deleteAttachmentFilesAfterCommit(TestAttachment::where('project_id', $project->id)->whereNull('removed_at'));
            $this->deleteAttachmentFilesAfterCommit(TaskAttachment::whereIn('task_id', $project->tasks()->select('id')));
        });
        User::deleting(function ($user) {
            abort_if(Bug::whereIn('task_id', $user->createdTasks()->select('id'))->exists(), 409, 'Transfer ownership of linked bug tasks before deleting this account.');
            $this->deleteAttachmentFilesAfterCommit(TaskAttachment::whereIn('task_id', Task::where('created_by', $user->id)->select('id')));
        });
    }

    private function deleteAttachmentFilesAfterCommit(Builder $query): void
    {
        $files = $query->get(['disk', 'path'])->groupBy('disk')
            ->map(fn ($items) => $items->pluck('path')->all())->all();
        FileCleanup::schedule($files);
    }
}
