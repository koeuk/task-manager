<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CloudUploadsTest extends TestCase
{
    use DatabaseMigrations;

    private string $testStorage;

    protected function setUp(): void
    {
        parent::setUp();
        // The workspace uses a filesystem without POSIX permissions; test
        // visibility on /tmp so private/public file modes are meaningful.
        $this->testStorage = sys_get_temp_dir().'/task-manager-cloud-'.bin2hex(random_bytes(8));
        $this->app->useStoragePath($this->testStorage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->testStorage);
        parent::tearDown();
    }

    private function ownerTask(): Task
    {
        $owner = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($owner);
        $project = Project::factory()->create(['owner_id' => $owner->id]);

        return Task::factory()->create(['project_id' => $project->id, 'created_by' => $owner->id]);
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('avatar.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a6XcAAAAASUVORK5CYII='));
    }

    public function test_attachments_use_configured_disk_and_stay_private_after_default_changes(): void
    {
        Storage::fake('s3');
        config(['uploads.attachment_disk' => 's3']);
        $task = $this->ownerTask();
        $owner = $task->creator;
        $this->postJson("/api/tasks/{$task->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'Private cloud notes')])->assertCreated()->assertJsonMissingPath('disk')->assertJsonMissingPath('path');
        $attachment = $task->attachments()->firstOrFail();
        $this->assertSame('s3', $attachment->disk);
        Storage::disk('s3')->assertExists($attachment->path);
        $this->assertSame('private', Storage::disk('s3')->getVisibility($attachment->path));
        config(['uploads.attachment_disk' => 'local']);
        $url = "/api/tasks/{$task->id}/attachments/{$attachment->id}";
        $this->getJson($url)->assertOk()->assertDownload('notes.txt')
            ->assertHeader('Cache-Control', 'no-store, private');
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($url)->assertNotFound();
        Sanctum::actingAs($owner);
        $this->deleteJson($url)->assertOk();
        Storage::disk('s3')->assertMissing($attachment->path);
    }

    public function test_cascade_deletion_cleans_mixed_disks_and_rollback_preserves_files(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        $task = $this->ownerTask();
        foreach (['local', 's3'] as $disk) {
            config(['uploads.attachment_disk' => $disk]);
            $this->postJson("/api/tasks/{$task->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('notes.txt', $disk)])->assertCreated();
        }
        $files = $task->attachments()->get();
        DB::beginTransaction();
        $task->delete();
        DB::rollBack();
        foreach ($files as $file) {
            Storage::disk($file->disk)->assertExists($file->path);
        }
        $this->deleteJson("/api/projects/{$task->project_id}")->assertOk();
        foreach ($files as $file) {
            Storage::disk($file->disk)->assertMissing($file->path);
        }
    }

    public function test_legacy_attachment_download_still_uses_local_disk_after_switching_to_spaces(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        config(['uploads.attachment_disk' => 's3']);
        $task = $this->ownerTask();
        Storage::disk('local')->put('task-attachments/old.txt', 'Legacy data');
        $file = $task->attachments()->create(['uploaded_by' => $task->created_by, 'path' => 'task-attachments/old.txt', 'name' => 'old.txt', 'mime_type' => 'text/plain', 'size' => 11]);
        $this->assertSame('local', $file->fresh()->disk);
        $this->getJson("/api/tasks/{$task->id}/attachments/{$file->id}")->assertOk()->assertDownload('old.txt');
    }

    public function test_cloud_delete_failure_keeps_retry_record_and_does_not_fail_project_deletion(): void
    {
        Storage::fake('local');
        $cloud = Storage::fake('s3');
        $task = $this->ownerTask();
        foreach (['s3', 'local'] as $disk) {
            config(['uploads.attachment_disk' => $disk]);
            $this->postJson("/api/tasks/{$task->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('notes.txt', $disk)])->assertCreated();
        }
        $files = $task->attachments()->get();
        $unavailable = \Mockery::mock(FilesystemAdapter::class);
        $unavailable->shouldReceive('delete')->andThrow(new \RuntimeException('Temporary storage outage'));
        Storage::set('s3', $unavailable);
        $this->deleteJson("/api/projects/{$task->project_id}")->assertOk();
        $this->assertDatabaseMissing('projects', ['id' => $task->project_id]);
        $this->assertDatabaseCount('pending_file_deletions', 1);
        Storage::disk('local')->assertMissing($files->firstWhere('disk', 'local')->path);
        Storage::set('s3', $cloud);
        $this->artisan('uploads:cleanup')->assertSuccessful();
        $this->assertDatabaseCount('pending_file_deletions', 0);
        $cloud->assertMissing($files->firstWhere('disk', 's3')->path);
    }

    public function test_avatar_upload_uses_public_cloud_object_and_replacement_removes_old_local_file(): void
    {
        Storage::fake('public');
        Storage::fake('s3');
        config(['uploads.avatar_disk' => 's3']);
        $user = User::factory()->create(['avatar' => url(Storage::disk('public')->url('avatars/old.png'))]);
        Storage::disk('public')->put('avatars/old.png', 'old');
        Sanctum::actingAs($user);
        $this->postJson('/api/auth/avatar', ['avatar' => $this->image()])->assertOk()->assertJsonMissingPath('user.avatar_disk')->assertJsonMissingPath('user.avatar_path');
        $user->refresh();
        $this->assertSame('s3', $user->avatar_disk);
        Storage::disk('s3')->assertExists($user->avatar_path);
        $this->assertSame('public', Storage::disk('s3')->getVisibility($user->avatar_path));
        Storage::disk('public')->assertMissing('avatars/old.png');
        $this->assertStringContainsString($user->avatar_path, $user->avatar);
        $oldPath = $user->avatar_path;
        $this->postJson('/api/auth/avatar', ['avatar' => $this->image()])->assertOk();
        Storage::disk('s3')->assertMissing($oldPath);
        Storage::disk('s3')->assertExists($user->fresh()->avatar_path);
    }

    public function test_failed_avatar_write_preserves_existing_avatar(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['avatar' => url('/storage/avatars/old.png')]);
        Storage::disk('public')->put('avatars/old.png', 'old');
        Sanctum::actingAs($user);
        config(['uploads.avatar_disk' => 's3']);
        Storage::shouldReceive('disk')->with('public')->andReturnSelf();
        Storage::shouldReceive('url')->with('avatars')->andReturn('/storage/avatars');
        Storage::shouldReceive('disk')->with('s3')->andReturnSelf();
        Storage::shouldReceive('putFileAs')->andReturn(false);
        $this->postJson('/api/auth/avatar', ['avatar' => $this->image()])->assertStatus(500);
        $this->assertSame(url('/storage/avatars/old.png'), $user->fresh()->avatar);
    }
}
