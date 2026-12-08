<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CollaborationNotifications
{
    public static function send(int $userId, array $data): void
    {
        // The unique key makes scheduled reminders safe to rerun.
        AppNotification::firstOrCreate([
            'user_id' => $userId,
            'dedupe_key' => $data['dedupe_key'] ?? (string) Str::uuid(),
        ], $data);
    }

    /**
     * Everyone who should hear about a project: the owner, its members, and
     * whoever invited them (an admin can invite without being a member).
     */
    public static function teamIds(Project $project): Collection
    {
        return collect([$project->owner_id])
            ->concat($project->members()->pluck('users.id'))
            ->concat(ProjectInvitation::where('project_id', $project->id)->where('status', 'accepted')->pluck('invited_by'))
            ->filter()->unique()->values();
    }

    /** Tell the project team, the task's creator and every admin, except the people in $skip. Pass $actorId to tell whoever did it too. */
    public static function team(Task $task, string $kind, string $title, string $body, array $skip = [], ?int $actorId = null): void
    {
        $project = $task->project;
        $users = User::whereIn('id', self::teamIds($project)->push($task->created_by, $actorId)->concat(User::where('role', 'admin')->pluck('id'))->filter()->unique()->diff(array_filter($skip)))->get();
        foreach ($users->filter(fn ($user) => $project->isVisibleTo($user)) as $user) {
            self::send($user->id, [
                'kind' => $kind, 'title' => $title, 'body' => $body,
                'project_id' => $task->project_id, 'task_id' => $task->id,
            ]);
        }
    }

    public static function task(Task $task, string $kind, string $title, string $body, ?int $actorId = null): void
    {
        foreach (array_unique(array_filter([$task->assigned_to, $task->created_by])) as $userId) {
            $user = User::find($userId);
            if ($userId === $actorId || ! $user || ! $task->project?->isVisibleTo($user)) {
                continue;
            }
            self::send($userId, [
                'kind' => $kind, 'title' => $title, 'body' => $body,
                'project_id' => $task->project_id, 'task_id' => $task->id,
            ]);
        }
    }
}
