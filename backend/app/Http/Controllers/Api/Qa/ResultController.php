<?php

namespace App\Http\Controllers\Api\Qa;

use App\Models\Bug;
use App\Models\TestAttachment;
use App\Models\TestResult;
use App\Services\FileCleanup;
use Illuminate\Support\Facades\Storage;

class ResultController extends QaController
{
    public function show(int $project, int $id)
    {
        $result = $this->scoped(TestResult::class)->with(['steps', 'attachments', 'bugs.task', 'run'])->findOrFail($id);
        if ($result->outcome === 'failed') {
            $suggestions = $this->scoped(Bug::class)
                ->whereNotIn('status', ['verified', 'closed', 'duplicate', 'rejected'])
                ->whereNotIn('id', $result->bugs->modelKeys())
                ->whereHas('results', fn ($q) => $q->where('test_case_id', $result->test_case_id)->where('outcome', 'failed'))
                ->with('task:id,title')->latest('id')->limit(5)->get(['id', 'task_id', 'status']);
            $result->setRelation('suggestions', $suggestions);
        }

        return $result;
    }

    private function active(int $id, bool $retry = false): TestResult
    {
        $this->requirePermissions('execute_tests');
        $r = $this->scoped(TestResult::class)->findOrFail($id);
        abort_unless($r->run->status === 'active' && (bool) $r->finished_at === $retry, 409, 'Attempt unavailable.');
        abort_if($r->assigned_to && $r->assigned_to !== auth()->id(), 403, 'This case is assigned to another tester.');

        return $r;
    }

    public function save(int $project, int $id)
    {
        if (request()->has('assigned_to')) {
            $this->requirePermissions('manage_test_runs');
            $r = $this->scoped(TestResult::class)->findOrFail($id);
            abort_if($r->finished_at || $r->run->status !== 'active', 409);
            $this->version($r);
            $r->assigned_to = request()->validate(['assigned_to' => 'nullable|integer|min:1'])['assigned_to'];
            $this->assignee($r->assigned_to);
            $r->save();
            $this->audit($r, 'assigned', $r->assigned_to);

            return $r;
        }

        return $this->record($id, false);
    }

    public function finish(int $project, int $id)
    {
        return $this->record($id, true);
    }

    private function record(int $id, bool $finish)
    {
        $r = $this->active($id);
        $this->version($r);
        $steps = $r->case_snapshot['steps'];
        $data = request()->validate(['outcome' => $finish ? 'required|in:passed,failed,blocked,skipped' : 'prohibited', 'actual_result' => 'nullable|string|max:10000', 'reason' => 'nullable|string|max:5000', 'steps' => 'required|array|list|size:'.count($steps), 'steps.*' => 'array:outcome,actual_result', 'steps.*.outcome' => 'required|in:not_run,passed,failed,blocked,skipped', 'steps.*.actual_result' => 'nullable|string|max:5000']);
        $outcome = $data['outcome'] ?? 'in_progress';
        $states = collect($data['steps'])->pluck('outcome');
        if ($finish) {
            abort_if($outcome === 'passed' && $states->reject(fn ($v) => $v === 'passed')->isNotEmpty(), 422, 'Pass all steps first.');
            abort_if(($outcome === 'failed') !== $states->contains('failed'), 422, 'Failed steps require a failed result.');
            abort_if($outcome === 'failed' && empty($data['actual_result']), 422, 'Record the actual behavior.');
            abort_if(in_array($outcome, ['blocked', 'skipped']) && empty($data['reason']), 422, 'Give a reason.');
            $r->finished_at = now();
        }
        foreach ($data['steps'] as $i => $step) {
            $r->steps()->updateOrCreate(['position' => $i + 1], $step + ['executed_at' => $step['outcome'] === 'not_run' ? null : now()]);
        }
        $r->started_at ??= now();
        $r->executed_by = auth()->id();
        $r->assigned_to ??= auth()->id();
        $r->outcome = $outcome;
        $r->actual_result = $data['actual_result'] ?? null;
        $r->reason = $data['reason'] ?? null;
        $r->save();
        $this->audit($r, 'result_'.$outcome);

        return $r;
    }

    public function retry(int $project, int $id)
    {
        $r = $this->active($id, true);
        abort_if($this->scoped(Bug::class)->where('verified_result_id', $id)->exists(), 409, 'This attempt verifies a bug. Start a separate run instead.');
        $this->version($r);
        abort_if(! $this->scoped(TestResult::class)->latestAttempts()->whereKey($id)->exists(), 409, 'A newer attempt exists.');
        $next = $r->run->results()->create($r->only(['project_id', 'test_case_id', 'case_revision', 'case_snapshot', 'assigned_to']) + ['attempt_no' => $r->attempt_no + 1, 'retest_of_id' => $id, 'outcome' => 'not_run']);
        $this->audit($next, 'retry');

        return $next;
    }

    public function upload(int $project, int $id)
    {
        $r = $this->active($id);
        $data = request()->validate(['file' => 'required|file|max:10240|mimes:png,jpg,jpeg,pdf,txt', 'test_step_result_id' => 'nullable|integer']);
        if (isset($data['test_step_result_id'])) {
            $r->steps()->findOrFail($data['test_step_result_id']);
        }
        abort_if($r->attachments()->count() >= 10, 422, 'Limit of ten files per attempt.');
        $file = $data['file'];
        $disk = config('uploads.attachment_disk');
        $path = $file->store('qa-evidence', ['disk' => $disk, 'visibility' => 'private']);
        abort_unless($path, 500, 'Upload failed.');
        try {
            $attachment = $r->attachments()->create(['project_id' => $project, 'test_step_result_id' => $data['test_step_result_id'] ?? null, 'disk' => $disk, 'path' => $path, 'uploaded_by' => auth()->id(), 'mime' => $file->getMimeType(), 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'size_bytes' => $file->getSize()]);
            $this->audit($attachment, 'evidence_added');

            return $attachment;
        } catch (\Throwable $error) {
            Storage::disk($disk)->delete($path);
            throw $error;
        }
    }

    public function download(int $project, int $id)
    {
        $file = $this->scoped(TestAttachment::class)->whereNull('removed_at')->findOrFail($id);

        return Storage::disk($file->disk)->download($file->path, $file->original_name, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function remove(int $project, int $id)
    {
        $file = $this->scoped(TestAttachment::class)->whereNull('removed_at')->findOrFail($id);
        $this->active($file->test_result_id);
        $file->update(['removed_at' => now()]);
        FileCleanup::schedule([$file->disk => [$file->path]]);
        $this->audit($file, 'evidence_removed');

        return response()->noContent();
    }
}
