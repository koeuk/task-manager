<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\TestResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
}
