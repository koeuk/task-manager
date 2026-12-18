<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskColumnStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_columns_are_selectable_before_use_and_filter_by_id(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $testing = $project->taskLists()->create(['name' => 'Testing', 'position' => 0]);
        $other = Project::factory()->create(['owner_id' => $owner->id]);
        $otherTesting = $other->taskLists()->create(['name' => ' testing ', 'position' => 0]);
        Project::factory()->create()->taskLists()->create(['name' => 'Private', 'position' => 0]);

        $this->getJson('/api/task-lists?options_only=1')->assertOk()->assertJsonCount(2);
        $this->getJson("/api/task-lists?options_only=1&project_id={$project->id}")
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $testing->id)
            ->assertJsonPath('0.project.name', $project->name)->assertJsonMissingPath('0.tasks');

        foreach ([$testing, $otherTesting] as $column) {
            $this->postJson('/api/tasks', [
                'project_id' => $column->project_id, 'task_list_id' => $column->id,
                'title' => 'Check build', 'status' => 'review',
            ])->assertCreated();
        }
        $this->getJson('/api/tasks?column_name=Testing')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tasks?column_name=TESTING')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tasks?column_name=Backlog')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/tasks?task_list_id={$testing->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.task_list.name', 'Testing')
            ->assertJsonPath('data.0.project_id', $project->id);
    }
}
