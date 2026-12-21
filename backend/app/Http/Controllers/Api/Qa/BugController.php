<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Bug;
use App\Models\Release;
use App\Models\TestResult;
use App\Services\CollaborationNotifications;

class BugController extends QaController
{
    private const PATHS = [
        'new' => ['confirmed', 'duplicate', 'rejected'],
        'confirmed' => ['in_progress', 'duplicate', 'rejected'],
        'in_progress' => ['ready_for_retest'],
        'ready_for_retest' => ['verified', 'reopened'],
        'verified' => ['closed', 'reopened'],
        'closed' => ['reopened'],
        'reopened' => ['in_progress', 'duplicate', 'rejected'],
    ];

    private const FIELDS = ['severity' => 'required|in:trivial,minor,major,critical,blocker', 'priority' => 'required|in:low,medium,high,critical', 'assigned_to' => 'nullable|integer|min:1'];

    public function index()
    {
        $q = $this->scoped(Bug::class)->with('task');
        foreach (['status', 'severity', 'affected_build'] as $key) {
            if (request()->filled($key)) {
                $q->where($key, request()->string($key)->toString());
            }
        }
        if (request()->filled('q')) {
            $q->whereHas('task', fn ($q) => $q->where('title', 'like', '%'.request()->string('q').'%'));
        }

        return $q->latest('id')->paginate(25);
    }

    public function show(int $project, int $id)
    {
        return $this->scoped(Bug::class)->with(['task', 'results.run'])->findOrFail($id);
    }

    private function result(int $id, string $outcome): TestResult
    {
        $r = $this->scoped(TestResult::class)->with('run')->findOrFail($id);
        abort_if($r->outcome !== $outcome || $r->run->status === 'cancelled', 422, 'Select a matching finalized result.');

        return $r;
    }

    private function attach(Bug $bug, TestResult $result, string $relation): void
    {
        $bug->results()->syncWithoutDetaching([$result->id => ['linked_by' => auth()->id(), 'relation' => $relation, 'created_at' => now(), 'updated_at' => now()]]);
    }

    public function create(int $project)
    {
        $this->requirePermissions('report_bugs', 'create_tasks');
        $data = request()->validate(self::FIELDS + ['release_id' => 'nullable|integer|min:1', 'request_id' => 'required|uuid', 'title' => 'required|string|max:255', 'test_result_id' => 'nullable|integer|min:1', 'reproduction' => 'required|string|max:10000', 'expected_result' => 'required|string|max:10000', 'actual_result' => 'required|string|max:10000', 'affected_build' => 'required_without:test_result_id|nullable|string|max:100', 'environment_label' => 'required_without:test_result_id|nullable|string|max:100']);
        if ($existing = $this->replay(Bug::class, $data, 'reported_by')) {
            return ['bug' => $existing->load('task')];
        }
        $this->assignee($data['assigned_to'] ?? null);
        if (isset($data['test_result_id'])) {
            $r = $this->result($data['test_result_id'], 'failed');
            $data['affected_build'] = $r->run->build;
            $data['environment_label'] = $r->run->environment_label;
        }
        if (isset($data['release_id'])) {
            $this->scoped(Release::class)->findOrFail($data['release_id']);
        }
        $task = $this->project()->tasks()->create(['created_by' => auth()->id(), 'status' => 'todo', 'title' => $data['title'], 'assigned_to' => $data['assigned_to'] ?? null, 'priority' => $data['priority']]);
        unset($data['assigned_to'],$data['priority'],$data['title'],$data['test_result_id']);
        $bug = Bug::create($data + ['project_id' => $project, 'task_id' => $task->id, 'reported_by' => auth()->id(), 'status' => 'new']);
        if (isset($r)) {
            $this->attach($bug, $r, 'discovery');
        }
        $this->audit($bug, 'bug_created');
        CollaborationNotifications::task($task, 'assignment', 'Bug reported', $task->title, auth()->id());

        return response()->json(['bug' => $bug->refresh()->load('task'), 'linked_result_ids' => isset($r) ? [$r->id] : []], 201);
    }

    public function edit(int $project, int $id)
    {
        $this->requirePermissions('manage_bugs', 'edit_tasks');
        $bug = $this->scoped(Bug::class)->findOrFail($id);
        $this->version($bug);
        $data = request()->validate(self::FIELDS);
        $this->assignee($data['assigned_to'] ?? null);
        $bug->severity = $data['severity'];
        unset($data['severity']);
        $bug->task()->lockForUpdate()->firstOrFail()->update($data);
        $bug->save();
        $this->audit($bug, 'bug_updated', $bug->task->assigned_to);

        return $bug->load('task');
    }

