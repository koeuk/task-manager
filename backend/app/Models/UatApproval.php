<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UatApproval extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['evidence_snapshot' => 'array'];
}
