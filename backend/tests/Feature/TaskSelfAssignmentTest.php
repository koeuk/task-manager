<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskSelfAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_nonmember_admin_can_select_and_assign_self_without_joining_project(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id]);
        Sanctum::actingAs($admin);
        $this->getJson("/api/projects/{$project->id}/members")
            ->assertOk()->assertJsonPath('assignees.0.id', $admin->id)->assertJsonCount(0, 'members');
        $this->postJson('/api/tasks', [
            'project_id' => $project->id, 'title' => 'My task', 'assigned_to' => $admin->id,
        ])->assertCreated()->assertJsonPath('task.assigned_to', $admin->id);
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $admin->id])
            ->assertOk()->assertJsonPath('task.assigned_to', $admin->id);
        $this->assertFalse($project->members()->whereKey($admin->id)->exists());
    }

    public function test_owner_and_editor_can_assign_self_without_duplicate_choices(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $editor = User::factory()->create(['role' => 'user']);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $project->members()->attach($editor->id, ['role' => 'editor']);
        foreach ([$owner, $editor] as $actor) {
            Sanctum::actingAs($actor);
            $response = $this->getJson("/api/projects/{$project->id}/members")->assertOk();
            $this->assertCount(1, collect($response->json('assignees'))->where('id', $actor->id));
            $this->postJson('/api/tasks', [
                'project_id' => $project->id, 'title' => 'My task', 'assigned_to' => $actor->id,
            ])->assertCreated()->assertJsonPath('task.assigned_to', $actor->id);
        }
    }

    public function test_self_assignment_does_not_allow_outsiders_or_bypass_write_permissions(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $admin = User::factory()->create(['role' => 'admin']);
        $outsider = User::factory()->create(['role' => 'user']);
        $reader = User::factory()->create(['role' => 'user']);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id]);
        Sanctum::actingAs($admin);
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $outsider->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        Sanctum::actingAs($owner);
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $admin->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $project->members()->attach($reader->id, ['role' => 'member']);
        Sanctum::actingAs($reader);
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $reader->id])->assertForbidden();
        Sanctum::actingAs($outsider);
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $outsider->id])->assertNotFound();
    }
}
