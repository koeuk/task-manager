<?php

namespace App\Providers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
            $paths = $task->attachments()->pluck('path')->all();
            DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
        });
        Project::deleting(function ($project) {
            $paths = TaskAttachment::whereIn('task_id', $project->tasks()->select('id'))->pluck('path')->all();
            DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
        });
        User::deleting(function ($user) {
            $paths = TaskAttachment::whereIn('task_id', Task::where('created_by', $user->id)->select('id'))->pluck('path')->all();
            DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
        });
    }
}
