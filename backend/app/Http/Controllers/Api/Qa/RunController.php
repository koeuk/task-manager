<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Bug;
use App\Models\TestCase;
use App\Models\TestResult;
use App\Models\TestRun;
use App\Models\TestSuite;

class RunController extends QaController
{
    public function index()
    {
        return $this->scoped(TestRun::class)->latest('id')->paginate(25);
    }

    public function show(int $project, int $id)
    {
        $run = $this->scoped(TestRun::class)->findOrFail($id);
        $q = $run->results()->latestAttempts();
        if (request()->filled('outcome')) {
            $q->where('outcome', request()->string('outcome')->toString());
        }

        return ['run' => $run, 'results' => $q->orderBy('test_case_id')->paginate(25)];
    }

    public function save(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_test_runs');
        $data = request()->validate(['name' => 'required|string|max:255', 'build' => 'required|string|max:100', 'environment_label' => 'required|string|max:100', 'assigned_to' => 'nullable|integer|min:1', 'selected_case_ids' => 'required|array|list|max:1000', 'selected_case_ids.*' => 'required|integer|distinct', 'request_id' => $id ? 'prohibited' : 'required|uuid']);
        if (! $id && $existing = $this->replay(TestRun::class, $data, 'created_by')) {
            return $existing;
        }
        $run = $id ? $this->scoped(TestRun::class)->where('status', 'planned')->findOrFail($id) : new TestRun(['project_id' => $project, 'created_by' => auth()->id(), 'status' => 'planned']);
        if ($id) {
            $this->version($run);
        }
        $run->fill($data);
        $this->assignee($run->assigned_to);
        $this->selection($run);
        $run->save();
        $this->audit($run, 'run_planned');

        return $run->refresh();
    }

    private function selection(TestRun $run)
    {
        $cases = $this->scoped(TestCase::class)->whereIn('id', $run->selected_case_ids)->where('status', 'approved')
            ->whereIn('suite_id', $this->scoped(TestSuite::class)->whereNull('archived_at')->select('id'))->get();
        abort_if($cases->count() !== count($run->selected_case_ids), 422, 'Select approved cases in active suites.');

        return $cases;
    }

    public function transition(int $project, int $id, string $action)
    {
        $this->requirePermissions('manage_test_runs');
        $run = $this->scoped(TestRun::class)->findOrFail($id);
        $this->version($run);
        if ($action === 'start') {
            abort_unless($run->status === 'planned', 409, 'Run already started or cancelled.');
            $this->assignee($run->assigned_to);
            $cases = $this->selection($run)->load('steps');
            $previous = $this->scoped(TestResult::class)->whereIn('test_case_id', $cases->modelKeys())
                ->whereNotNull('finished_at')->whereHas('run', fn ($q) => $q->where('status', '!=', 'cancelled'))
                ->groupBy('test_case_id')->selectRaw('test_case_id, max(id) as previous_id')->pluck('previous_id', 'test_case_id');
            foreach ($cases as $case) {
                $run->results()->create(['project_id' => $project, 'test_case_id' => $case->id, 'attempt_no' => 1, 'case_revision' => $case->revision, 'case_snapshot' => $case->toArray(), 'assigned_to' => $run->assigned_to, 'outcome' => 'not_run', 'retest_of_id' => $previous[$case->id] ?? null]);
            }
            $run->status = 'active';
            $run->started_at = now();
        } else {
            abort_unless(in_array($run->status, ['planned', 'active']), 409, 'Run already closed.');
            if ($action === 'complete') {
                abort_if($run->status !== 'active' || $run->results()->latestAttempts()->whereNull('finished_at')->exists(), 409, 'Finish every case first.');
                $run->status = 'completed';
            } else {
                abort_if($this->scoped(Bug::class)->whereIn('verified_result_id', $run->results()->select('id'))->exists(), 409, 'This run contains evidence for a verified bug.');
                $run->cancellation_reason = request()->validate(['reason' => 'required|string|max:2000'])['reason'];
                $run->status = 'cancelled';
            }
            $run->ended_at = now();
        }
        $run->save();
        $this->audit($run, 'run_'.$run->status, $run->assigned_to);

        return $run;
    }
}
