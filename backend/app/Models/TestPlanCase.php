<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestPlanCase extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    public $incrementing = false;

    protected $casts = ['required' => 'boolean', 'case_snapshot' => 'array'];
}
