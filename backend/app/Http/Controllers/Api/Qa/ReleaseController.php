<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Release;
use App\Models\TestEnvironment;
use App\Models\TestPlan;
use App\Services\Qa\ReleaseReadiness;
use Illuminate\Validation\Rule;

class ReleaseController extends QaController
{
    public function __construct(private ReleaseReadiness $checks) {}

    public function index()
    {
        return $this->scoped(Release::class)->latest('id')->get(['id', 'version', 'build', 'status', 'candidate_revision', 'target_date', 'test_plan_id']);
    }

    private function release(int $id): Release
    {
        return $this->scoped(Release::class)->findOrFail($id);
    }

    public function show(int $project, int $id)
    {
        $release = $this->release($id);
        $release->load(['decisions' => fn ($q) => $q->select(['id', 'release_id', 'candidate_revision', 'build', 'decided_by', 'decision', 'comment', 'decided_at']),
            'runs' => fn ($q) => $q->latest('id')->select(['id', 'release_id', 'candidate_revision', 'name', 'environment_label', 'status', 'build'])]);

        return ['release' => $release, 'report' => $this->checks->evaluate($release)];
    }

    public function readiness(int $project, int $id)
    {
        return $this->checks->evaluate($this->release($id));
    }

    public function save(int $project, ?int $id = null)
    {
        $this->requirePermissions('manage_releases');
        $r = $id ? $this->release($id) : new Release(['project_id' => $project, 'status' => 'draft', 'candidate_revision' => 1]);
        if ($id) {
            $this->version($r);
            abort_if(in_array($r->status, ['released', 'cancelled']), 409, 'This release is final.');
        }
        $data = request()->validate([
            'version' => ['required', 'string', 'max:100', Rule::unique('releases')->where('project_id', $project)->ignore($r->id)],
            'build' => 'required|string|max:100', 'test_plan_id' => 'required|integer', 'target_date' => 'nullable|date_format:Y-m-d',
            'required_environment_ids' => 'required|array|list|max:30', 'required_environment_ids.*' => 'required|integer|distinct',
            'uat_required' => 'required|boolean',
        ]);
        $plan = $this->scoped(TestPlan::class)->where('status', 'approved')->findOrFail($data['test_plan_id']);
        abort_unless($plan->entries()->where('required', true)->exists(), 422, 'Select a plan with required cases.');
        $envs = $this->scoped(TestEnvironment::class)->whereNull('archived_at')->whereIn('id', $data['required_environment_ids'])->orderBy('id')->get(['id', 'name', 'base_url', 'lock_version']);
        abort_unless($envs->count() === count($data['required_environment_ids']), 422, 'Select active project environments.');
        $data['required_environment_ids'] = $envs->modelKeys();
        $changed = $r->environment_snapshot != $envs->toArray();
        $r->fill($data);
        $r->environment_snapshot = $envs->toArray();
        if ($id && ($changed || $r->isDirty(['version', 'build', 'test_plan_id', 'uat_required']))) {
            $r->candidate_revision++;
            if ($r->status !== 'draft') {
                $this->checks->reset($r);
            }
        }
        $r->save();
        $this->audit($r, 'release_saved');

        return $r->refresh();
    }

    public function uat(int $project, int $id)
    {
        $this->requirePermissions('approve_uat');
        $r = $this->release($id);
        $this->version($r);
        abort_unless($r->status === 'awaiting_uat' && $r->uat_required, 409, 'Request UAT before recording a decision.');
        $data = request()->validate(['decision' => 'required|in:approved,rejected', 'comment' => 'required_if:decision,rejected|nullable|string|max:5000', 'fingerprint' => 'required|string']);
        $report = $this->checks->evaluate($r);
        abort_if($report['blockers'] || $report['fingerprint'] !== $data['fingerprint'], 409, 'Evidence changed. Review this build again.');
        $decision = $r->decisions()->create([
            'build' => $r->build, 'candidate_revision' => $r->candidate_revision, 'decided_by' => auth()->id(),
            'decision' => $data['decision'], 'comment' => $data['comment'] ?? null, 'decided_at' => now(), 'evidence_snapshot' => $report,
        ]);
        if ($decision->decision === 'rejected') {
            $this->checks->reset($r);
        }
        $r->save();
        $this->audit($decision, 'uat_'.$decision->decision, $this->project()->owner_id);

        return $decision;
    }

    public function transition(int $project, int $id)
    {
        $this->requirePermissions('manage_releases');
        $r = $this->release($id);
        $this->version($r);
        $data = request()->validate(['status' => 'required|in:testing,awaiting_uat,approved,released,cancelled', 'reason' => 'nullable|string|max:5000', 'acknowledge_risks' => 'sometimes|boolean', 'fingerprint' => 'nullable|string']);
        $to = $data['status'];
        abort_if(in_array($r->status, ['released', 'cancelled']), 409, 'This release is final.');
        if ($to === 'cancelled') {
            abort_if(empty($data['reason']), 422, 'Give a cancellation reason.');
            $r->cancellation_reason = $data['reason'];
        } elseif ($to === 'testing') {
            abort_unless(in_array($r->status, ['draft', 'awaiting_uat', 'approved']), 409);
            $this->checks->reset($r);
        } else {
            $from = match ($to) {
                'awaiting_uat' => 'testing','approved' => $r->uat_required ? 'awaiting_uat' : 'testing','released' => 'approved'
            };
            abort_unless($from === $r->status, 409, 'Invalid release transition.');
            $report = $this->checks->evaluate($r);
            abort_if($report['blockers'] || $report['fingerprint'] !== ($data['fingerprint'] ?? null), 409, 'Review the latest blockers and evidence.');
            if ($to === 'awaiting_uat') {
                abort_unless($r->uat_required, 409);
                $r->decision_snapshot = ['fingerprint' => $report['fingerprint'], 'after_decision_id' => $r->decisions()->max('id') ?? 0];
            } elseif ($to === 'approved') {
                abort_unless($report['ready'], 409, 'UAT approval is required.');
                abort_if($r->uat_required && $report['uat_id'] <= $r->decision_snapshot['after_decision_id'], 409, 'Collect fresh UAT approval.');
                abort_if($report['risks'] && empty($data['acknowledge_risks']), 422, 'Acknowledge open defects first.');
                $r->approved_by = auth()->id();
                $r->approved_at = now();
                $snapshot = ['fingerprint' => $report['fingerprint'], 'report' => $report, 'by' => auth()->id(), 'at' => now()->toISOString(), 'acknowledged' => $report['risks']];
                $r->decision_snapshot = $snapshot;
                $r->decision_history = [...($r->decision_history ?? []), $snapshot];
            } else {
                abort_unless($report['ready'] && $r->decision_snapshot['fingerprint'] === $report['fingerprint'], 409, 'Approval is outdated.');
                $r->released_at = now();
            }
        }
        $r->status = $to;
        $r->save();
        $this->audit($r,'release_'.$to,$this->project()->owner_id);

        return $r;
    }
}
