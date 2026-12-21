<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Task;
use App\Models\TestCase;
use App\Models\TestSuite;
use Illuminate\Validation\Rule;

class LibraryController extends QaController
{
    public function suites()
    {
        return $this->scoped(TestSuite::class)->orderBy('name')->get();
    }

    public function suite(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_test_cases');
        $suite = $id ? $this->scoped(TestSuite::class)->findOrFail($id) : new TestSuite(['project_id' => $project, 'created_by' => auth()->id()]);
        $data = request()->validate(['name' => ['required', 'string', 'max:150', Rule::unique('test_suites')->where('project_id', $project)->ignore($suite->id)], 'description' => 'nullable|string|max:5000', 'archived' => 'sometimes|boolean']);
        if (isset($data['archived'])) {
            $suite->archived_at = $data['archived'] ? now() : null;
            unset($data['archived']);
        }
        $suite->fill($data)->save();
        $this->audit($suite, 'suite_saved');

        return $suite;
    }

    public function cases()
    {
        $q = $this->scoped(TestCase::class);
        foreach (['suite_id', 'status', 'priority', 'type', 'task_id'] as $field) {
            if (request()->filled($field)) {
                $q->where($field, request()->string($field)->toString());
            }
        }
        if (request()->filled('tag')) {
            $q->whereJsonContains('tags', request()->string('tag')->toString());
        }
        if (request()->filled('q')) {
            $q->where('title', 'like', '%'.request()->string('q').'%');
        }

        return $q->latest('id')->paginate(25);
    }

    public function show(int $project, int $id)
    {
        return $this->scoped(TestCase::class)->with('steps')->findOrFail($id);
    }

    public function save(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_test_cases');
        $data = request()->validate(['title' => 'required|string|max:255', 'suite_id' => 'required|integer', 'task_id' => 'nullable|integer', 'type' => 'required|string|max:50', 'priority' => 'required|in:low,medium,high,critical', 'preconditions' => 'nullable|string|max:5000', 'tags' => 'nullable|array|max:20', 'tags.*' => 'string|max:50', 'steps' => 'required|array|list|max:100', 'steps.*' => 'array:action,expected_result,test_data', 'steps.*.action' => 'required|string|max:5000', 'steps.*.expected_result' => 'required|string|max:5000', 'steps.*.test_data' => 'nullable|string|max:5000']);
        $this->scoped(TestSuite::class)->whereNull('archived_at')->findOrFail($data['suite_id']);
        if (isset($data['task_id'])) {
            $this->scoped(Task::class)->findOrFail($data['task_id']);
        }
        $case = $id ? $this->scoped(TestCase::class)->findOrFail($id) : new TestCase(['project_id' => $project, 'created_by' => auth()->id(), 'revision' => 1]);
        if ($id) {
            $this->version($case);
            abort_unless(in_array($case->status, ['draft', 'approved']), 409, 'Return the case to draft before editing.');
            if ($case->status === 'approved') {
                $case->revision++;
            }
            $case->steps()->delete();
        }
        $steps = $data['steps'];
        unset($data['steps']);
        $case->fill($data + ['status' => 'draft', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null])->save();
        foreach ($steps as $i => $step) {
            $case->steps()->create($step + ['position' => $i + 1]);
        }
        $this->audit($case, 'case_saved');

        return $case->refresh()->load('steps');
    }

    public function review(int $project, int $id, string $action)
    {
        $case = $this->scoped(TestCase::class)->findOrFail($id);
        $review = in_array($action, ['approve', 'return']);
        $this->requirePermissions($review ? 'approve_test_cases' : 'manage_test_cases');
        $this->version($case);
        [$from,$to] = match ($action) {
            'submit' => [['draft'], 'in_review'],'approve' => [['in_review'], 'approved'],'return' => [['in_review'], 'draft'],'archive' => [['draft', 'approved'], 'deprecated']
        };
        abort_unless(in_array($case->status, $from), 409, 'Invalid case transition.');
        if ($review) {
            $data = request()->validate(['review_note' => ($action === 'return' ? 'required' : 'nullable').'|string|max:2000']);
            $case->fill(['reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null]);
        }
        $case->status = $to;
        $case->save();
        $this->audit($case, 'case_'.$to, $review ? $case->created_by : $this->project()->owner_id);

        return $case;
    }
}
