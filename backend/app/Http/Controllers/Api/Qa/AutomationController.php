<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\QaAutomation;
use App\Models\TestEnvironment;
use App\Models\TestPlan;
use App\Models\TestRun;
use App\Services\Qa\AutomationImport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AutomationController extends QaController
{
    public function index()
    {
        $connections = $this->project()->isWritableBy(request()->user(), 'manage_automation')
            ? $this->scoped(QaAutomation::class)->with(['environment', 'plan', 'creator', 'project'])->latest('id')->get()
            : collect();
        $runs = $this->scoped(TestRun::class)->whereNotNull('qa_automation_id')->latest('id')->limit(20)
            ->withCount(['results as total' => fn ($q) => $q->latestAttempts(), 'results as passed' => fn ($q) => $q->latestAttempts()->where('outcome', 'passed')])->get();

        return [
            'connections' => $connections->map(function ($row) {
                return $row->attributesToArray() + ['available' => $row->available(), 'environment' => $row->environment->name, 'plan_name' => $row->plan->name];
            }),
            'runs' => $runs->map(fn ($run) => $run->only(['id', 'source', 'name', 'build', 'external_id', 'environment_label', 'passed', 'total', 'ended_at'])),
            'ai_enabled' => (bool) config('services.gemini.key'),
        ];
    }

    public function create(int $project)
    {
        $this->requirePermissions(...QaAutomation::GRANTS);
        $data = request()->validate([
            'name' => 'required|string|max:100', 'test_plan_id' => 'required|integer', 'environment_id' => 'required|integer',
            'allow_releases' => 'sometimes|boolean', 'cadence' => 'nullable|in:hourly,daily,weekly', 'next_due_at' => 'nullable|required_with:cadence|date|after:now',
        ]);
        $this->scoped(TestPlan::class)->where('status', 'approved')->findOrFail($data['test_plan_id']);
        $env = $this->scoped(TestEnvironment::class)->whereNull('archived_at')->findOrFail($data['environment_id']);
        if (empty($data['cadence'])) {
            $data['next_due_at'] = null;
        } else {
            $data['next_due_at'] = Carbon::parse($data['next_due_at'])->setTimezone(config('app.timezone'));
        }
        $token = 'qa_'.Str::random(64);
        $row = QaAutomation::create($data + [
            'created_by' => auth()->id(), 'project_id' => $project, 'environment_version' => $env->lock_version,
            'token_hash' => hash('sha256', $token),
        ]);
        $this->audit($row, 'automation_created');

        return response()->json(['id' => $row->id, 'token' => $token], 201)->header('Cache-Control', 'no-store');
    }

    public function change(int $project, int $id, string $action)
    {
        $this->requirePermissions('manage_automation');
        $row = $this->scoped(QaAutomation::class)->whereNull('revoked_at')->findOrFail($id);
        if ($action === 'revoke') {
            $row->revoked_at = now();
            $row->pending_job = $row->queued_at = $row->next_due_at = null;
        } else {
            $this->requirePermissions(...QaAutomation::GRANTS);
            abort_unless($row->available() && ! $row->pending_job, 409, 'Check the connection and pending job.');
            $row->pending_job = (string) Str::uuid();
            $row->queued_at = now();
        }
        $row->save();
        $this->audit($row, 'automation_'.$action);

        return $row;
    }

    public function upload(int $project, int $id, AutomationImport $import)
    {
        $this->requirePermissions(...QaAutomation::GRANTS);
        $row = $this->scoped(QaAutomation::class)->findOrFail($id);

        return $import->store($row, request()->all(), auth()->id());
    }

    public function trends()
    {
        $base = DB::table('test_results as r')->join('test_runs as t', 't.id', '=', 'r.test_run_id')
            ->where('t.project_id', $this->project()->id)->whereNotNull('t.qa_automation_id')
            ->where('t.status', 'completed')->where('t.ended_at', '>=', now()->subDays(30));
        $flakes = (clone $base)->whereIn('r.outcome', ['passed', 'failed'])
            ->selectRaw("r.test_case_id,r.case_revision,t.environment_id,t.environment_label,t.build,
                SUM(CASE WHEN r.outcome='passed' THEN 1 ELSE 0 END) as passes,
                SUM(CASE WHEN r.outcome='failed' THEN 1 ELSE 0 END) as failures, MAX(t.id) as run_id")
            ->groupBy('r.test_case_id', 'r.case_revision', 't.environment_id', 't.environment_label', 't.build')
            ->havingRaw('COUNT(DISTINCT r.outcome)=2')->orderByDesc('run_id')->limit(100)->get();
        $daily = (clone $base)->whereNotExists(fn ($q) => $q->from('test_results as n')->whereColumn('n.test_run_id', 'r.test_run_id')
            ->whereColumn('n.test_case_id', 'r.test_case_id')->whereColumn('n.attempt_no', '>', 'r.attempt_no'))
            ->selectRaw("DATE(t.ended_at) as day,COUNT(*) as total,
                SUM(CASE WHEN r.outcome='passed' THEN 1 ELSE 0 END) as passed,
                SUM(CASE WHEN r.outcome='failed' THEN 1 ELSE 0 END) as failed")
            ->groupByRaw('DATE(t.ended_at)')->orderByDesc('day')->get();

        return ['daily' => $daily, 'flaky' => $flakes];
    }
}
