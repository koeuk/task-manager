<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppNotification extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['dedupe_key', 'user_id'];

    protected $casts = ['read_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function invitation()
    {
        return $this->belongsTo(ProjectInvitation::class, 'invitation_id');
    }

    public function scopeVisibleTo($query, User $user)
    {
        return $query->where('user_id', $user->id)->where(function ($q) use ($user) {
            $q->whereHas('project', fn ($p) => $p->visibleTo($user))
                ->orWhereHas('invitation', fn ($i) => $i->where('status', 'pending')->where('expires_at', '>', now()));
        });
    }
}
