<?php

namespace App\Services\Qa;

use App\Models\ActivityLog;
use App\Models\Bug;
use App\Models\Release;
use App\Models\Requirement;
use App\Models\TestEnvironment;
use App\Models\TestResult;

class ReleaseReadiness
{
    public function evaluate(Release $release): array
    {
        if ($release->status === 'released') {
            return array_replace($release->decision_snapshot['report'], ['state' => 'released']);
        }
        $plan = $release->plan;
        $blockers = [];
        if ($plan->status !== 'approved') {
            $blockers[] = 'Choose an approved test plan.';
        }
        $entries = $plan->entries;
        $required = $entries->where('required', true)->pluck('test_case_id');
        if (! $required->count() || ! $release->required_environment_ids) {
            $blockers[] = 'Missing required cases or environments.';
        }
        $envs = TestEnvironment::where('project_id', $release->project_id)->whereIn('id', $release->required_environment_ids)->get()->keyBy('id');
        $runs = $release->runs()->where('candidate_revision', $release->candidate_revision)
            ->where('build', $release->build)->where('test_plan_id', $plan->id)
            ->whereIn('status', ['active', 'completed'])->orderByDesc('started_at')->orderByDesc('id')->get();
        $results = TestResult::whereIn('test_run_id', $runs->modelKeys())->latestAttempts()
            ->with('attachments:id,test_result_id')->get(['id', 'test_run_id', 'test_case_id', 'case_revision', 'outcome', 'lock_version'])
            ->groupBy('test_run_id');
        // A newer pending attempt supersedes an earlier pass for the same case and environment.
        $latest = [];
        foreach ($runs as $run) {
            foreach ($results->get($run->id, []) as $result) {
                $latest[$run->environment_id][$result->test_case_id] ??= [$run, $result];
            }
        }
        $matrix = [];
        $failed = [];
        foreach ($release->environment_snapshot as $env) {
            $current = $envs->get($env['id']);
            if (! $current || $current->archived_at || $current->lock_version !== $env['lock_version']) {
                $blockers[] = "Environment {$env['name']} changed. Update the candidate.";
            }
            foreach ($entries as $entry) {
                $id = $entry->test_case_id;
                [$run,$result] = $latest[$env['id']][$id] ?? [null, null];
                $passed = $run?->status === 'completed' && $result->case_revision === $entry->case_revision && $result->outcome === 'passed';
                $matrix[] = ['environment' => $env['name'], 'environment_id' => $env['id'], 'case_id' => $id,
                    'title' => $entry->case_snapshot['title'], 'revision' => $entry->case_revision, 'required' => $entry->required,
                    'run_id' => $run?->id, 'run_status' => $run?->status, 'result_id' => $result?->id,
                    'outcome' => $result?->outcome ?? 'not_run', 'passed' => $passed,
                    'attachment_ids' => $result?->attachments->pluck('id')->sort()->values()->all() ?? []];
                if (! $passed && $entry->required) {
                    $failed[$id] = true;
                    $blockers[] = "TC-$id needs a passing completed run on {$env['name']}.";
                }
            }
        }
        $requirements = Requirement::where('project_id', $release->project_id)->whereIn('id', array_column($plan->scope_snapshot, 'id'))->get()->keyBy('id');
        $coverage = [];
        foreach ($plan->scope_snapshot as $req) {
            $now = $requirements->get($req['id']);
            $current = $now?->status === 'active' && $now->revision === $req['revision'];
            $links = array_values(array_intersect($req['case_ids'], $required->all()));
            if (! $current) {
                $blockers[] = "REQ-{$req['id']} changed. Approve a revised plan.";
            }
            if (! $links) {
                $blockers[] = "REQ-{$req['id']} lacks a required case.";
            }
            $coverage[] = ['id' => $req['id'], 'title' => $req['title'], 'criteria' => $req['acceptance_criteria'], 'revision' => $req['revision'], 'case_ids' => $links,
                'covered' => $current && count($links) > 0, 'verified' => $current && count($links) > 0 && ! array_intersect($links, array_keys($failed))];
        }
        if (! $coverage) {
            $blockers[] = 'Missing requirements.';
        }
        // Keep unresolved defects across candidate revisions and cancelled runs.
        $bugs = Bug::where('project_id', $release->project_id)->where(fn ($q) => $q->where('release_id', $release->id)
            ->orWhereHas('results.run', fn ($r) => $r->where('release_id', $release->id)))
            ->with(['task:id,title', 'results' => fn ($q) => $q->select(['test_results.id', 'test_results.test_case_id', 'test_results.outcome'])->orderBy('test_results.id')])
            ->orderBy('id')->get();
        $risks = [];
        $defects = [];
        foreach ($bugs as $bug) {
            $defects[] = ['id' => $bug->id, 'title' => $bug->task->title, 'severity' => $bug->severity, 'status' => $bug->status, 'revision' => $bug->lock_version,
                'fixed_build' => $bug->fixed_build, 'affected_build' => $bug->affected_build,
                'results' => $bug->results->map(fn ($r) => $r->only(['id', 'test_case_id', 'outcome']))->all()];
            if (in_array($bug->status, ['closed', 'duplicate', 'rejected'])) {
                continue;
            }
            if (in_array($bug->severity, ['blocker', 'critical'])) {
                $blockers[] = "Resolve {$bug->severity} BUG-{$bug->id}.";
            } else {
                $risks[] = $bug->id;
            }
        }
        $report = ['version' => $release->version, 'build' => $release->build, 'candidate_revision' => $release->candidate_revision,
            'plan_id' => $plan->id, 'plan_name' => $plan->name, 'matrix' => $matrix, 'coverage' => $coverage, 'bugs' => $defects,
            'risks' => $risks, 'blockers' => $blockers, 'uat_required' => $release->uat_required];
        $report['fingerprint'] = hash('sha256', json_encode($report, JSON_THROW_ON_ERROR));
        $decision = $release->decisions()->where('candidate_revision', $release->candidate_revision)->first();
        $valid = $decision && $decision->evidence_snapshot['fingerprint'] === $report['fingerprint'];
        if ($release->status === 'awaiting_uat' && $decision && $decision->id <= ($release->decision_snapshot['after_decision_id'] ?? 0)) {
            $valid = false;
        }
        $report['uat'] = $valid ? $decision->decision : ($decision ? 'outdated' : 'pending');
        $report['uat_id'] = $valid ? $decision->id : null;
        $report['ready'] = ! $blockers && (! $release->uat_required || ($report['uat'] === 'approved' && in_array($release->status, ['awaiting_uat', 'approved'])));
        $report['state'] = match (true) {
            in_array($release->status, ['draft', 'cancelled', 'approved']) => $release->status,
            count($blockers) > 0 => 'blocked',
            $report['ready'] => 'ready for approval',
            $release->status === 'awaiting_uat' => 'awaiting UAT',
            default => 'testing',
        };

        return $report;
    }

    public function reset(Release $release): void
    {
        $release->status = 'testing';
        $release->approved_by = $release->approved_at = $release->decision_snapshot = null;
    }

    // Called inside the project write transaction so reverting an edit cannot revive approval.
    public function invalidateChanged(int $project): void
    {
        $releases = Release::where('project_id', $project)->whereIn('status', ['awaiting_uat', 'approved'])->get();
        foreach ($releases as $release) {
            $report = $this->evaluate($release);
            if ($release->decision_snapshot['fingerprint'] === $report['fingerprint']) {
                continue;
            }
            $this->reset($release);
            $release->lock_version++;
            $release->save();
            ActivityLog::record('qa_approval_invalidated','Release evidence changed',$release,[],$project);
        }
    }
}
