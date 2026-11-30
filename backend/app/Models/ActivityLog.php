<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Request;

class ActivityLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'project_id',
        'task_id',
        'action',
        'entity_type',
        'entity_id',
        'description',
        'properties',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'properties' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * Filter by an action *category* as sent by the frontends' filter pills
     * (created, updated, completed, status_changed, comment_added, …).
     *
     * Stored actions are entity-prefixed (task_created, project_updated,
     * comment_created, user_login…), so an exact match on the category never
     * hits. Anything not listed falls through to an exact match, so passing a
     * raw stored action name still works.
     */
    public function scopeActionCategory($query, string $category)
    {
        return match ($category) {
            // Entity lifecycle — comments have their own category.
            'created' => $query->where('action', 'like', '%\_created')->where('action', 'not like', 'comment\_%'),
            'updated' => $query->where('action', 'like', '%\_updated')->where('action', 'not like', 'comment\_%'),
            'deleted' => $query->where('action', 'like', '%\_deleted')->where('action', 'not like', 'comment\_%'),
            'completed' => $query->where('action', 'like', '%\_completed'),
            'comment_added' => $query->where('action', 'like', 'comment\_%'),
            // Status/priority moves are logged as task_updated/task_completed
            // and carry the from/to pair in properties.
            'status_changed' => $query->whereNotNull('properties->to_status'),
            'priority_changed' => $query->whereNotNull('properties->to_priority'),
            'login' => $query->where('action', 'user_login'),
            'logout' => $query->where('action', 'user_logout'),
            default => $query->where('action', $category),
        };
    }

    /**
     * Convenient static method to record an audit / activity log entry.
     */
    public static function record(
        string $action,
        string $description,
        ?Model $entity = null,
        array $properties = [],
        ?int $projectId = null,
        ?int $taskId = null,
        ?int $userId = null
    ): self {
        $user = auth()->user();
        $userId = $userId ?? ($user ? $user->id : null);

        $entityType = null;
        $entityId = null;
        if ($entity) {
            $entityType = strtolower(class_basename($entity));
            $entityId = $entity->getKey();

            if (! $projectId && isset($entity->project_id)) {
                $projectId = $entity->project_id;
            } elseif (! $projectId && $entity instanceof Project) {
                $projectId = $entity->id;
            }

            if (! $taskId && $entity instanceof Task) {
                $taskId = $entity->id;
            }
        }

        return self::create([
            'user_id' => $userId,
            'project_id' => $projectId,
            'task_id' => $taskId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'description' => $description,
            'properties' => ! empty($properties) ? $properties : null,
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent() ? substr(Request::userAgent(), 0, 500) : null,
        ]);
    }
}
