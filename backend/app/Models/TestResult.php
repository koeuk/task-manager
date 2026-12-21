<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestResult extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['case_snapshot' => 'array'];

    public function run()
    {
        return $this->belongsTo(TestRun::class, 'test_run_id');
    }

    public function steps()
    {
        return $this->hasMany(TestStepResult::class)->orderBy('position');
    }

    public function attachments()
    {
        return $this->hasMany(TestAttachment::class)->whereNull('removed_at');
    }

    public function bugs()
    {
        return $this->belongsToMany(Bug::class, 'bug_test_results')->withPivot('relation');
    }

    public function scopeLatestAttempts($query)
    {
        return $query->whereNotExists(fn ($q) => $q->from('test_results as newer')->whereColumn('newer.test_run_id', 'test_results.test_run_id')->whereColumn('newer.test_case_id', 'test_results.test_case_id')->whereColumn('newer.attempt_no', '>', 'test_results.attempt_no'));
    }
}
