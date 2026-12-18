<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_tracks_tasks_and_respects_manual_overrides(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $project = Project::factory()->create(['owner_id' => $owner->id, 'status' => 'active']);
        $url = "/api/projects/{$project->id}";
        $this->getJson($url)->assertJsonPath('status', 'planning');

        $task = Task::factory()->create(['project_id' => $project->id, 'status' => 'todo']);
        $this->getJson('/api/projects?status=active')->assertJsonPath('data.0.id', $project->id);
        $task->update(['status' => 'completed']);
        $this->getJson($url)->assertJsonPath('status', 'completed');
        $this->getJson('/api/projects?status=active')->assertJsonCount(0, 'data');

        $next = Task::factory()->create(['project_id' => $project->id, 'status' => 'review']);
        $this->getJson($url)->assertJsonPath('status', 'active');
        foreach (['on_hold', 'archived'] as $override) {
            $this->putJson($url, ['status' => $override])->assertJsonPath('project.status', $override);
        }
        $next->delete();
        $this->getJson($url)->assertJsonPath('status', 'archived');
        $this->putJson($url, ['status' => 'automatic'])->assertJsonPath('project.status', 'completed');
        $task->delete();
        $this->getJson($url)->assertJsonPath('status', 'planning');
    }
}
