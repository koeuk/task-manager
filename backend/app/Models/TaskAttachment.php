<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskAttachment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path', 'disk'];
}
