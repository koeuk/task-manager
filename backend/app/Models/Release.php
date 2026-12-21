<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Release extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['required_environment_ids' => 'array', 'environment_snapshot' => 'array', 'decision_snapshot' => 'array', 'decision_history' => 'array', 'uat_required' => 'boolean'];

    public function plan()
    {
        return $this->belongsTo(TestPlan::class, 'test_plan_id');
    }

    public function decisions()
    {
        return $this->hasMany(UatApproval::class)->latest('id');
    }

    public function runs()
    {
        return $this->hasMany(TestRun::class);
    }
}
