<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Project;
use App\Models\ProjectInvitation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollaborationTest extends TestCase
{
    use RefreshDatabase;

    private function setupProject(): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id, 'status' => 'todo', 'completed_at' => null]);
        Sanctum::actingAs($owner);

        return [$owner, $member, $project, $task];
    }

    public function test_comment_author_loses_write_access_after_leaving_project(): void
    {
        [, $member, $project, $task] = $this->setupProject();
        $project->members()->attach($member->id, ['role' => 'member']);
        $comment = $task->comments()->create(['user_id' => $member->id, 'comment' => 'Initial']);
        Sanctum::actingAs($member);
        $url = "/api/comments/{$comment->id}";
        $this->putJson($url, ['comment' => 'Updated'])->assertOk();
        $project->members()->detach($member->id);
        $this->putJson($url, ['comment' => 'Later'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->assertSame('Updated', $comment->fresh()->comment);
    }

    public function test_invitation_acceptance_permissions_and_removal(): void
    {
        [$owner, $member, $project, $task] = $this->setupProject();
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $member->email, 'role' => 'member'])->assertCreated();
        $invite = ProjectInvitation::firstOrFail();
        Sanctum::actingAs($member);
        $this->getJson("/api/projects/{$project->id}")->assertNotFound();
        $this->getJson('/api/notifications')->assertJsonPath('unread_count', 1);
        $this->postJson("/api/invitations/{$invite->id}/respond", ['accept' => true])->assertOk();
        $this->getJson("/api/projects/{$project->id}")->assertOk();
        $this->putJson("/api/tasks/{$task->id}", ['title' => 'No permission'])->assertForbidden();
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $owner->email, 'role' => 'editor'])->assertForbidden();
        Sanctum::actingAs($owner);
        $this->putJson("/api/projects/{$project->id}/members/{$member->id}", ['role' => 'editor'])->assertOk();
        Sanctum::actingAs($member);
        $this->putJson("/api/tasks/{$task->id}", ['title' => 'Can edit'])->assertOk()
            ->assertJsonPath('task.project.members.0.pivot.role', 'editor');
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/projects/{$project->id}/members/{$owner->id}")->assertUnprocessable();
        $this->deleteJson("/api/projects/{$project->id}/members/{$member->id}")->assertOk();
        Sanctum::actingAs($member);
        $this->getJson("/api/tasks/{$task->id}")->assertNotFound();
        $this->getJson('/api/notifications')->assertJsonPath('total', 0);
    }

    public function test_invitations_cannot_be_accepted_by_someone_else_or_after_expiry(): void
    {
        [$owner, $member, $project] = $this->setupProject();
        $this->postJson("/api/projects/{$project->id}/invitations", ['email' => $member->email, 'role' => 'editor'])->assertCreated();
        $invite = ProjectInvitation::firstOrFail();
        $this->postJson("/api/invitations/{$invite->id}/respond", ['accept' => true])->assertNotFound();
        $invite->update(['expires_at' => now()->subMinute()]);
        Sanctum::actingAs($member);
        $this->postJson("/api/invitations/{$invite->id}/respond", ['accept' => true])->assertUnprocessable();
    }

    public function test_cancelled_invitations_cannot_be_accepted_and_accepted_ones_cannot_be_cancelled(): void
    {
        [$owner, $member, $project] = $this->setupProject();
        $url = "/api/projects/{$project->id}/invitations";
        $this->postJson($url, ['email' => $member->email, 'role' => 'editor'])->assertCreated();
        $invite = ProjectInvitation::firstOrFail();
        $this->deleteJson("{$url}/{$invite->id}")->assertOk();
        Sanctum::actingAs($member);
        $this->postJson("/api/invitations/{$invite->id}/respond", ['accept' => true])->assertUnprocessable();
        Sanctum::actingAs($owner);
        $this->postJson($url, ['email' => $member->email, 'role' => 'editor'])->assertCreated();
        Sanctum::actingAs($member);
        $this->postJson("/api/invitations/{$invite->id}/respond", ['accept' => true])->assertOk();
        Sanctum::actingAs($owner);
        $this->deleteJson("{$url}/{$invite->id}")->assertUnprocessable();
        $this->assertTrue($project->members()->where('users.id', $member->id)->exists());
    }

    public function test_daily_and_weekly_recurrences_use_the_previous_scheduled_due_date(): void
    {
        [$owner, $member, $project] = $this->setupProject();
        foreach (['daily' => '2027-03-02', 'weekly' => '2027-03-08'] as $frequency => $expected) {
            $occurrence = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id, 'status' => 'todo', 'recurrence' => $frequency, 'start_date' => null, 'due_date' => '2027-03-01']);
            $this->putJson("/api/tasks/{$occurrence->id}", ['status' => 'completed'])->assertOk();
            $next = Task::where('recurrence_parent_id', $occurrence->id)->firstOrFail();
            $this->assertSame($expected, $next->due_date->toDateString());
        }
    }

    public function test_checklists_and_private_attachments_are_scoped_and_writes_require_editor(): void
    {
        [$owner, $member, $project, $task] = $this->setupProject();
        Storage::fake('local');
        $item = $this->postJson("/api/tasks/{$task->id}/checklist", ['title' => 'Review draft'])->assertCreated()->json('id');
        $this->patchJson("/api/tasks/{$task->id}/checklist/{$item}", ['completed' => true])->assertJsonPath('completed', true);
        $other = Task::factory()->create();
        $this->patchJson("/api/tasks/{$other->id}/checklist/{$item}", ['completed' => false])->assertNotFound();
        $file = $this->postJson("/api/tasks/{$task->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'Project notes')])->assertCreated()->json('id');
        $this->getJson("/api/tasks/{$task->id}/attachments/{$file}")->assertOk();
        $this->postJson("/api/tasks/{$task->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('unsafe.html', '<script>alert(1)</script>')])->assertUnprocessable();
        $project->members()->attach($member->id, ['role' => 'member']);
        Sanctum::actingAs($member);
        $this->getJson("/api/tasks/{$task->id}/attachments/{$file}")->assertOk();
        $this->deleteJson("/api/tasks/{$task->id}/attachments/{$file}")->assertForbidden();
        $this->patchJson("/api/tasks/{$task->id}/checklist/{$item}", ['completed' => false])->assertForbidden();
        $this->getJson("/api/tasks/{$other->id}/attachments/{$file}")->assertNotFound();
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/tasks/{$task->id}/attachments/{$file}")->assertOk();
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_dependencies_reject_cycles_and_block_completion(): void
    {
        [$owner, $member, $project, $a] = $this->setupProject();
        $b = Task::factory()->create(['project_id' => $project->id, 'status' => 'todo']);
        $foreign = Task::factory()->create();
        $this->postJson("/api/tasks/{$a->id}/dependencies", ['depends_on_id' => $foreign->id])->assertNotFound();
        $this->postJson("/api/tasks/{$a->id}/dependencies", ['depends_on_id' => $a->id])->assertUnprocessable();
        $this->postJson("/api/tasks/{$a->id}/dependencies", ['depends_on_id' => $b->id])->assertOk();
        $this->postJson("/api/tasks/{$b->id}/dependencies", ['depends_on_id' => $a->id])->assertUnprocessable();
        $this->putJson("/api/tasks/{$a->id}", ['status' => 'completed'])->assertUnprocessable();
        $this->putJson("/api/tasks/{$b->id}", ['status' => 'completed'])->assertOk();
        $this->putJson("/api/tasks/{$a->id}", ['status' => 'completed'])->assertOk();
    }

    public function test_monthly_recurrence_clamps_dates_resets_checklists_and_only_generates_once(): void
    {
        [$owner, $member, $project, $task] = $this->setupProject();
        $task->update(['recurrence' => 'monthly', 'due_date' => '2027-01-31', 'start_date' => null]);
        $task->checklistItems()->create(['title' => 'Review', 'completed' => true]);
        $this->putJson("/api/tasks/{$task->id}", ['status' => 'completed'])->assertOk();
        $next = Task::where('recurrence_parent_id', $task->id)->firstOrFail();
        $this->assertSame('2027-02-28', $next->due_date->toDateString());
        $this->assertSame('todo', $next->status);
        $this->assertFalse($next->checklistItems->first()->completed);
        $this->putJson("/api/tasks/{$task->id}", ['status' => 'todo'])->assertOk();
        $this->putJson("/api/tasks/{$task->id}", ['status' => 'completed'])->assertOk();
        $this->assertSame(1, Task::where('recurrence_parent_id', $task->id)->count());
    }

    public function test_assignment_comments_notifications_and_reminder_deduplication(): void
    {
        [$owner, $member, $project, $task] = $this->setupProject();
        $project->members()->attach($member->id, ['role' => 'editor']);
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $member->id])->assertOk();
        $this->postJson('/api/comments', ['task_id' => $task->id, 'comment' => 'Please review'])->assertCreated();
        Sanctum::actingAs($member);
        $this->getJson('/api/notifications')->assertJsonPath('unread_count', 2);
        $id = AppNotification::where('user_id', $member->id)->firstOrFail()->id;
        Sanctum::actingAs($owner);
        $this->postJson("/api/notifications/{$id}/read")->assertNotFound();
        Sanctum::actingAs($member);
        $this->postJson("/api/notifications/{$id}/read")->assertOk();
        $this->getJson('/api/notifications')->assertJsonPath('unread_count', 1);
        $task->update(['due_date' => now()->addDay()]);
        $this->artisan('tasks:remind')->assertSuccessful();
        $this->artisan('tasks:remind')->assertSuccessful();
        // One each for the assignee and the owner; the rerun adds none.
        $this->assertSame(2, AppNotification::where('kind', 'deadline')->count());
        $this->postJson('/api/notifications/read-all')->assertOk();
        $this->getJson('/api/notifications')->assertJsonPath('unread_count', 0);
        $outsider = User::factory()->create();
        $this->putJson("/api/tasks/{$task->id}", ['assigned_to' => $outsider->id])->assertUnprocessable();
    }
}
