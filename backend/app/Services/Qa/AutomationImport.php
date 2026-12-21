<?php

namespace App\Services\Qa;

use App\Models\ActivityLog;
use App\Models\QaAutomation;
use App\Models\Release;
use App\Models\TestRun;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AutomationImport
{
    // Object key order is irrelevant, but the order of retries is significant.
    private function canonicalKeys(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(fn ($value) => is_array($value) ? $this->canonicalKeys($value) : $value, $values);
    }

    public function store(QaAutomation $integration, array $payload, ?int $actor = null): array
    {
        abort_unless($integration->available(), 403, 'Connection disabled or scope changed. Check permissions, plan and environment.');
        // Bound nested input before expanding per-attempt validation rules.
        abort_if(! is_array($payload['results'] ?? null) || count($payload['results']) > 1000, 422, 'Expected up to 1000 results.');
        foreach ($payload['results'] as $row) {
            abort_if(! is_array($row['attempts'] ?? null) || count($row['attempts']) > 10, 422, 'Expected up to ten attempts per case.');
        }
        $data = Validator::make($payload, [
            'external_id' => ['required', 'string', 'max:150', 'regex:/^[a-zA-Z0-9._:-]+$/D'],
            'build' => 'required|string|max:100',
            'job_id' => 'nullable|uuid',
            'release_id' => 'nullable|integer|min:1|required_with:candidate_revision',
            'candidate_revision' => 'nullable|integer|min:1|required_with:release_id',
            'results' => 'required|array|list|max:1000',
            'results.*' => 'array:case_id,attempts',
            'results.*.case_id' => 'required|integer|min:1|distinct',
            'results.*.attempts' => 'required|array|list|max:10',
            'results.*.attempts.*' => 'array:outcome,duration_ms,message',
            'results.*.attempts.*.outcome' => 'required|in:passed,failed,blocked,skipped',
            'results.*.attempts.*.duration_ms' => 'nullable|integer|min:0|max:86400000',
            'results.*.attempts.*.message' => 'nullable|string|max:2000',
        ])->validate();
        $results = collect($data['results'])->keyBy('case_id')->sortKeys();
        $data['results'] = $results->values()->all();
        $digest = hash('sha256', json_encode($this->canonicalKeys($data), JSON_THROW_ON_ERROR));
        $previous = TestRun::where('qa_automation_id', $integration->id)->where('external_id', $data['external_id'])->first();
        if ($previous) {
            abort_unless($previous->request_hash === $digest, 409, 'External ID already used for different results.');

            return ['run_id' => $previous->id, 'replayed' => true];
        }
        if (isset($data['job_id'])) {
            abort_unless($integration->pending_job === $data['job_id'] && $data['external_id'] === $data['job_id'], 409, 'Expected the current job ID as the external ID.');
        } else {
            abort_if($data['external_id'] === $integration->pending_job, 422, 'Include job_id for a scheduled report.');
        }
        $entries = $integration->plan->entries;
        abort_unless($entries->pluck('test_case_id')->sort()->values()->all() === $results->keys()->all(), 422, 'Submit exactly one result per case in the approved plan.');
        if (isset($data['release_id'])) {
            abort_unless($integration->allow_releases, 403, 'This connection accepts standalone runs only.');
            $release = Release::where('project_id', $integration->project_id)->findOrFail($data['release_id']);
            $env = collect($release->environment_snapshot)->firstWhere('id', $integration->environment_id);
            abort_unless($release->test_plan_id === $integration->test_plan_id && $env && $env['lock_version'] === $integration->environment_version
                && in_array($release->status, ['testing', 'awaiting_uat', 'approved'])
                && $release->candidate_revision === (int) $data['candidate_revision'] && $release->build === $data['build'],
                409, 'Plan, environment or build does not match an active candidate.');
        }
        $run = TestRun::create([
            'project_id' => $integration->project_id, 'created_by' => $actor ?? $integration->created_by,
            'source' => isset($data['job_id']) ? 'scheduled' : ($actor ? 'import' : 'ci'),
            'qa_automation_id' => $integration->id, 'external_id' => $data['external_id'], 'name' => $integration->name.' · '.$data['build'],
            'status' => 'completed', 'started_at' => now(), 'ended_at' => now(), 'build' => $data['build'],
            'environment_id' => $integration->environment_id, 'environment_label' => $integration->environment->name,
            'test_plan_id' => $integration->test_plan_id, 'selected_case_ids' => $results->keys()->all(),
            'release_id' => $data['release_id'] ?? null, 'candidate_revision' => $data['candidate_revision'] ?? null,
            'request_id' => (string) Str::uuid(), 'request_hash' => $digest,
        ]);
        $rows = [];
        foreach ($entries as $entry) {
            $previousId = null;
            $snapshot = json_encode($entry->case_snapshot, JSON_THROW_ON_ERROR);
            foreach ($results[$entry->test_case_id]['attempts'] as $index => $attempt) {
                $row = ['project_id' => $integration->project_id, 'test_run_id' => $run->id, 'test_case_id' => $entry->test_case_id,
                    'case_revision' => $entry->case_revision, 'case_snapshot' => $snapshot, 'attempt_no' => $index + 1, 'retest_of_id' => $previousId,
                    'outcome' => $attempt['outcome'], 'actual_result' => $attempt['message'] ?? null, 'duration_ms' => $attempt['duration_ms'] ?? null,
                    'started_at' => null, 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()];
                if (count($results[$entry->test_case_id]['attempts']) > 1) {
                    $previousId = $run->results()->getQuery()->insertGetId($row);
                } else {
                    $rows[] = $row;
                    if (count($rows) === 25) {
                        $run->results()->insert($rows);
                        $rows = [];
                    }
                }
            }
        }
        if ($rows) {
            $run->results()->insert($rows);
        }
        if (isset($data['job_id'])) {
            $integration->pending_job = $integration->queued_at = null;
        }
        $integration->last_import_at = now();
        $integration->save();
        ActivityLog::record('qa_run_imported', 'Automated test results imported', $run, ['source' => $run->source], $run->project_id, null, $run->created_by);

        return ['run_id' => $run->id, 'replayed' => false];
    }
}
