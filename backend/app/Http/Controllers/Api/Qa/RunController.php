<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Bug;
use App\Models\Release;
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
        $data = request()->validate(['release_id' => 'nullable|integer|min:1', 'environment_id' => 'required_with:release_id|nullable|integer|min:1', 'candidate_revision' => 'required_with:release_id|nullable|integer|min:1', 'name' => 'required|string|max:255', 'build' => 'required|string|max:100', 'environment_label' => 'required|string|max:100', 'assigned_to' => 'nullable|integer|min:1', 'selected_case_ids' => 'required|array|list|max:1000', 'selected_case_ids.*' => 'required|integer|distinct', 'request_id' => $id ? 'prohibited' : 'required|uuid']);
        if (! $id && $existing = $this->replay(TestRun::class, $data, 'created_by')) {
            return $existing;
        }
        $run = $id ? $this->scoped(TestRun::class)->where('status', 'planned')->findOrFail($id) : new TestRun(['project_id' => $project, 'created_by' => auth()->id(), 'status' => 'planned']);
        if ($id) {
            $this->version($run);
        }
        if ($id && ($run->release_id != ($data['release_id'] ?? null))) {
            abort(409, 'A planned run cannot move between releases.');
        }
        if (empty($data['release_id'])) {
            unset($data['environment_id'],$data['candidate_revision']);
        }
        $run->fill($data);
        if ($run->release_id) {
            $this->releaseEntries($run);
        }
        $this->assignee($run->assigned_to);
        if (! $run->release_id) {
            $this->selection($run);
        }
        $run->save();
        $this->audit($run, 'run_planned');

        return $run->refresh();
    }

    private function releaseEntries(TestRun $run)
    {
        $release = $this->scoped(Release::class)->findOrFail($run->release_id);
        abort_unless($release->status === 'testing' && $release->candidate_revision === (int) $run->candidate_revision && $release->build === $run->build, 409, 'Choose the current candidate in testing.');
        $env = collect($release->environment_snapshot)->firstWhere('id', $run->environment_id);
        abort_unless($env && $env['name'] === $run->environment_label, 422, 'Select an environment in this candidate.');
        abort_unless($release->plan->status === 'approved', 409, 'Plan no longer active.');
        $run->test_plan_id = $release->test_plan_id;
        $entries = $release->plan->entries()->whereIn('test_case_id', $run->selected_case_ids)->get();
        abort_unless($entries->count() === count($run->selected_case_ids), 422, 'Select cases in the approved plan.');

        return $entries;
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
            if ($run->release_id) {
                $cases = $this->releaseEntries($run)->map(fn ($entry) => [
                    'snapshot' => $entry->case_snapshot, 'assigned_to' => $run->assigned_to ?? $entry->assigned_to,
                ]);
            } else {
                $cases = $this->selection($run)->load('steps')->map(fn ($case) => [
                    'snapshot' => $case->toArray(), 'assigned_to' => $run->assigned_to,
                ]);
            }
            $people = $this->project()->assigneesFor(request()->user())->pluck('id');
            $previous = $this->scoped(TestResult::class)->whereIn('test_case_id', $run->selected_case_ids)
                ->whereNotNull('finished_at')->whereHas('run', fn ($q) => $q->where('status', '!=', 'cancelled'))
                ->groupBy('test_case_id')->selectRaw('test_case_id, max(id) as previous_id')->pluck('previous_id', 'test_case_id');
            foreach ($cases as $case) {
                $snapshot = $case['snapshot'];
                abort_if($case['assigned_to'] && ! $people->contains($case['assigned_to']), 422, 'Select a current project tester.');
                $run->results()->create([
                    'project_id' => $project, 'test_case_id' => $snapshot['id'], 'attempt_no' => 1,
                    'case_revision' => $snapshot['revision'], 'case_snapshot' => $snapshot,
                    'assigned_to' => $case['assigned_to'], 'outcome' => 'not_run', 'retest_of_id' => $previous[$snapshot['id']] ?? null,
                ]);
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
