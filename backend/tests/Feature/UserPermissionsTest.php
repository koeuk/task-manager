<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_user_can_manage_their_own_projects_and_tasks(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($user);

        $projectId = $this->postJson('/api/projects', ['name' => 'My project'])
            ->assertCreated()->assertJsonPath('project.owner_id', $user->id)->json('project.id');
        $this->putJson("/api/projects/{$projectId}", ['name' => 'Updated project'])->assertOk();

        $taskId = $this->postJson('/api/tasks', ['project_id' => $projectId, 'title' => 'My task'])
            ->assertCreated()->assertJsonPath('task.created_by', $user->id)->json('task.id');
        $this->putJson("/api/tasks/{$taskId}", ['title' => 'Updated task'])->assertOk();
        $this->deleteJson("/api/tasks/{$taskId}")->assertOk();
        $this->deleteJson("/api/projects/{$projectId}")->assertOk();
        $this->assertDatabaseMissing('tasks', ['id' => $taskId]);
        $this->assertDatabaseMissing('projects', ['id' => $projectId]);
    }

    public function test_regular_user_cannot_manage_an_unshared_project_or_its_tasks(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id]);
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));

        $this->getJson("/api/projects/{$project->id}")->assertNotFound();
        $this->putJson("/api/projects/{$project->id}", ['name' => 'Unauthorized'])->assertNotFound();
        $this->deleteJson("/api/projects/{$project->id}")->assertNotFound();
        $this->postJson('/api/tasks', ['project_id' => $project->id, 'title' => 'Unauthorized'])->assertNotFound();
        $this->putJson("/api/tasks/{$task->id}", ['title' => 'Unauthorized'])->assertNotFound();
        $this->deleteJson("/api/tasks/{$task->id}")->assertNotFound();
        $this->assertDatabaseHas('projects', ['id' => $project->id, 'name' => $project->name]);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'title' => $task->title]);
    }

    public function test_regular_user_cannot_access_admin_management_or_promote_themselves(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($user);

        foreach (['dashboard', 'reports', 'audit-logs', 'users'] as $path) {
            $this->getJson("/api/admin/{$path}")->assertForbidden();
        }

        $this->postJson('/api/admin/users', [])->assertForbidden();
        $this->putJson("/api/admin/users/{$user->id}", [])->assertForbidden();
        $this->putJson("/api/admin/users/{$user->id}/role", ['role' => 'admin'])->assertForbidden();
        $this->postJson("/api/admin/users/{$user->id}/reset-password", [])->assertForbidden();
        $this->deleteJson("/api/admin/users/{$user->id}")->assertForbidden();
        $this->assertSame('user', $user->fresh()->role);
    }

    public function test_last_admin_is_protected_on_both_update_routes_and_delete(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);
        $url = "/api/admin/users/{$admin->id}";
        $this->putJson($url, ['role' => 'user'])->assertForbidden();
        $this->putJson("$url/role", ['role' => 'user'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->assertTrue($admin->fresh()->isAdmin());
        User::factory()->create(['role' => 'admin']);
        $this->putJson($url, ['role' => 'user'])->assertOk();
    }

    public function test_dashboard_only_shows_personal_tasks_in_visible_projects(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($user);
        $visible = Project::factory()->create(['owner_id' => $user->id]);
        $hidden = Project::factory()->create();
        foreach ([$visible, $hidden] as $project) {
            Task::factory()->create([
                'project_id' => $project->id, 'created_by' => $user->id,
                'assigned_to' => $user->id, 'due_date' => now()->addDay(), 'status' => 'todo',
            ]);
        }

        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('total_tasks', 1)
            ->assertJsonCount(1, 'upcoming_tasks')->assertJsonCount(1, 'recent_tasks')
            ->assertJsonPath('recent_tasks.0.id', $visible->tasks()->firstOrFail()->id);
    }
}
