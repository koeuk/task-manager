<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QaAutomation extends Model
{
    public const GRANTS = ['view_qa', 'manage_automation', 'manage_test_runs', 'execute_tests'];

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected $casts = ['allow_releases' => 'boolean', 'next_due_at' => 'datetime', 'queued_at' => 'datetime', 'last_import_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function plan()
    {
        return $this->belongsTo(TestPlan::class, 'test_plan_id');
    }

    public function environment()
    {
        return $this->belongsTo(TestEnvironment::class, 'environment_id');
    }

    public function available(): bool
    {
        return ! $this->revoked_at && $this->creator && $this->project
            && ! array_diff(self::GRANTS, $this->project->permissionsFor($this->creator))
            && $this->plan?->status === 'approved' && $this->plan->project_id === $this->project_id
            && $this->environment && ! $this->environment->archived_at
            && $this->environment->project_id === $this->project_id
            && $this->environment_version === $this->environment->lock_version;
    }
}
