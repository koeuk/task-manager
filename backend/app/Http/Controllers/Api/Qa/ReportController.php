<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Bug;
use App\Models\TestCase;
use App\Models\TestResult;
use App\Models\TestRun;

class ReportController extends QaController
{
    private function results()
    {
        $q = $this->scoped(TestResult::class)->latestAttempts();
        if (request()->filled('run_id')) {
            $run = $this->scoped(TestRun::class)->findOrFail(request()->integer('run_id'));

            return $q->where('test_run_id', $run->id);
        }

        return $q->whereHas('run', fn ($q) => $q->where('status', '!=', 'cancelled'));
    }

    public function dashboard()
    {
        $counts = $this->results()->selectRaw('outcome,count(*) as total')->groupBy('outcome')->pluck('total', 'outcome');
        $total = $counts->sum();
        $passed = $counts->get('passed', 0);
        $executed = $passed + $counts->get('failed', 0);
        $bugs = $this->scoped(Bug::class)->whereNotIn('status', ['closed', 'rejected', 'duplicate']);

        return ['name' => $this->project()->name, 'permissions' => request()->attributes->get('qa_permissions'), 'actor' => auth()->id(),
            'people' => $this->project()->assigneesFor(request()->user())->map->only(['id', 'name']),
            'cases' => $this->scoped(TestCase::class)->count(), 'open_bugs' => $bugs->count(), 'pending_retest' => $bugs->where('status', 'ready_for_retest')->count(),
            'counts' => $counts, 'total' => $total, 'pass_rate' => $executed ? round(100 * $passed / $executed, 1) : null, 'progress' => $total ? round(100 * ($total - $counts->get('not_run', 0) - $counts->get('in_progress', 0)) / $total, 1) : null];
    }

    public function export(int $project, string $type)
    {
        $execution = $type === 'execution';
        $query = $execution ? $this->results()->with('run') : $this->scoped(Bug::class)->with('task');

        return response()->streamDownload(function () use ($execution, $query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $execution ? ['Run', 'Source', 'Build', 'Environment', 'Case', 'Title', 'Revision', 'Attempt', 'Outcome'] : ['Bug', 'Title', 'Build', 'Severity', 'Status', 'Task'], ',', '"', '');
            foreach ($query->lazyById(200) as $row) {
                $fields = $execution ? [$row->test_run_id, $row->run->source, $row->run->build, $row->run->environment_label, $row->test_case_id, $row->case_snapshot['title'], $row->case_revision, $row->attempt_no, $row->outcome] : [$row->id, $row->task->title, $row->affected_build, $row->severity, $row->status, $row->task_id];
                fputcsv($out, array_map(fn ($v) => preg_match('/^\s*[=+@-]/u', $v) ? "'".$v : $v, $fields), ',', '"', '');
            }
            fclose($out);
        }, $type.'.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'private, no-store']);
    }
}
