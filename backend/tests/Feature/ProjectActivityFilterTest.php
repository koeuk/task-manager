<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectActivityFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_filter_is_project_scoped_and_combines_with_action_and_pagination(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $project->members()->attach($member->id, ['role' => 'member']);
        $foreign = Project::factory()->create();
        foreach ([[$project, $owner, 'task_created'], [$project, $member, 'task_completed'], [$project, $member, 'task_updated'], [$foreign, $member, 'task_completed']] as [$target, $actor, $action]) {
            ActivityLog::create(['project_id' => $target->id, 'user_id' => $actor->id, 'action' => $action, 'description' => 'Test activity']);
        }
        Sanctum::actingAs($member);
        $url = "/api/projects/{$project->id}/activities";
        $this->getJson($url)->assertOk()->assertJsonPath('total', 3);
        $this->getJson("{$url}?user_id={$member->id}&per_page=1")->assertOk()->assertJsonPath('total', 2)->assertJsonCount(1, 'data')->assertJsonPath('data.0.user_id', $member->id);
        $this->getJson("{$url}?user_id={$member->id}&action=task_completed")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.action', 'task_completed');
        $this->getJson("{$url}?user_id={$owner->id}")->assertJsonPath('total', 1)->assertJsonPath('data.0.user_id', $owner->id);
        $this->getJson("{$url}?user_id=invalid")->assertUnprocessable();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("{$url}?user_id={$member->id}")->assertNotFound();
    }
}
