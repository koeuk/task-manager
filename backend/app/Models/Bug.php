<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Bug extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['request_hash'];

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    public function results()
    {
        return $this->belongsToMany(TestResult::class, 'bug_test_results')->withPivot('relation');
    }
}
