<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Requirement;
use App\Models\Task;
use App\Models\TestCase;
use App\Models\TestEnvironment;
use App\Models\TestPlan;
use App\Models\TestResult;
use App\Models\TestSuite;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlanningController extends QaController
{
    public function catalog()
    {
        return $this->scoped(TestCase::class)->where('status', 'approved')
            ->whereIn('suite_id', $this->scoped(TestSuite::class)->whereNull('archived_at')->select('id'))
            ->orderBy('title')->get(['id', 'title', 'revision', 'tags']);
    }

    public function requirements()
    {
        return $this->scoped(Requirement::class)->with('cases:id,title,revision,status')->latest('id')->get();
    }

    public function requirement(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_test_plans');
        $row = $id ? $this->scoped(Requirement::class)->findOrFail($id) : new Requirement(['project_id' => $project, 'created_by' => auth()->id(), 'revision' => 1]);
        if ($id) {
            $this->version($row);
        }
        $data = request()->validate([
            'title' => 'required|string|max:255', 'task_id' => 'nullable|integer',
            'description' => 'nullable|string|max:5000', 'acceptance_criteria' => 'required|string|max:10000',
            'priority' => 'required|in:low,medium,high,critical', 'status' => 'required|in:active,archived',
            'case_ids' => 'sometimes|array|list|max:1000', 'case_ids.*' => 'required|integer|distinct',
        ]);
        if (isset($data['task_id'])) {
            $this->scoped(Task::class)->findOrFail($data['task_id']);
        }
        $ids = $data['case_ids'] ?? null;
        unset($data['case_ids']);
        $row->fill($data);
        if ($id && $row->isDirty(['title', 'description', 'acceptance_criteria', 'status'])) {
            $row->revision++;
        }
        $row->save();
        // Supplying case_ids explicitly confirms coverage against the current revisions.
        if ($ids !== null) {
            $cases = $this->approvedCases($ids);
            $row->cases()->sync($cases->mapWithKeys(fn ($case) => [$case->id => [
                'requirement_revision' => $row->revision, 'case_revision' => $case->revision,
            ]])->all());
        }
        $this->audit($row, 'requirement_saved');

        return $row->refresh()->load('cases:id,title,revision,status');
    }

    private function approvedCases(array $ids)
    {
        $cases = $this->scoped(TestCase::class)->whereIn('id', $ids)->where('status', 'approved')
            ->whereIn('suite_id', $this->scoped(TestSuite::class)->whereNull('archived_at')->select('id'))->orderBy('id')->get();
        abort_unless($cases->count() === count($ids), 422, 'Choose approved cases from active suites in this project.');

        return $cases;
    }

    public function environments()
    {
        return $this->scoped(TestEnvironment::class)->orderBy('name')->get();
    }

    public function environment(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_test_plans');
        $env = $id ? $this->scoped(TestEnvironment::class)->findOrFail($id) : new TestEnvironment(['project_id' => $project]);
        if ($id) {
            $this->version($env);
        }
        $data = request()->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('test_environments')->where('project_id', $project)->ignore($env->id)],
            'base_url' => 'nullable|url:http,https|max:2048', 'description' => 'nullable|string|max:5000', 'archived' => 'sometimes|boolean',
        ]);
        if (isset($data['base_url'])) {
            $url = parse_url($data['base_url']);
            abort_if(! $url || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url)), 422, 'Use a base URL without credentials, query or fragment.');
        }
        if (isset($data['archived'])) {
            $env->archived_at = $data['archived'] ? now() : null;
            unset($data['archived']);
        }
        $env->fill($data)->save();
        $this->audit($env, 'environment_saved');

        return $env->refresh();
    }

    public function plans()
    {
        return $this->scoped(TestPlan::class)->with('entries:test_plan_id,test_case_id,case_revision,required,assigned_to')->latest('id')->get();
    }

    public function show(int $project, int $id)
    {
        return $this->scoped(TestPlan::class)->with('entries')->findOrFail($id);
    }

    public function plan(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_test_plans');
        $plan = $id ? $this->scoped(TestPlan::class)->findOrFail($id) : new TestPlan(['project_id' => $project, 'status' => 'draft', 'owner_id' => auth()->id()]);
        if ($id) {
            $this->version($plan);
            abort_unless($plan->status === 'draft', 409, 'Clone an approved plan to change its scope.');
        }
        $data = request()->validate([
            'name' => 'required|string|max:255', 'scope' => 'required|string|max:5000',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d',
            'requirement_ids' => 'required|array|list|max:1000', 'requirement_ids.*' => 'required|integer|distinct',
            'cases' => 'required|array|list|max:1000', 'cases.*' => 'array:id,required,assigned_to',
            'cases.*.id' => 'required|integer|distinct', 'cases.*.required' => 'required|boolean', 'cases.*.assigned_to' => 'nullable|integer|min:1',
        ]);
        if (isset($data['starts_on'],$data['ends_on'])) {
            abort_if($data['starts_on'] > $data['ends_on'], 422, 'End date precedes start date.');
        }
        $cases = collect($data['cases'])->keyBy('id');
        $requirements = $data['requirement_ids'];
        unset($data['cases'],$data['requirement_ids']);
        $plan->fill($data);
        $this->snapshot($plan, $requirements, $cases);
        $this->audit($plan, 'plan_saved');

        return $plan->refresh()->load('entries');
    }

    private function snapshot(TestPlan $plan, array $ids, $choices): void
    {
        $cases = $this->approvedCases($choices->keys()->all())->load('steps');
        $requirements = $this->scoped(Requirement::class)->whereIn('id', $ids)->where('status', 'active')
            ->with('cases:id,revision')->orderBy('id')->get();
        abort_unless($requirements->count() === count($ids), 422, 'Select active project requirements.');
        $plan->scope_snapshot = $requirements->map(function ($req) use ($choices) {
            $links = $req->cases->filter(fn ($case) => $choices->has($case->id)
                && $case->pivot->case_revision === $case->revision && $case->pivot->requirement_revision === $req->revision);

            return $req->attributesToArray() + ['case_ids' => $links->pluck('id')->sort()->values()->all()];
        })->all();
        $plan->save();
        $plan->entries()->delete();
        $people = $this->project()->assigneesFor(request()->user())->pluck('id');
        foreach ($cases as $case) {
            $choice = $choices[$case->id];
            $assigned = $choice['assigned_to'] ?? null;
            abort_if($assigned && ! $people->contains($assigned), 422, 'Invalid tester.');
            $links = collect($plan->scope_snapshot)->filter(fn ($r) => in_array($case->id, $r['case_ids']))->pluck('id')->values();
            $plan->entries()->create([
                'test_case_id' => $case->id, 'case_revision' => $case->revision, 'required' => $choice['required'],
                'assigned_to' => $assigned, 'case_snapshot' => $case->toArray() + ['requirement_ids' => $links->all()],
            ]);
        }
    }

    public function transition(int $project, int $id, string $action)
    {
        $this->requirePermissions('manage_test_plans');
        $plan = $this->show($project, $id);
        $this->version($plan);
        if ($action === 'approve') {
            abort_unless($plan->status === 'draft' && $plan->entries->contains('required', true), 409, 'A draft needs at least one required case.');
            $choices = $plan->entries->keyBy('test_case_id');
            $before = $plan->scope_snapshot;
            $this->snapshot($plan, array_column($before, 'id'), $choices);
            abort_if($before != $plan->scope_snapshot || $plan->entries()->get()->contains(fn ($e) => $choices[$e->test_case_id]->case_revision !== $e->case_revision), 409, 'Plan inputs changed. Review and save the draft before approval.');
            $plan->approved_at = now();
            $plan->approved_by = auth()->id();
            $plan->status = 'approved';
        } else {
            abort_if($plan->status === 'archived', 409);
            $plan->status = 'archived';
        }
        $plan->save();
        $this->audit($plan, 'plan_'.$plan->status);

        return $plan->refresh();
    }

    public function coverage()
    {
        $rows = $this->requirements()->where('status', 'active')->values();
        $latest = $this->scoped(TestResult::class)->whereHas('run', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->selectRaw('max(id) as id')->groupBy('test_case_id');
        $results = $this->scoped(TestResult::class)->whereIn('id', $latest)->get(['id', 'test_case_id', 'case_revision', 'outcome'])->keyBy('test_case_id');
        $openBugs = DB::table('bug_test_results as links')
            ->join('test_results as results', 'links.test_result_id', '=', 'results.id')
            ->join('bugs', 'bugs.id', '=', 'links.bug_id')
            ->where('results.project_id', $this->project()->id)->where('bugs.project_id', $this->project()->id)
            ->whereNotIn('bugs.status', ['closed', 'duplicate', 'rejected'])
            ->distinct()->get(['results.test_case_id', 'links.bug_id'])->groupBy('test_case_id');

        return $rows->map(function ($req) use ($results, $openBugs) {
            $links = $req->cases->map(function ($case) use ($req, $results, $openBugs) {
                $result = $results->get($case->id);

                return ['id' => $case->id, 'title' => $case->title, 'revision' => $case->revision,
                    'current' => $case->status === 'approved' && $case->revision === $case->pivot->case_revision && $req->revision === $case->pivot->requirement_revision,
                    'result_id' => $result?->id, 'outcome' => $result?->case_revision === $case->revision ? $result->outcome : 'not_run',
                    'bug_ids' => $openBugs->get($case->id)?->pluck('bug_id') ?? []];
            });

            return ['id' => $req->id, 'title' => $req->title, 'revision' => $req->revision, 'covered' => $links->contains('current',true), 'cases' => $links];
        });
    }
}
