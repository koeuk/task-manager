<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\QaAutomation;
use App\Models\TestResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QaTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Project $project;

    private string $api;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs($this->owner = User::factory()->create());
        $this->project = Project::factory()->create(['owner_id' => $this->owner->id]);
        $this->api = "/api/projects/{$this->project->id}/qa";
    }

    private function approved()
    {
        $suite = $this->postJson("$this->api/suites", ['name' => 'Auth'])->assertCreated()->json('id');
        $case = $this->postJson("$this->api/cases", ['suite_id' => $suite, 'title' => 'Login', 'type' => 'functional', 'priority' => 'high', 'steps' => [['action' => 'Submit', 'expected_result' => 'Home']]])->assertCreated()->json('id');
        $this->postJson("$this->api/cases/$case/submit", ['lock_version' => 1])->assertOk();
        $this->postJson("$this->api/cases/$case/approve", ['lock_version' => 2])->assertOk();

        return $case;
    }

    private function runCase($case, $build)
    {
        $payload = ['name' => 'Smoke', 'build' => $build, 'environment_label' => 'Stage', 'selected_case_ids' => [$case], 'request_id' => (string) Str::uuid()];
        $run = $this->postJson("$this->api/runs", $payload)->assertSuccessful()->json('id');
        $this->postJson("$this->api/runs", $payload)->assertOk()->assertJsonPath('id', $run);
        $this->postJson("$this->api/runs/$run/start", ['lock_version' => 1])->assertOk();
        $this->postJson("$this->api/runs/$run/start", ['lock_version' => 1])->assertConflict();

        return $this->getJson("$this->api/runs/$run")->assertOk()->json('results.data.0.id');
    }

    private function finish($id, $outcome)
    {
        $this->postJson("$this->api/results/$id/finish", ['lock_version' => 1, 'outcome' => $outcome, 'actual_result' => 'Response', 'steps' => [['outcome' => $outcome]]])->assertOk();
    }

    public function test_failure_through_verified_fix_and_task_protection()
    {
        $case = $this->approved();
        $first = $this->runCase($case, 'rc1');
        $this->finish($first, 'failed');
        $data = ['title' => 'Login broken', 'request_id' => (string) Str::uuid(), 'test_result_id' => $first, 'assigned_to' => $this->owner->id, 'priority' => 'high', 'severity' => 'critical', 'reproduction' => 'Click', 'expected_result' => 'Home', 'actual_result' => 'Blank'];
        $bug = $this->postJson("$this->api/bugs", $data)->assertCreated()->json('bug');
        $this->postJson("$this->api/bugs", $data)->assertOk();
        $this->assertDatabaseCount('tasks', 1);
        $this->putJson('/api/tasks/'.$bug['task_id'], ['status' => 'completed'])->assertConflict();
        $this->deleteJson('/api/tasks/'.$bug['task_id'])->assertConflict();
        $url = "$this->api/bugs/{$bug['id']}/transition";
        foreach (['confirmed', 'in_progress', 'ready_for_retest'] as $i => $status) {
            $this->postJson($url, ['status' => $status, 'lock_version' => $i + 1, 'fixed_build' => 'rc2'])->assertOk();
        }
        $this->postJson($url, ['status' => 'verified', 'test_result_id' => $first, 'lock_version' => 4])->assertUnprocessable();
        $next = $this->runCase($case, 'rc2');
        $this->finish($next, 'passed');
        $this->postJson($url, ['status' => 'verified', 'test_result_id' => $next, 'lock_version' => 4])->assertOk();
        $this->postJson("$this->api/results/$next/retry", ['lock_version' => 2])->assertConflict();
        $run = TestResult::findOrFail($next)->test_run_id;
        $this->postJson("$this->api/runs/$run/cancel", ['lock_version' => 2, 'reason' => 'Remove evidence'])->assertConflict();
        $this->postJson($url, ['status' => 'closed', 'lock_version' => 5])->assertOk()->assertJsonPath('task.status', 'completed');
        $this->getJson("$this->api/dashboard")->assertOk()->assertJsonPath('pass_rate', 50)->assertJsonPath('open_bugs', 0);
        $this->assertStringContainsString('rc2', $this->get("$this->api/reports/execution")->streamedContent());
    }

    public function test_permissions_and_project_scoping()
    {
        $case = $this->approved();
        $other = Project::factory()->create(['owner_id' => $this->owner->id]);
        $this->getJson("/api/projects/$other->id/qa/cases/$case")->assertNotFound();
        Sanctum::actingAs($user = User::factory()->create());
        $this->getJson("$this->api/dashboard")->assertNotFound();
        $this->project->members()->attach($user, ['role' => 'editor']);
        $this->getJson("$this->api/dashboard")->assertForbidden();
        $this->project->members()->updateExistingPivot($user->id, ['permissions' => ['view_qa']]);
        $this->getJson("$this->api/dashboard")->assertOk();
        $this->postJson("$this->api/suites", ['name' => 'Private'])->assertForbidden();
    }

    public function test_evidence_snapshot_and_retry()
    {
        Storage::fake(config('uploads.attachment_disk'));
        $case = $this->approved();
        $id = $this->runCase($case, 'v1');
        $url = "$this->api/results/$id";
        $file = $this->postJson("$url/attachments", ['file' => UploadedFile::fake()->create('evidence.txt', 1, 'text/plain')])->assertCreated()->json('id');
        $this->get("$this->api/attachments/$file")->assertOk();
        $this->patchJson("$this->api/cases/$case", ['lock_version' => 3, 'suite_id' => 1, 'title' => 'Updated', 'type' => 'functional', 'priority' => 'high', 'steps' => [['action' => 'New', 'expected_result' => 'New']]])->assertOk();
        $this->getJson($url)->assertJsonPath('case_snapshot.title', 'Login');
        $this->postJson("$url/finish", ['lock_version' => 1, 'outcome' => 'passed', 'steps' => [['outcome' => 'not_run']]])->assertUnprocessable();
        $this->finish($id, 'failed');
        $this->postJson("$url/retry", ['lock_version' => 2])->assertCreated();
        $this->postJson("$url/retry", ['lock_version' => 2])->assertConflict();
        $this->getJson("$this->api/dashboard")->assertJsonPath('pass_rate', null)->assertJsonPath('counts.not_run', 1);
        $this->assertSame(2, TestResult::count());
    }

    public function test_assignment_revocation_and_resuming_a_draft(): void
    {
        $id = $this->runCase($this->approved(), 'test');
        $url = "$this->api/results/$id";
        $tester = User::factory()->create();
        $this->project->members()->attach($tester, ['permissions' => ['view_qa', 'execute_tests']]);
        $this->patchJson($url, ['assigned_to' => $tester->id, 'lock_version' => 1])->assertOk();
        $draft = ['steps' => [['outcome' => 'passed', 'actual_result' => 'Welcome']], 'lock_version' => 2];
        $this->patchJson($url, $draft)->assertForbidden();
        Sanctum::actingAs($tester);
        $this->patchJson($url, $draft)->assertOk()->assertJsonPath('outcome', 'in_progress');
        $this->patchJson($url, $draft)->assertConflict();
        $this->getJson($url)->assertJsonPath('steps.0.actual_result', 'Welcome');
        $this->project->members()->detach($tester->id);
        $this->postJson("$url/finish", ['lock_version' => 3])->assertNotFound();
        Sanctum::actingAs($this->owner);
        $this->patchJson($url, ['assigned_to' => null, 'lock_version' => 3])->assertOk();
        $this->postJson("$url/finish", ['lock_version' => 4, 'outcome' => 'passed', 'steps' => $draft['steps']])->assertOk();
    }

    public function test_run_completion_and_cancellation_keep_attempt_history(): void
    {
        $case = $this->approved();
        $id = $this->runCase($case, 'v1');
        $run = TestResult::findOrFail($id)->test_run_id;
        $this->postJson("$this->api/runs/$run/complete", ['lock_version' => 2])->assertConflict();
        $this->finish($id, 'passed');
        $this->postJson("$this->api/runs/$run/complete", ['lock_version' => 2])->assertOk();
        $this->postJson("$this->api/results/$id/retry", ['lock_version' => 2])->assertConflict();
        $next = $this->runCase($case, 'v2');
        $cancel = TestResult::findOrFail($next)->test_run_id;
        $this->finish($next, 'failed');
        $this->postJson("$this->api/runs/$cancel/cancel", ['lock_version' => 2])->assertUnprocessable();
        $this->postJson("$this->api/runs/$cancel/cancel", ['lock_version' => 2, 'reason' => 'Bad build'])->assertOk();
        $this->getJson("$this->api/dashboard")->assertJsonPath('pass_rate', 100)->assertJsonPath('total', 1);
        $this->getJson("$this->api/results/$next")->assertJsonPath('retest_of_id', $id)->assertJsonPath('outcome', 'failed');
    }

    private function candidate(bool $uat = true): array
    {
        $case = $this->approved();
        $req = $this->postJson("$this->api/requirements", [
            'title' => 'Sign in', 'acceptance_criteria' => 'See home', 'status' => 'active', 'priority' => 'high', 'case_ids' => [$case],
        ])->assertSuccessful()->json('id');
        $env = $this->postJson("$this->api/environments", ['name' => 'Staging'])->assertSuccessful()->json('id');
        $plan = $this->postJson("$this->api/plans", [
            'name' => 'Smoke', 'scope' => 'Auth', 'requirement_ids' => [$req], 'cases' => [['id' => $case, 'required' => true]],
        ])->assertSuccessful()->json('id');
        $this->postJson("$this->api/plans/$plan/approve", ['lock_version' => 1])->assertOk();
        $body = ['version' => '1.0', 'build' => 'b1', 'test_plan_id' => $plan, 'required_environment_ids' => [$env], 'uat_required' => $uat];
        $release = $this->postJson("$this->api/releases", $body)->assertSuccessful()->json('id');
        $url = "$this->api/releases/$release";
        $this->postJson("$url/transition", ['status' => 'testing', 'lock_version' => 1])->assertOk();
        $this->getJson("$url/readiness")->assertOk()->assertJsonPath('ready', false)->assertJsonPath('matrix.0.outcome', 'not_run');
        $this->getJson("$this->api/reports/coverage")->assertOk()->assertJsonPath('0.covered', true);

        return compact('case', 'req', 'env', 'plan', 'body', 'release', 'url');
    }

    private function executeCandidate(array $c): string
    {
        $run = $this->postJson("$this->api/runs", [
            'name' => 'Release tests', 'request_id' => (string) Str::uuid(), 'selected_case_ids' => [$c['case']],
            'release_id' => $c['release'], 'candidate_revision' => 1, 'environment_id' => $c['env'], 'environment_label' => 'Staging', 'build' => 'b1',
        ])->assertSuccessful()->json('id');
        $this->postJson("$this->api/runs/$run/start", ['lock_version' => 1])->assertOk();
        $id = $this->getJson("$this->api/runs/$run")->assertOk()->json('results.data.0.id');
        $this->finish($id, 'passed');
        $this->getJson($c['url'].'/readiness')->assertJsonPath('matrix.0.passed', false);
        $this->postJson("$this->api/runs/$run/complete", ['lock_version' => 2])->assertOk();

        return $this->getJson($c['url'])->assertOk()->assertJsonPath('report.blockers', [])->assertJsonPath('report.coverage.0.verified', true)->json('report.fingerprint');
    }

    public function test_release_requires_fresh_uat_and_preserves_deployed_evidence(): void
    {
        $c = $this->candidate();
        $url = $c['url'];
        $fingerprint = $this->executeCandidate($c);
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'awaiting_uat', 'lock_version' => 2])->assertOk();
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'approved', 'lock_version' => 3])->assertConflict();
        $this->postJson("$url/uat", compact('fingerprint') + ['decision' => 'rejected', 'comment' => 'Fix copy', 'lock_version' => 3])->assertCreated();
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'awaiting_uat', 'lock_version' => 4])->assertOk();
        $this->postJson("$url/uat", compact('fingerprint') + ['decision' => 'approved', 'lock_version' => 5])->assertCreated();
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'approved', 'lock_version' => 6])->assertOk();
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'released', 'lock_version' => 7])->assertOk();
        $this->patchJson($url, ['lock_version' => 8])->assertConflict();
        $this->getJson($url)->assertJsonCount(2, 'release.decisions')->assertJsonPath('report.ready', true);
    }

    public function test_new_candidate_and_stale_scope_cannot_reuse_evidence(): void
    {
        $c = $this->candidate(false);
        $url = $c['url'];
        $fingerprint = $this->executeCandidate($c);
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'approved', 'lock_version' => 2])->assertOk();
        $this->patchJson("$this->api/requirements/{$c['req']}", [
            'lock_version' => 1, 'title' => 'Sign in', 'acceptance_criteria' => 'New criteria', 'status' => 'active', 'priority' => 'high',
        ])->assertOk();
        $this->getJson($url)->assertJsonPath('release.status', 'testing')->assertJsonPath('report.coverage.0.covered', false);
        $this->postJson("$url/transition", compact('fingerprint') + ['status' => 'released', 'lock_version' => 4])->assertConflict();
        $this->patchJson($url, ['lock_version' => 4, 'build' => 'b2'] + $c['body'])->assertOk()->assertJsonPath('candidate_revision', 2);
        $this->getJson("$url/readiness")->assertJsonPath('matrix.0.outcome', 'not_run');
        $this->getJson("$this->api/reports/coverage")->assertJsonPath('0.covered', false);
    }

    public function test_release_permissions_and_risk_acceptance(): void
    {
        $c = $this->candidate(false);
        $url = $c['url'];
        $this->executeCandidate($c);
        $bug = $this->postJson("$this->api/bugs", ['title' => 'Defect', 'release_id' => $c['release'], 'request_id' => (string) Str::uuid(),
            'severity' => 'critical', 'priority' => 'high', 'affected_build' => 'b1', 'environment_label' => 'Staging',
            'expected_result' => 'Home', 'actual_result' => 'Blank', 'reproduction' => 'Open page'])->assertCreated()->json('bug.id');
        $this->getJson("$url/readiness")->assertJsonPath('ready', false);
        $this->patchJson("$this->api/bugs/$bug", ['severity' => 'minor', 'priority' => 'low', 'lock_version' => 1])->assertOk();
        $fingerprint = $this->getJson("$url/readiness")->assertJsonPath('risks.0', $bug)->json('fingerprint');
        $data = compact('fingerprint') + ['status' => 'approved', 'lock_version' => 2];
        $this->postJson("$url/transition", $data)->assertUnprocessable();
        $this->postJson("$url/transition", $data + ['acknowledge_risks' => true])->assertOk();
        $other = Project::factory()->create(['owner_id' => $this->owner->id]);
        $this->getJson("/api/projects/$other->id/qa/releases/{$c['release']}")->assertNotFound();
        $member = User::factory()->create();
        $this->project->members()->attach($member, ['permissions' => ['view_qa']]);
        Sanctum::actingAs($member);
        $this->postJson("$url/transition", $data)->assertForbidden();
        $this->postJson("$url/uat")->assertForbidden();
        $this->postJson("$this->api/plans")->assertForbidden();
    }

    public function test_latest_attempt_in_every_required_environment_must_pass(): void
    {
        $c = $this->candidate(false);
        $url = $c['url'];
        $other = $this->postJson("$this->api/environments", ['name' => 'QA'])->assertSuccessful()->json('id');
        $this->patchJson($url, ['lock_version' => 2, 'required_environment_ids' => [$other, $c['env']]] + $c['body'])->assertOk()->assertJsonPath('candidate_revision', 2);
        $payload = [
            'name' => 'Regression', 'selected_case_ids' => [$c['case']], 'release_id' => $c['release'],
            'candidate_revision' => 2, 'build' => 'b1',
        ];
        $this->postJson("$this->api/runs", ['request_id' => (string) Str::uuid(), 'candidate_revision' => 1, 'environment_id' => $other, 'environment_label' => 'QA'] + $payload)->assertConflict();
        // A later edit must not replace the case definition frozen in the plan.
        $case = $this->getJson("$this->api/cases/{$c['case']}")->json();
        $this->patchJson("$this->api/cases/{$c['case']}", [
            'suite_id' => $case['suite_id'], 'lock_version' => 3, 'title' => 'New login', 'type' => 'functional', 'priority' => 'high',
            'steps' => [['action' => 'Updated', 'expected_result' => 'Changed']],
        ])->assertOk();
        foreach ([[$c['env'], 'Staging', 'passed'], [$other, 'QA', 'passed'], [$other, 'QA', 'failed']] as $index => [$env,$name,$outcome]) {
            $run = $this->postJson("$this->api/runs", ['request_id' => (string) Str::uuid(), 'environment_id' => $env, 'environment_label' => $name] + $payload)->assertSuccessful()->json('id');
            $this->postJson("$this->api/runs/$run/start", ['lock_version' => 1])->assertOk();
            $result = $this->getJson("$this->api/runs/$run")->assertJsonPath('results.data.0.case_snapshot.title', 'Login')->json('results.data.0.id');
            $this->finish($result, $outcome);
            $this->postJson("$this->api/runs/$run/complete", ['lock_version' => 2])->assertOk();
            $report = $this->getJson("$url/readiness")->assertJsonPath('ready', $index === 1);
            if ($index === 1) {
                $fingerprint = $report->json('fingerprint');
            }
        }
        $this->postJson("$url/transition", ['status' => 'approved', 'lock_version' => 3, 'fingerprint' => $fingerprint])->assertConflict();
    }

    public function test_uncovered_requirements_are_reported_and_block_release(): void
    {
        $c = $this->candidate(false);
        $this->postJson("$this->api/requirements", ['title' => 'Missing', 'acceptance_criteria' => 'No access', 'priority' => 'high', 'status' => 'active'])->assertSuccessful();
        $req = $this->getJson("$this->api/reports/coverage")->assertJsonPath('0.covered', false)->json('0.id');
        $plan = $this->postJson("$this->api/plans", [
            'name' => 'Extended', 'scope' => 'All', 'requirement_ids' => [$c['req'], $req], 'cases' => [['id' => $c['case'], 'required' => true]],
        ])->assertSuccessful()->json('id');
        $this->postJson("$this->api/plans/$plan/approve", ['lock_version' => 1])->assertOk();
        $this->patchJson($c['url'], ['test_plan_id' => $plan, 'lock_version' => 2] + $c['body'])->assertOk();
        $this->getJson($c['url'].'/readiness')->assertJsonPath('coverage.1.covered', false)->assertJsonPath('ready', false);
        $this->patchJson("$this->api/plans/$plan", ['lock_version' => 2])->assertConflict();
    }

    public function test_failed_link_validation_rolls_back_and_does_not_cross_projects(): void
    {
        $c = $this->candidate();
        $other = Project::factory()->create(['owner_id' => $this->owner->id]);
        $api = "/api/projects/$other->id/qa";
        $this->postJson("$api/requirements", [
            'title' => 'Other', 'acceptance_criteria' => 'Isolated', 'priority' => 'high', 'status' => 'active', 'case_ids' => [$c['case']],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('requirements', 1);
        $this->postJson("$api/releases", $c['body'])->assertNotFound();
        $this->postJson("$api/environments", ['name' => 'Private', 'base_url' => 'https://example.com/?token=private'])->assertUnprocessable();
    }

    private function runner(array $c, array $options = []): array
    {
        return $this->postJson("$this->api/automation", $options + [
            'name' => 'Browser CI', 'test_plan_id' => $c['plan'], 'environment_id' => $c['env'],
        ])->assertCreated()->json();
    }

    private function automatedReport(array $c): array
    {
        return ['external_id' => 'pipeline-15', 'build' => 'b1', 'results' => [
            ['case_id' => $c['case'], 'attempts' => [['outcome' => 'failed', 'message' => 'Timeout'], ['outcome' => 'passed', 'duration_ms' => 430]]],
        ]];
    }

    public function test_scoped_ci_import_replay_flakes_and_revocation(): void
    {
        $c = $this->candidate();
        $connection = $this->runner($c);
        $this->getJson("$this->api/automation")->assertOk()->assertJsonMissingPath('connections.0.token_hash');
        $data = $this->automatedReport($c);
        $url = '/api/qa/ci/results';
        $this->postJson($url, $data)->assertUnauthorized();
        $this->withToken($connection['token']);
        $this->postJson($url, ['release_id' => $c['release'], 'candidate_revision' => 1] + $data)->assertForbidden();
        $bad = $data;
        $bad['results'][0]['case_id'] = 999;
        $this->postJson($url, $bad)->assertUnprocessable();
        $id = $this->postJson($url, $data)->assertCreated()->assertJsonPath('replayed', false)->json('run_id');
        $this->postJson($url, $data)->assertOk()->assertJsonPath('run_id', $id)->assertJsonPath('replayed', true);
        $this->postJson($url, ['build' => 'b2'] + $data)->assertConflict();
        $this->assertDatabaseCount('test_runs', 1);
        $this->assertDatabaseCount('test_results', 2);
        $this->getJson("$this->api/automation/trends")->assertOk()->assertJsonPath('daily.0.total', 1)->assertJsonCount(1, 'flaky');
        $this->getJson("$this->api/automation")->assertOk()->assertJsonPath('runs.0.passed', 1);
        $this->getJson("$this->api/runs/$id")->assertJsonPath('results.data.0.duration_ms', 430)->assertJsonPath('run.source', 'ci');
        $this->postJson("$this->api/automation/{$connection['id']}/revoke")->assertOk();
        $this->getJson('/api/qa/ci/job')->assertUnauthorized();
    }

    public function test_automated_release_failure_invalidates_signoff(): void
    {
        $c = $this->candidate(false);
        $connection = $this->runner($c, ['allow_releases' => true]);
        $data = $this->automatedReport($c) + ['release_id' => $c['release'], 'candidate_revision' => 1];
        $url = '/api/qa/ci/results';
        $this->withToken($connection['token']);
        $this->postJson($url, ['candidate_revision' => 2] + $data)->assertConflict();
        $this->postJson($url, $data)->assertCreated();
        $fingerprint = $this->getJson($c['url'].'/readiness')->assertJsonPath('ready', true)->json('fingerprint');
        $this->postJson($c['url'].'/transition', ['lock_version' => 2, 'status' => 'approved', 'fingerprint' => $fingerprint])->assertOk();
        $data['external_id'] = 'pipeline-16';
        array_pop($data['results'][0]['attempts']);
        $this->postJson($url, $data)->assertCreated();
        $this->getJson($c['url'])->assertJsonPath('release.status', 'testing')->assertJsonPath('report.ready', false);
    }

    public function test_scheduled_regression_coalesces_and_clears_only_on_success(): void
    {
        $c = $this->candidate();
        $connection = $this->runner($c, ['cadence' => 'daily', 'next_due_at' => now()->addHour()->toISOString()]);
        $this->withToken($connection['token']);
        $this->getJson('/api/qa/ci/job')->assertOk()->assertJsonPath('job_id', null);
        $this->travel(2)->hours();
        $this->artisan('qa:regressions')->assertSuccessful();
        $job = $this->getJson('/api/qa/ci/job')->assertOk()->json('job_id');
        $this->assertNotEmpty($job);
        $this->travel(2)->days();
        $this->artisan('qa:regressions')->assertSuccessful();
        $this->getJson('/api/qa/ci/job')->assertJsonPath('job_id', $job);
        $data = ['external_id' => $job, 'job_id' => $job] + $this->automatedReport($c);
        $this->postJson('/api/qa/ci/results', ['results' => []] + $data)->assertUnprocessable();
        $this->getJson('/api/qa/ci/job')->assertJsonPath('job_id', $job);
        $this->postJson('/api/qa/ci/results', $data)->assertCreated();
        $this->getJson('/api/qa/ci/job')->assertJsonPath('job_id', null);
        $this->postJson('/api/qa/ci/results', $data)->assertJsonPath('replayed', true);
        $this->assertDatabaseHas('test_runs', ['source' => 'scheduled']);
    }

    public function test_ai_suggestion_requires_case_access_and_never_writes(): void
    {
        $c = $this->candidate();
        $url = "$this->api/requirements/{$c['req']}/suggest-case";
        $user = User::factory()->create();
        $this->project->members()->attach($user, ['permissions' => ['view_qa']]);
        Sanctum::actingAs($user);
        $this->postJson($url)->assertForbidden();
        Sanctum::actingAs($this->owner);
        config(['services.gemini' => ['key' => 'test-key', 'models' => ['test']]]);
        $draft = ['title' => 'Verify login', 'steps' => [['action' => 'Enter details', 'expected_result' => 'Dashboard']]];
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($draft)]]]]]])]);
        $this->postJson($url)->assertOk()->assertJsonPath('title', 'Verify login')->assertJsonPath('steps.0.action', 'Enter details');
        $this->assertDatabaseCount('test_cases', 1);
    }

    public function test_revoked_membership_disables_ci_and_web_import_preserves_source(): void
    {
        $c = $this->candidate();
        $tester = User::factory()->create();
        $this->project->members()->attach($tester, ['permissions' => QaAutomation::GRANTS]);
        Sanctum::actingAs($tester);
        $connection = $this->runner($c);
        $data = $this->automatedReport($c);
        $url = "$this->api/automation/{$connection['id']}/import";
        $this->postJson($url, $data)->assertOk()->assertJsonPath('replayed', false);
        $this->assertDatabaseHas('test_runs', ['source' => 'import']);
        $this->project->members()->detach($tester);
        $this->withToken($connection['token'])->postJson('/api/qa/ci/results', $data)->assertForbidden();
    }

    public function test_duplicate_bug_suggestion_for_same_case_failure(): void
    {
        $case = $this->approved();
        $id = $this->runCase($case, 'v1');
        $this->finish($id, 'failed');
        $bug = $this->postJson("$this->api/bugs", [
            'request_id' => (string) Str::uuid(), 'test_result_id' => $id, 'title' => 'Cannot sign in', 'severity' => 'major', 'priority' => 'high',
            'reproduction' => 'Open login', 'expected_result' => 'Dashboard', 'actual_result' => 'Blank',
        ])->assertCreated()->json('bug.id');
        $next = $this->runCase($case, 'v2');
        $this->finish($next, 'failed');
        $this->getJson("$this->api/results/$next")->assertOk()->assertJsonPath('suggestions.0.id', $bug);
        $this->postJson("$this->api/bugs/$bug/results",['test_result_id' => $next])->assertOk();
        $this->getJson("$this->api/results/$next")->assertJsonCount(0,'suggestions');
    }
}
