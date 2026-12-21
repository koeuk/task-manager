<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Requirement extends Model
{
    protected $guarded = ['id'];

    public function cases()
    {
        return $this->belongsToMany(TestCase::class, 'test_case_requirements')->withPivot('requirement_revision', 'case_revision');
    }
}
