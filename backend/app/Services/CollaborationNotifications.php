<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Task;
use App\Models\User;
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
