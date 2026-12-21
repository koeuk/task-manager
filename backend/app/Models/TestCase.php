<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TestCase extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['tags' => 'array'];

    public function steps()
    {
        return $this->hasMany(TestCaseStep::class)->orderBy('position');
    }
}
