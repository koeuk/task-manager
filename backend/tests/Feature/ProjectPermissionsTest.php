<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function project(): array
    {
        $owner = User::factory()->create(['role' => 'user']);
        $member = User::factory()->create(['role' => 'user']);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        Sanctum::actingAs($owner);

        return [$owner, $member, $project];
    }

    public function test_invitation_copies_selected_permissions_and_allows_only_selected_actions(): void
    {
        [$owner, $member, $project] = $this->project();
        $permissions = ['create_tasks', 'manage_columns'];
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $member->email, 'role' => 'editor', 'permissions' => $permissions])->assertCreated();
        $invitation = ProjectInvitation::firstOrFail();
        Sanctum::actingAs($member);
        $this->postJson("/api/invitations/{$invitation->id}/respond", ['accept' => true])->assertOk();
        $this->assertEquals($permissions, $project->members()->findOrFail($member->id)->pivot->permissions);
        $task = $this->postJson('/api/tasks', ['project_id' => $project->id, 'title' => 'Allowed'])->assertCreated()->json('task.id');
        $this->putJson("/api/tasks/{$task}", ['title' => 'Denied'])->assertForbidden();
        $this->deleteJson("/api/tasks/{$task}")->assertForbidden();
        $this->postJson('/api/task-lists', ['project_id' => $project->id, 'name' => 'Custom column'])->assertCreated();
        $this->putJson("/api/projects/{$project->id}", ['name' => 'Denied'])->assertForbidden();
        $this->getJson("/api/projects/{$project->id}/members")->assertJsonPath('can_manage', false);
        $this->getJson('/api/admin/users')->assertForbidden();
    }

    public function test_explicit_empty_permissions_override_editor_role_and_can_be_updated(): void
    {
        [$owner, $member, $project] = $this->project();
        $project->members()->attach($member->id, ['role' => 'editor', 'permissions' => []]);
        Sanctum::actingAs($member);
        $this->getJson("/api/projects/{$project->id}")->assertOk();
        $this->postJson('/api/tasks', ['project_id' => $project->id, 'title' => 'Denied'])->assertForbidden();
        Sanctum::actingAs($owner);
        $this->putJson("/api/projects/{$project->id}/members/{$member->id}", ['role' => 'editor', 'permissions' => ['edit_tasks']])->assertOk();
        Sanctum::actingAs($member);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id]);
        $this->putJson("/api/tasks/{$task->id}", ['title' => 'Allowed'])->assertOk();
        $this->postJson('/api/tasks', ['project_id' => $project->id, 'title' => 'Denied'])->assertForbidden();
        $this->deleteJson("/api/tasks/{$task->id}")->assertForbidden();
    }

    public function test_member_manager_cannot_grant_permissions_they_do_not_have_or_remove_owner(): void
    {
        [$owner, $manager, $project] = $this->project();
        $other = User::factory()->create(['role' => 'user']);
        $project->members()->attach($manager->id, ['role' => 'editor', 'permissions' => ['manage_members', 'create_tasks']]);
        Sanctum::actingAs($manager);
        $this->getJson("/api/projects/{$project->id}/members")->assertJsonPath('can_manage', true);
        $url = "/api/projects/{$project->id}/invitations";
        $this->postJson($url, ['email' => $other->email, 'role' => 'editor', 'permissions' => ['delete_tasks']])->assertForbidden();
        $this->postJson($url, ['email' => $other->email, 'role' => 'editor', 'permissions' => ['create_tasks']])->assertCreated();
        $this->putJson("/api/projects/{$project->id}/members/{$manager->id}", ['role' => 'editor', 'permissions' => ['manage_members', 'delete_tasks']])->assertForbidden();
        $this->deleteJson("/api/projects/{$project->id}/members/{$owner->id}")->assertUnprocessable();
        $this->deleteJson("/api/projects/{$project->id}")->assertForbidden();
        $this->putJson("/api/admin/users/{$manager->id}/role", ['role' => 'admin'])->assertForbidden();
    }

    public function test_pending_invitation_cannot_grant_access_after_inviter_is_removed(): void
    {
        [$owner, $manager, $project] = $this->project();
        $invitee = User::factory()->create(['role' => 'user']);
        $project->members()->attach($manager->id, ['role' => 'editor', 'permissions' => ['manage_members', 'create_tasks']]);
        Sanctum::actingAs($manager);
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $invitee->email, 'role' => 'editor', 'permissions' => ['create_tasks']])->assertCreated();
        $invitation = ProjectInvitation::firstOrFail();
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/projects/{$project->id}/members/{$manager->id}")->assertOk();
        Sanctum::actingAs($invitee);
        $this->postJson("/api/invitations/{$invitation->id}/respond", ['accept' => true])->assertUnprocessable();
        $this->assertFalse($project->members()->where('users.id', $invitee->id)->exists());
    }

    public function test_unknown_permissions_are_rejected_and_legacy_editor_access_is_preserved(): void
    {
        [$owner, $member, $project] = $this->project();
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $member->email, 'role' => 'editor', 'permissions' => ['admin']])->assertUnprocessable();
        $project->members()->attach($member->id, ['role' => 'editor']);
        Sanctum::actingAs($member);
        $this->postJson('/api/tasks', ['project_id' => $project->id, 'title' => 'Allowed'])->assertCreated();
        $this->getJson("/api/projects/{$project->id}/members")->assertJsonPath('can_manage', false);
    }
}
