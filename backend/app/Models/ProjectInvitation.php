<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectInvitation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['expires_at' => 'datetime', 'permissions' => 'array'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }
}
