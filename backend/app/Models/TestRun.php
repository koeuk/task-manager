<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestRun extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['selected_case_ids' => 'array'];

    protected $hidden = ['request_hash'];

    public function results()
    {
        return $this->hasMany(TestResult::class);
    }
}
