<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttachmentLifecycleTest extends TestCase
{
    use DatabaseMigrations;

    private function uploadedTask(): Task
    {
        Storage::fake('local');
        $owner = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($owner);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id]);
        $this->postJson("/api/tasks/{$task->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'Private notes')])->assertCreated();

        return $task;
    }

    public function test_deleting_a_task_removes_its_files_after_commit(): void
    {
        $task = $this->uploadedTask();
        $path = $task->attachments()->firstOrFail()->path;
        $this->deleteJson("/api/tasks/{$task->id}")->assertOk();
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseMissing('task_attachments', ['task_id' => $task->id]);
    }

    public function test_deleting_a_project_cleans_files_from_cascaded_tasks(): void
    {
        $task = $this->uploadedTask();
        $path = $task->attachments()->firstOrFail()->path;
        $this->deleteJson("/api/projects/{$task->project_id}")->assertOk();
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_rolled_back_deletion_preserves_the_attachment(): void
    {
        $task = $this->uploadedTask();
        $path = $task->attachments()->firstOrFail()->path;
        try {
            DB::transaction(function () use ($task) {
                $task->delete();
                throw new \RuntimeException('Simulated failure');
            });
        } catch (\RuntimeException $error) {
            $this->assertSame('Simulated failure', $error->getMessage());
        }
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('tasks', ['id' => $task->id]);
        $this->assertDatabaseHas('task_attachments', ['task_id' => $task->id]);
    }

    public function test_deleting_a_task_creator_cleans_files_from_cascaded_tasks(): void
    {
        $task = $this->uploadedTask();
        $path = $task->attachments()->firstOrFail()->path;
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->deleteJson("/api/admin/users/{$task->created_by}")->assertOk();
        Storage::disk('local')->assertMissing($path);
    }
}