    public function link(int $project, int $id)
    {
        $this->requirePermissions('report_bugs');
        $bug = $this->scoped(Bug::class)->findOrFail($id);
        abort_if(in_array($bug->status, ['duplicate', 'rejected', 'closed', 'verified']), 409, 'Choose an open bug.');
        $r = $this->result(request()->integer('test_result_id'), 'failed');
        abort_if($bug->results()->whereKey($r->id)->exists(), 409, 'Already linked.');
        $this->attach($bug, $r, 'discovery');
        $this->audit($bug, 'bug_linked');

        return $bug;
    }

    public function transition(int $project, int $id)
    {
        $bug = $this->scoped(Bug::class)->findOrFail($id);
        $data = request()->validate(['status' => 'required|string', 'fixed_build' => 'nullable|string|max:100', 'test_result_id' => 'nullable|integer', 'duplicate_of_id' => 'nullable|integer', 'resolution_note' => 'nullable|string|max:5000']);
        $to = $data['status'];
        $permission = match ($to) {
            'verified','closed','reopened' => 'verify_bugs','in_progress','ready_for_retest' => 'fix_bugs',default => 'manage_bugs'
        };
        $this->requirePermissions($permission, 'edit_tasks');
        $this->version($bug);
        abort_unless(in_array($to, self::PATHS[$bug->status] ?? []), 409, 'Invalid bug transition.');
        $task = $bug->task()->lockForUpdate()->firstOrFail();
        if ($permission === 'fix_bugs') {
            abort_unless($task->assigned_to === auth()->id(), 403, 'Only the assigned developer can submit a fix.');
        }
        if (in_array($to, ['duplicate', 'rejected'])) {
            abort_if(empty($data['resolution_note']), 422, 'Give a resolution reason.');
            $bug->resolution_note = $data['resolution_note'];
            if ($to === 'duplicate') {
                $canonical = $this->scoped(Bug::class)->whereNotIn('status', ['duplicate', 'rejected'])->findOrFail($data['duplicate_of_id'] ?? 0);
                abort_if($canonical->id === $id, 422);
                $bug->duplicate_of_id = $canonical->id;
            }
        }
        if ($to === 'ready_for_retest') {
            abort_if(empty($data['fixed_build']), 422, 'Provide the fixed build.');
            $bug->fixed_build = $data['fixed_build'];
        }
        if (in_array($to, ['verified', 'reopened'])) {
            $pass = $to === 'verified';
            $r = $this->result($data['test_result_id'] ?? 0, $pass ? 'passed' : 'failed');
            abort_unless($this->scoped(TestResult::class)->latestAttempts()->whereKey($r->id)->exists(), 422, 'Use the latest attempt.');
            $discoveries = $bug->results()->wherePivot('relation', 'discovery')->get();
            if ($pass) {
                abort_if($r->run->build !== $bug->fixed_build || $r->run->environment_label !== $bug->environment_label, 422, 'Check the fixed build and environment.');
                abort_if($discoveries->isNotEmpty() && ! $discoveries->contains('test_case_id', $r->test_case_id), 422, 'Retest an affected case.');
                abort_if($bug->results()->whereKey($r->id)->exists(), 422, 'Use fresh evidence for each verification.');
                $bug->verified_result_id = $r->id;
                $bug->verified_by = auth()->id();
                $bug->verified_at = now();
            } else {
                abort_if($bug->results()->whereKey($r->id)->exists(), 422, 'Use a new failed attempt.');
                $bug->verified_result_id = null;
                $bug->verified_by = $bug->verified_at = null;
            }
            $this->attach($bug, $r, 'verification');
        }
        if ($to === 'closed') {
            $valid = $this->scoped(TestResult::class)->latestAttempts()
                ->whereKey($bug->verified_result_id)->where('outcome', 'passed')
                ->whereHas('run', fn ($q) => $q->where('status', '!=', 'cancelled'))->exists();
            abort_unless($valid, 409, 'Verification evidence is no longer current.');
        }
        $status = match ($to) {
            'confirmed','reopened' => 'todo','in_progress' => 'in_progress','ready_for_retest','verified' => 'review',default => 'completed'
        };
        abort_if($status === 'completed' && $task->dependencies()->where('status', '!=', 'completed')->exists(), 422, 'Complete blocking tasks first.');
        $task->update(['status' => $status, 'completed_at' => $status === 'completed' ? now() : null]);
        $bug->status = $to;
        $bug->save();
        $this->audit($bug, 'bug_'.$to, $to === 'ready_for_retest' ? $bug->reported_by : $task->assigned_to);

        return $bug->load('task');
    }
}
