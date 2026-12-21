<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestPlan extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['scope_snapshot' => 'array'];

    public function entries()
    {
        return $this->hasMany(TestPlanCase::class)->orderBy('test_case_id');
    }
}
