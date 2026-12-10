<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'workspace_id',
        'owner_id',
        'name',
        'description',
        'color',
        'icon',
        'start_date',
        'due_date',
        'status',
    ];

    protected $casts = [
        'start_date' => 'date',
        'due_date' => 'date',
    ];

    public function taskLists()
    {
        return $this->hasMany(TaskList::class);
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members()
    {
        return $this->belongsToMany(User::class)->using(ProjectMember::class)->withPivot('role', 'permissions')->withTimestamps();
    }

    /**
     * Limit a query to the projects a user is allowed to see.
     *
     * Admins are deliberately unscoped: the admin panel talks to this same
     * controller and is expected to show every project in the system.
     */
    public function scopeVisibleTo($query, User $user)
    {
        if ($user->isAdmin()) {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('owner_id', $user->id)
                ->orWhereHas('members', fn ($m) => $m->where('users.id', $user->id));
        });
    }

    /** Whether the user may read this project. */
    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin()
            || $this->owner_id === $user->id
            || $this->members()->where('users.id', $user->id)->exists();
    }

    /** Project participants, plus the acting administrator for self-assignment. */
    public function assigneesFor(User $actor)
    {
        return collect([$actor->isAdmin() ? $actor : null, $this->owner])
            ->filter()->concat($this->members)->unique('id')->values();
    }

    public const PERMISSIONS = ['create_tasks', 'edit_tasks', 'delete_tasks', 'manage_columns', 'edit_project', 'manage_members'];

    public const EDITOR_PERMISSIONS = ['create_tasks', 'edit_tasks', 'delete_tasks', 'manage_columns', 'edit_project'];

    public function permissionsFor(User $user): array
    {
        if ($user->isAdmin() || $this->owner_id === $user->id) {
            return self::PERMISSIONS;
        }

        $member = $this->members()->where('users.id', $user->id)->first();
        if (! $member) {
            return [];
        }

        return $member->pivot->permissions ?? ($member->pivot->role === 'editor' ? self::EDITOR_PERMISSIONS : []);
    }

    public function isWritableBy(User $user, string $permission = 'edit_tasks'): bool
    {
        return in_array($permission, $this->permissionsFor($user), true);
    }
}
