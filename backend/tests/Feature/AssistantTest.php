<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.gemini' => ['key' => 'test-key', 'models' => ['first', 'second']]]);
    }

    private function answer(string $text): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => $text]]]]]];
    }

    private function task(User $owner, string $title): Task
    {
        $project = Project::create(['name' => "Project of {$title}", 'owner_id' => $owner->id, 'status' => 'active']);

        return Task::create(['project_id' => $project->id, 'created_by' => $owner->id, 'title' => $title, 'priority' => 'low', 'status' => 'todo', 'position' => 0]);
    }

    private function ask()
    {
        return $this->postJson('/api/assistant', ['messages' => [['role' => 'user', 'text' => 'Hi']]]);
    }

    public function test_guests_cannot_use_it(): void
    {
        $this->ask()->assertUnauthorized();
    }

    public function test_only_visible_data_is_sent_and_never_emails(): void
    {
        Http::fake(['*' => Http::response($this->answer('Hello'))]);
        $me = User::factory()->create();
        $this->task($me, 'MineVisible');
        $this->task(User::factory()->create(), 'TheirsSecret');
        Sanctum::actingAs($me);

        $this->ask()->assertOk()->assertJsonPath('reply', 'Hello');
        Http::assertSent(fn ($r) => str_contains($r->body(), 'MineVisible')
            && ! str_contains($r->body(), 'TheirsSecret')
            && ! str_contains($r->body(), $me->email)
            && ! str_contains($r->url(), 'test-key'));
    }

    public function test_it_falls_back_when_a_model_is_busy(): void
    {
        Http::fake(['*first*' => Http::response([], 503), '*second*' => Http::response($this->answer('From second'))]);
        Sanctum::actingAs(User::factory()->create());
        $this->ask()->assertOk()->assertJsonPath('reply', 'From second');
    }

    public function test_missing_key_and_bad_key_give_a_clear_error(): void
    {
        Http::fake(['*' => Http::response([], 403)]);
        Sanctum::actingAs(User::factory()->create());
        $this->ask()->assertStatus(502);
        Http::assertSentCount(1);
        config(['services.gemini.key' => null]);
        $this->ask()->assertStatus(503);
    }

    public function test_checklist_suggestions_need_access_and_save_nothing(): void
    {
        Http::fake(['*' => Http::response($this->answer('["One","Two"]'))]);
        $owner = User::factory()->create();
        $task = $this->task($owner, 'Plan');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/tasks/{$task->id}/suggest-checklist")->assertNotFound();

        $member = User::factory()->create();
        $task->project->members()->attach($member->id, ['role' => 'member']);
        Sanctum::actingAs($member);
        $this->postJson("/api/tasks/{$task->id}/suggest-checklist")->assertForbidden();

        Sanctum::actingAs($owner);
        $this->postJson("/api/tasks/{$task->id}/suggest-checklist")->assertOk()->assertJsonPath('items', ['One', 'Two']);
        $this->assertSame(0, $task->checklistItems()->count());
    }

    public function test_descriptions_use_only_visible_projects_and_save_nothing(): void
    {
        Http::fake(['*' => Http::response($this->answer('A clear goal.'))]);
        $owner = User::factory()->create();
        $task = $this->task($owner, 'Plan');
        $body = ['title' => 'New one', 'project_id' => $task->project_id];

        $this->postJson('/api/assistant/describe-task', $body)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/assistant/describe-task', $body)->assertNotFound();
        Http::assertNothingSent();

        Sanctum::actingAs($owner);
        $this->postJson('/api/assistant/describe-task', [])->assertUnprocessable();
        $this->postJson('/api/assistant/describe-task', $body)->assertOk()->assertJsonPath('description', 'A clear goal.');
        $this->assertSame(1, Task::count());
    }

    private function callFunction(string $name, array $args): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['functionCall' => compact('name', 'args')]]]]]])]);
    }

    public function test_changes_are_proposed_but_never_saved(): void
    {
        $owner = User::factory()->create();
        $task = $this->task($owner, 'Existing');
        Sanctum::actingAs($owner);

        $this->callFunction('create_task', ['project_id' => $task->project_id, 'title' => 'New one', 'assignee_id' => $owner->id]);
        $this->ask()->assertOk()->assertJsonPath('proposals.0.payload.title', 'New one')->assertJsonPath('proposals.0.payload.assigned_to', $owner->id);
        $this->assertSame(1, Task::count());
    }

    public function test_it_will_not_propose_what_the_user_may_not_do(): void
    {
        $task = $this->task(User::factory()->create(), 'Private');
        $member = User::factory()->create();

        $this->callFunction('assign_task', ['task_id' => $task->id, 'assignee_id' => $member->id]);
        Sanctum::actingAs($member);
        $this->ask()->assertOk()->assertJsonCount(0, 'proposals');

        $task->project->members()->attach($member->id, ['role' => 'member']);
        $this->ask()->assertOk()->assertJsonCount(0, 'proposals');
    }
}
